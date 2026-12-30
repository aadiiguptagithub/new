<?php

use App\Domain\Entitlements\Actions\ManagePlanCatalogue;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\PlanStatus;
use App\Domain\Identity\Models\PlatformUser;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Support\PlanCatalogue;

uses(DatabaseTransactions::class, PlanCatalogue::class);

test('S02 mutations enforce actual CSRF middleware even with a valid platform session', function () {
    $this->planActor();
    $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
    {
        protected function runningUnitTests(): bool
        {
            return false;
        }
    });
    $this->withCredentials()->postJson('http://admin.atelier.test/api/v1/platform/plans', $this->planPayload())->assertStatus(419);
});

test('S02 header keys must match and changed owner permissions invalidate retries', function () {
    $actor = $this->planActor();
    $payload = $this->planPayload();
    $this->withCredentials()->withHeader('Idempotency-Key', (string) Str::uuid())->postJson('http://admin.atelier.test/api/v1/platform/plans', $payload)->assertUnprocessable()->assertJsonValidationErrors('request_key');
    $this->withHeader('Idempotency-Key', $payload['request_key'])->postJson('http://admin.atelier.test/api/v1/platform/plans', array_diff_key($payload, ['request_key' => true]))->assertCreated();
    DB::table('platform_users')->where('id', $actor->id)->update(['role' => 'support']);
    expect(fn () => app(ManagePlanCatalogue::class)->create($actor, $payload))->toThrow(AuthorizationException::class);
});

test('S02 an expired idempotency key cannot create another effect', function () {
    $actor = PlatformUser::factory()->create(['role' => 'owner']);
    $payload = $this->planPayload();
    $service = app(ManagePlanCatalogue::class);
    $service->create($actor, $payload);
    $this->travel(73)->hours();
    expect(fn () => $service->create($actor, $payload))->toThrow(PlanConflict::class);
    expect(Plan::where('code', $payload['code'])->count())->toBe(1);
});

test('S02 catalogue policy grants only the explicit platform role matrix', function () {
    foreach (['owner' => [true, true], 'finance' => [true, false], 'operations' => [true, false], 'support' => [false, false], 'unknown' => [false, false]] as $role => [$view, $manage]) {
        $actor = PlatformUser::factory()->make(['role' => $role]);
        expect(Gate::forUser($actor)->allows('viewAny', Plan::class))->toBe($view);
        expect(Gate::forUser($actor)->allows('manage', Plan::class))->toBe($manage);
    }
    $inactive = PlatformUser::factory()->make(['role' => 'owner', 'status' => 'suspended']);
    expect(Gate::forUser($inactive)->allows('manage', Plan::class))->toBeFalse();
    $tenantActor = User::factory()->make();
    expect(Gate::forUser($tenantActor)->allows('viewAny', Plan::class))->toBeFalse();
});

test('S02 anonymous and wrong-host identities cannot read or mutate the catalogue', function () {
    $this->getJson('http://admin.atelier.test/api/v1/platform/plans')->assertUnauthorized();
    $this->get('http://admin.atelier.test/plans')->assertRedirect('/login');
    $this->getJson('http://app.atelier.test/api/v1/platform/plans')->assertNotFound();
    $this->get('http://forms.atelier.test/plans')->assertNotFound();
    $actor = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $this->signIntoPanel($actor);
    $this->withCredentials()->getJson('http://admin.atelier.test/api/v1/platform/plans')->assertUnauthorized();
});

test('S02 a support user receives 403 and finance cannot create a plan', function () {
    $this->planActor('support');
    $this->withCredentials()->getJson('http://admin.atelier.test/api/v1/platform/plans')->assertForbidden();
    $this->planActor('finance');
    $this->withCredentials()->getJson('http://admin.atelier.test/api/v1/platform/plans')->assertOk();
    $this->postJson('http://admin.atelier.test/api/v1/platform/plans', $this->planPayload())->assertForbidden();
});

test('S02 an owner creates exact prices and valid retries replay one safe response', function () {
    $this->planActor();
    $payload = $this->planPayload();
    $first = $this->withCredentials()->postJson('http://admin.atelier.test/api/v1/platform/plans', $payload)->assertCreated();
    $this->postJson('http://admin.atelier.test/api/v1/platform/plans', $payload)->assertCreated()->assertExactJson($first->json());
    $plan = Plan::query()->where('public_id', $first->json('plan'))->firstOrFail();
    expect($plan->status)->toBe(PlanStatus::Draft);
    expect($plan->versions()->count())->toBe(1);
    $this->assertDatabaseHas('plan_versions', ['plan_id' => $plan->id, 'monthly_amount_minor' => 129995, 'annual_amount_minor' => 1299950, 'currency' => 'INR']);
    expect(DB::table('plan_events')->where('plan_id', $plan->id)->count())->toBe(1);
    $this->postJson('http://admin.atelier.test/api/v1/platform/plans', array_replace($payload, ['monthly_price' => '42.00']))->assertConflict()->assertJsonPath('code', 'PLAN_CONFLICT');
    $json = $this->getJson('http://admin.atelier.test/api/v1/platform/plans/'.$plan->public_id)->assertOk();
    $json->assertJsonPath('data.latest_version.monthly_amount_minor', 129995)->assertJsonMissingPath('data.created_by')->assertJsonMissingPath('data.latest_version.plan_id');
});

test('S02 a new draft preserves published version references and archive retains history', function () {
    $this->planActor();
    $plan = Plan::factory()->create();
    $first = $plan->latest_version_id;
    $base = 'http://admin.atelier.test/api/v1/platform/plans/'.$plan->public_id;
    $this->withCredentials()->postJson($base.'/publish', ['request_key' => (string) Str::uuid(), 'revision' => $plan->revision, 'version' => $plan->latestVersion->public_id])->assertOk();
    $plan->refresh();
    $this->postJson($base.'/versions', ['request_key' => (string) Str::uuid(), 'revision' => $plan->revision, 'currency' => 'INR', 'monthly_price' => '200.01', 'annual_price' => '2000.02'])->assertCreated();
    $plan->refresh();
    expect($plan->published_version_id)->toBe($first);
    expect($plan->latest_version_id)->not->toBe($first);
    expect(PlanVersion::findOrFail($first)->monthly_amount_minor)->toBe(10000);
    $latest = $plan->latestVersion;
    $this->postJson($base.'/publish', ['request_key' => (string) Str::uuid(), 'revision' => $plan->revision, 'version' => $latest->public_id])->assertOk();
    $plan->refresh();
    $archive = ['request_key' => (string) Str::uuid(), 'revision' => $plan->revision];
    $this->postJson($base.'/archive', $archive)->assertOk();
    $this->postJson($base.'/archive', $archive)->assertOk();
    expect($plan->fresh()->status)->toBe(PlanStatus::Archived);
    expect($plan->versions()->count())->toBe(2);
    expect(DB::table('plan_events')->where('plan_id', $plan->id)->where('action', 'archived')->count())->toBe(1);
});

test('S02 stale writes and foreign plan versions return 409 without changing publication', function () {
    $this->planActor();
    $a = Plan::factory()->create();
    $b = Plan::factory()->create();
    $base = 'http://admin.atelier.test/api/v1/platform/plans/'.$a->public_id;
    $this->withCredentials()->postJson($base.'/publish', ['request_key' => (string) Str::uuid(), 'revision' => $a->revision, 'version' => $b->latestVersion->public_id])->assertConflict();
    expect($a->fresh()->published_version_id)->toBeNull();
    $this->patchJson($base, ['request_key' => (string) Str::uuid(), 'revision' => $a->revision + 99, 'name' => 'Stale name'])->assertConflict();
    expect($a->fresh()->name)->toBe('Acceptance plan');
    $this->patchJson($base, ['request_key' => (string) Str::uuid(), 'revision' => $a->revision, 'name' => 'New name'])->assertOk();
    expect($a->versions()->orderBy('version')->pluck('name')->all())->toBe(['Acceptance plan', 'New name']);
});

test('S02 invalid prices, mass assignment and unsupported currency return 422', function () {
    $this->planActor();
    $this->withCredentials()->postJson('http://admin.atelier.test/api/v1/platform/plans', [])->assertUnprocessable()->assertJsonValidationErrors(['request_key', 'code', 'name', 'currency', 'monthly_price', 'annual_price']);
    $this->postJson('http://admin.atelier.test/api/v1/platform/plans', $this->planPayload(['monthly_price' => 1.23, 'currency' => 'USD', 'tenant_id' => 7, 'status' => 'published']))->assertUnprocessable()->assertJsonValidationErrors(['monthly_price', 'currency', 'tenant_id', 'status']);
    $this->postJson('http://admin.atelier.test/api/v1/platform/plans', $this->planPayload(['code' => 'bad code', 'name' => str_repeat('a', 101), 'annual_price' => '-1']))->assertUnprocessable()->assertJsonValidationErrors(['code', 'name', 'annual_price']);
});

test('S02 sensitive plan mutations require a recent password confirmation', function () {
    $this->planActor();
    $this->travel(6)->minutes();
    $this->withCredentials()->postJson('http://admin.atelier.test/api/v1/platform/plans', $this->planPayload())->assertForbidden()->assertJsonPath('message', 'Recent password confirmation required.');
});

test('S02 plan pages escape names, contain authorized actions and reject unsafe query identifiers', function () {
    $this->planActor();
    $plan = Plan::factory()->create(['name' => '<script>alert("plan")</script>', 'description' => '<img src=x onerror=alert(1)>']);
    $this->get('http://admin.atelier.test/plans')->assertOk()->assertSee('Plans &amp; pricing', false)->assertSee('&lt;script&gt;', false)->assertDontSee('<script>alert("plan")</script>', false);
    $this->get('http://admin.atelier.test/plans/'.$plan->public_id)->assertOk()->assertSee('New price version')->assertSee('Price version history')->assertDontSee('<img src=x onerror=alert(1)>', false);
    $this->withCredentials()->getJson('http://admin.atelier.test/api/v1/platform/plans?sort=name%20desc;drop%20table%20plans')->assertUnprocessable()->assertJsonValidationErrors('sort');
    $this->getJson('http://admin.atelier.test/api/v1/platform/plans?per_page=101&tenant_id=1')->assertUnprocessable()->assertJsonValidationErrors(['per_page', 'tenant_id']);
});

test('S02 catalogue eager loading keeps query count constant from one to fifty plans', function () {
    $this->planActor();
    $prefix = 'Performance '.Str::ulid();
    Plan::factory()->create(['name' => $prefix]);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $url = 'http://admin.atelier.test/api/v1/platform/plans?per_page=100&search='.urlencode($prefix);
    $this->withCredentials()->getJson($url)->assertOk()->assertJsonCount(1, 'data');
    $queries = fn () => count(array_filter(DB::getQueryLog(), fn ($query) => preg_match('/from [`"]?(plans|plan_versions)[`" ]/i', $query['query'])));
    $one = $queries();
    Plan::factory()->count(49)->create(['name' => $prefix]);
    DB::flushQueryLog();
    $this->getJson($url)->assertOk()->assertJsonCount(50, 'data');
    expect($queries())->toBe($one)->toBeLessThanOrEqual(4);
    DB::disableQueryLog();
});
