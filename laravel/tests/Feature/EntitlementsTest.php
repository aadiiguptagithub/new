<?php

use App\Domain\Boq\BoqAccess;
use App\Domain\Entitlements\Actions\ManagePlanCatalogue;
use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\Actions\ManageSubscriptions;
use App\Domain\Entitlements\EntitlementDenied;
use App\Domain\Entitlements\Models\Subscription;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Integrations\IntegrationPlan;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\VerifiedPeriodFixture;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);
afterEach(fn () => app(TenantContext::class)->clear());

test('S02 only a matching verified internal period activates access once and early renewal preserves access', function () {
    ['tenant' => $tenant, 'plan' => $plan] = $this->entitlementFixture();
    $this->freezeTime();
    app(TenantContext::class)->set($tenant->id);
    $service = app(ManageSubscriptions::class);
    $start = CarbonImmutable::now()->startOfSecond();
    $key = 'fixture-period:'.Str::ulid();
    $receipt = new VerifiedPeriodFixture($tenant->id, $plan->latest_version_id, $key, $start, $start->addDays(30));
    expect(fn () => $service->activateVerifiedPeriod(new VerifiedPeriodFixture($tenant->id, $plan->latest_version_id, 'unverified', $start, $start->addDays(30), false)))->toThrow(EntitlementDenied::class);
    expect(fn () => $service->activateVerifiedPeriod(new VerifiedPeriodFixture($tenant->id, $plan->latest_version_id, 'underpaid', $start, $start->addDays(30), true, 1)))->toThrow(EntitlementDenied::class);
    $first = $service->activateVerifiedPeriod($receipt);
    expect($first['status'])->toBe('active');
    expect($service->activateVerifiedPeriod($receipt))->toEqual($first);
    expect(DB::table('subscription_period_grants')->where('tenant_id', $tenant->id)->count())->toBe(1);
    expect(fn () => $service->activateVerifiedPeriod(new VerifiedPeriodFixture($tenant->id, $plan->latest_version_id, $key, $start, $start->addDays(31))))->toThrow(PlanConflict::class);
    $renewal = new VerifiedPeriodFixture($tenant->id, $plan->latest_version_id, 'renewal:'.Str::ulid(), $start->addDays(30), $start->addDays(60));
    $service->activateVerifiedPeriod($renewal);
    expect(app(ManageQuota::class)->snapshot()['access'])->toBeTrue();
    expect(DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->value('starts_at'))->toBe($start->format('Y-m-d H:i:s'));
    expect(fn () => $service->activateVerifiedPeriod(new VerifiedPeriodFixture($tenant->id + 99999, $plan->latest_version_id, 'foreign', $start, $start->addDays(30))))->toThrow(EntitlementDenied::class);
    // These receipts exercise the internal contract; no payment provider is installed or certified.
});

test('S02 real subscription page and role policies distinguish working backend from preview sections', function () {
    ['actor' => $actor] = $this->entitlementFixture();
    $this->signIntoPanel($actor);
    $this->get('http://admin.atelier.test/subscriptions')->assertOk()
        ->assertSee('Subscription register')->assertSee('Start company trial')->assertSee('Suspend access');
    foreach (['owner' => [true, true], 'finance' => [true, false], 'operations' => [true, false], 'support' => [false, false], 'unknown' => [false, false]] as $role => [$view, $manage]) {
        $actor->role = $role;
        expect(Gate::forUser($actor)->allows('viewAny', Subscription::class))->toBe($view);
        expect(Gate::forUser($actor)->allows('manage', Subscription::class))->toBe($manage);
    }
});

test('S02 HTTP plan limits use exact storage units and metadata edits inherit saved entitlements', function () {
    ['actor' => $actor, 'plan' => $plan] = $this->entitlementFixture(false);
    $this->signIntoPanel($actor);
    $base = 'http://admin.atelier.test/api/v1/platform/plans/'.$plan->public_id;
    $payload = ['request_key' => (string) Str::uuid(), 'revision' => $plan->revision, 'currency' => 'INR', 'monthly_price' => '100.00', 'annual_price' => '1000.00', 'seat_limit' => 12, 'project_limit' => 34, 'storage_limit_gb' => '1.234567891', 'meta_integration' => true];
    foreach ([['seat_limit' => -1], ['storage_limit_gb' => '1099.511627777'], ['storage_limit_gb' => []], ['storage_limit_bytes' => 100]] as $invalid) {
        $this->withCredentials()->postJson($base.'/versions', array_replace($payload, $invalid))->assertUnprocessable();
    }
    $this->postJson($base.'/versions', $payload)->assertCreated();
    $plan->refresh();
    $this->patchJson($base, ['request_key' => (string) Str::uuid(), 'revision' => $plan->revision, 'name' => 'Updated metadata only'])->assertOk();
    $version = $plan->fresh()->latestVersion;
    expect($version->seat_limit)->toBe(12)->and($version->project_limit)->toBe(34)->and($version->storage_limit_bytes)->toBe(1234567891)->and($version->meta_integration)->toBeTrue();
    $this->getJson($base)->assertOk()->assertJsonPath('data.latest_version.limits.storage_bytes', 1234567891)->assertJsonPath('data.latest_version.features.meta_integration', true);
});

test('S02 owner starts one trial with the published version and accounts for existing seats', function () {
    ['actor' => $actor, 'tenant' => $tenant, 'payload' => $payload] = $this->entitlementFixture(false);
    $this->signIntoPanel($actor);
    $url = 'http://admin.atelier.test/api/v1/platform/subscriptions';
    $created = $this->withCredentials()->postJson($url, $payload)->assertCreated()->assertJsonPath('status', 'trial');
    $this->postJson($url, $payload)->assertCreated()->assertExactJson($created->json());
    expect(DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->count())->toBe(1);
    expect(DB::table('entitlement_usage')->where('tenant_id', $tenant->id)->where('resource', 'seats')->value('used'))->toBe(1);
    expect(DB::table('subscription_events')->where('tenant_id', $tenant->id)->count())->toBe(1);
    $this->postJson($url, array_replace($payload, ['request_key' => (string) Str::uuid()]))->assertConflict();
    $this->getJson($url.'?company='.$tenant->public_id)->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.tenant_id')->assertJsonMissingPath('data.0.created_by');
});

test('S02 quota reservation replays, rejects changed payload and releases without negative accounting', function () {
    ['tenant' => $tenant] = $this->entitlementFixture();
    app(TenantContext::class)->set($tenant->id);
    $quota = app(ManageQuota::class);
    $first = $quota->reserve(QuotaResource::Projects, 'project-fixture', 2);
    expect($quota->reserve(QuotaResource::Projects, 'project-fixture', 2))->toEqual($first);
    expect(fn () => $quota->reserve(QuotaResource::Projects, 'project-fixture', 1))->toThrow(PlanConflict::class);
    expect(fn () => $quota->reserve(QuotaResource::Projects, 'over-limit', 2))->toThrow(EntitlementDenied::class);
    expect($quota->snapshot()['resources']['projects'])->toBe(['used' => 2, 'limit' => 3, 'available' => 1]);
    expect($quota->release(QuotaResource::Projects, 'project-fixture'))->toBeTrue();
    expect($quota->release(QuotaResource::Projects, 'project-fixture'))->toBeFalse();
    expect($quota->snapshot()['resources']['projects']['used'])->toBe(0);
    expect(fn () => $quota->reserve(QuotaResource::Projects, 'project-fixture', 2))->toThrow(PlanConflict::class);
    expect(fn () => $quota->reserve(QuotaResource::Storage, 'invalid', 0))->toThrow(InvalidArgumentException::class);
});

test('S02 new plan versions preserve subscription prices limits and feature references', function () {
    ['actor' => $actor, 'tenant' => $tenant, 'plan' => $plan] = $this->entitlementFixture();
    $old = $plan->latest_version_id;
    $actions = app(ManagePlanCatalogue::class);
    $actions->version($actor, $plan, ['request_key' => (string) Str::uuid(), 'revision' => $plan->revision, 'currency' => 'INR', 'monthly_price' => '999.99', 'annual_price' => '9999.99', 'seat_limit' => 50, 'project_limit' => 50, 'storage_limit_bytes' => 1000, 'meta_integration' => true]);
    $plan->refresh();
    $actions->publish($actor, $plan, ['request_key' => (string) Str::uuid(), 'revision' => $plan->revision, 'version' => $plan->latestVersion->public_id]);
    expect(DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->value('plan_version_id'))->toBe($old);
    app(TenantContext::class)->set($tenant->id);
    $snapshot = app(ManageQuota::class)->snapshot();
    expect($snapshot['resources']['projects']['limit'])->toBe(3);
    expect($snapshot['features']['meta_integration'])->toBeFalse();
    expect(DB::table('plan_versions')->where('id', $old)->value('monthly_amount_minor'))->toBe(10000);
    $this->assertDatabaseHas('plan_versions', ['id' => $plan->fresh()->published_version_id, 'monthly_amount_minor' => 99999, 'project_limit' => 50, 'meta_integration' => 1]);
});

test('S02 subscription suspension is idempotent and resumption cannot extend an expired trial', function () {
    ['actor' => $actor, 'tenant' => $tenant, 'result' => $result] = $this->entitlementFixture();
    $service = app(ManageSubscriptions::class);
    $payload = ['request_key' => (string) Str::uuid(), 'revision' => 1, 'action' => 'suspend'];
    $suspended = $service->change($actor, $result['body']['subscription'], $payload);
    expect($service->change($actor, $result['body']['subscription'], $payload))->toEqual($suspended);
    app(TenantContext::class)->set($tenant->id);
    expect(fn () => app(ManageQuota::class)->reserve(QuotaResource::Projects, 'blocked'))->toThrow(EntitlementDenied::class);
    $this->travel(15)->days();
    $resumed = $service->change($actor, $result['body']['subscription'], ['request_key' => (string) Str::uuid(), 'revision' => 2, 'action' => 'resume']);
    expect($resumed['body']['status'])->toBe('expired');
    expect(app(ManageQuota::class)->snapshot()['access'])->toBeFalse();
    expect(fn () => $service->change($actor, $result['body']['subscription'], ['request_key' => (string) Str::uuid(), 'revision' => 1, 'action' => 'resume']))->toThrow(PlanConflict::class);
});

test('S02 active periods progress through grace and expiry once while trials get no extra grace', function () {
    ['tenant' => $tenant] = $this->entitlementFixture();
    DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->update(['status' => 'active']);
    $service = app(ManageSubscriptions::class);
    $this->travel(14)->days();
    expect($service->refreshTenant($tenant->id))->toBeTrue();
    expect($service->refreshTenant($tenant->id))->toBeFalse();
    expect(DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->value('status'))->toBe('grace');
    app(TenantContext::class)->set($tenant->id);
    app(ManageQuota::class)->reserve(QuotaResource::Storage, 'grace-allowed', 10);
    $this->travel(3)->days();
    expect(fn () => app(ManageQuota::class)->reserve(QuotaResource::Storage, 'expired-denied', 10))->toThrow(EntitlementDenied::class);
    expect($service->refreshTenant($tenant->id))->toBeTrue();
    expect($service->refreshTenant($tenant->id))->toBeFalse();
    expect(DB::table('subscription_events')->where('tenant_id', $tenant->id)->count())->toBe(3);
    // The active state above is a trusted server fixture, not a provider payment certification.
});

test('S02 tenant scoped models and entitlement endpoints cannot cross company or host boundaries', function () {
    $a = $this->entitlementFixture();
    $b = $this->entitlementFixture();
    $context = app(TenantContext::class);
    $context->set($a['tenant']->id);
    expect(Subscription::query()->count())->toBe(1);
    expect(Subscription::query()->where('public_id', $b['result']['body']['subscription'])->exists())->toBeFalse();
    app(ManageQuota::class)->reserve(QuotaResource::Storage, 'same-reference', 50);
    $context->set($b['tenant']->id);
    expect(app(ManageQuota::class)->release(QuotaResource::Storage, 'same-reference'))->toBeFalse();
    expect(app(ManageQuota::class)->snapshot()['resources']['storage']['used'])->toBe(0);
    $context->clear();
    expect(fn () => Subscription::query()->count())->toThrow(LogicException::class);
    expect(fn () => app(ManageQuota::class)->reserve(QuotaResource::Projects, 'missing-context'))->toThrow(LogicException::class);
    $this->signIntoPanel($a['user']);
    $this->withCredentials()->getJson('http://app.atelier.test/api/v1/entitlements?tenant_id='.$b['tenant']->id)->assertUnprocessable()->assertJsonValidationErrors('tenant_id');
    $this->getJson('http://app.atelier.test/api/v1/entitlements')->assertOk()->assertJsonPath('tenant', $a['tenant']->public_id)->assertJsonPath('resources.storage.used', 50);
    $this->getJson('http://admin.atelier.test/api/v1/entitlements')->assertNotFound();
});

test('S02 API rejects forged paid activation unknown roles invalid input and stale confirmation', function () {
    ['actor' => $actor, 'payload' => $payload, 'result' => $result] = $this->entitlementFixture();
    $this->signIntoPanel($actor);
    $url = 'http://admin.atelier.test/api/v1/platform/subscriptions';
    $this->withCredentials()->postJson($url.'/'.$result['body']['subscription'].'/status', ['request_key' => (string) Str::uuid(), 'revision' => 1, 'action' => 'active', 'paid' => true])->assertUnprocessable()->assertJsonValidationErrors(['action', 'paid']);
    $this->postJson($url, array_replace($payload, ['trial_days' => 999, 'status' => 'active', 'amount' => 1]))->assertUnprocessable()->assertJsonValidationErrors(['trial_days', 'status', 'amount']);
    $this->postJson($url, array_replace($payload, ['storage_limit_gb' => []]))->assertUnprocessable()->assertJsonValidationErrors('storage_limit_gb');
    $this->travel(6)->minutes();
    $this->postJson($url, $payload)->assertForbidden();
    $this->travelBack();
    $actor->forceFill(['role' => 'support'])->save();
    $this->getJson($url)->assertForbidden();
    expect(fn () => app(ManageSubscriptions::class)->startTrial($actor, $payload))->toThrow(AuthorizationException::class);
});

test('S02 unavailable or future company subscriptions fail closed while expired claim cleanup remains safe', function () {
    ['tenant' => $tenant, 'actor' => $actor, 'payload' => $payload] = $this->entitlementFixture(false);
    app(TenantContext::class)->set($tenant->id);
    $quota = app(ManageQuota::class);
    expect($quota->snapshot())->toMatchArray(['status' => 'unconfigured', 'access' => false, 'subscription' => null]);
    expect($quota->snapshot()['resources']['seats'])->toBe(['used' => 0, 'limit' => 0, 'available' => 0]);
    expect(fn () => $quota->reserve(QuotaResource::Projects, 'unconfigured'))->toThrow(EntitlementDenied::class);
    app(ManageSubscriptions::class)->startTrial($actor, $payload);
    DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->update(['starts_at' => now()->addDay()]);
    expect($quota->snapshot()['access'])->toBeFalse();
    expect(fn () => $quota->reserve(QuotaResource::Projects, 'future'))->toThrow(EntitlementDenied::class);
    DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->update(['starts_at' => now()]);
    $quota->reserve(QuotaResource::Projects, 'cleanup');
    DB::table('tenants')->where('id', $tenant->id)->update(['status' => 'suspended']);
    expect($quota->snapshot()['access'])->toBeFalse();
    expect(fn () => $quota->reserve(QuotaResource::Projects, 'company-suspended'))->toThrow(EntitlementDenied::class);
    $this->travel(20)->days();
    expect($quota->release(QuotaResource::Projects, 'cleanup'))->toBeTrue();
    expect($quota->release(QuotaResource::Projects, 'missing'))->toBeFalse();
});

test('S02 internal billing grants validate currency dates and version and cannot lift suspension', function () {
    ['tenant' => $tenant, 'plan' => $plan, 'actor' => $actor, 'result' => $result] = $this->entitlementFixture();
    $this->freezeTime();
    app(TenantContext::class)->set($tenant->id);
    $service = app(ManageSubscriptions::class);
    $start = CarbonImmutable::now()->startOfSecond();
    foreach ([
        new VerifiedPeriodFixture($tenant->id, $plan->latest_version_id, 'currency', $start, $start->addDays(30), true, 10000, 'USD'),
        new VerifiedPeriodFixture($tenant->id, $plan->latest_version_id + 999, 'version', $start, $start->addDays(30)),
        new VerifiedPeriodFixture($tenant->id, $plan->latest_version_id, 'negative-period', $start, $start),
        new VerifiedPeriodFixture($tenant->id, $plan->latest_version_id, 'overlong', $start, $start->addDays(33)),
    ] as $invalid) {
        expect(fn () => $service->activateVerifiedPeriod($invalid))->toThrow(EntitlementDenied::class);
    }
    expect(fn () => $service->activateVerifiedPeriod(new VerifiedPeriodFixture($tenant->id, $plan->latest_version_id, 'future-first', $start->addDay(), $start->addDays(31))))->toThrow(PlanConflict::class);
    $service->change($actor, $result['body']['subscription'], ['request_key' => (string) Str::uuid(), 'revision' => 1, 'action' => 'suspend']);
    $receipt = new VerifiedPeriodFixture($tenant->id, $plan->latest_version_id, 'suspended-period', $start, $start->addDays(30));
    expect($service->activateVerifiedPeriod($receipt)['status'])->toBe('suspended');
    expect(app(ManageQuota::class)->snapshot()['access'])->toBeFalse();
    expect(fn () => $service->activateVerifiedPeriod(new VerifiedPeriodFixture($tenant->id, $plan->latest_version_id, 'overlap', $start->addDay(), $start->addDays(31))))->toThrow(PlanConflict::class);
    expect(fn () => $service->activateVerifiedPeriod(new VerifiedPeriodFixture($tenant->id, $plan->latest_version_id, 'gap', $start->addDays(31), $start->addDays(61))))->toThrow(PlanConflict::class);
    $service->change($actor, $result['body']['subscription'], ['request_key' => (string) Str::uuid(), 'revision' => 3, 'action' => 'resume']);
    expect(app(ManageQuota::class)->snapshot()['access'])->toBeTrue();
});

test('ProRenewal keeps paid access for seven days and stops at the exact boundary', function () {
    ['tenant' => $tenant, 'plan' => $plan] = $this->integrationFixture();
    $this->freezeSecond();
    app(TenantContext::class)->set($tenant->id);
    DB::table('plan_versions')->where('id', $plan->latest_version_id)->update(['name' => 'Studio Pro']);
    $start = CarbonImmutable::now();
    $end = $start->addDays(30);
    app(ManageSubscriptions::class)->activateVerifiedPeriod(
        new VerifiedPeriodFixture($tenant->id, $plan->latest_version_id, 'pro:'.Str::ulid(), $start, $end)
    );
    expect(DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->value('grace_ends_at'))
        ->toBe($end->addDays(7)->toDateTimeString());
    $this->travelTo($end->addDays(7)->subSecond());
    expect(app(ManageQuota::class)->snapshot()['status'])->toBe('grace')
        ->and(app(BoqAccess::class)->allows())->toBeTrue()
        ->and(IntegrationPlan::activePlanVersion($tenant->id))->not->toBeNull();
    $this->travel(1)->seconds();
    expect(app(ManageQuota::class)->snapshot()['status'])->toBe('expired')
        ->and(app(BoqAccess::class)->allows())->toBeFalse()
        ->and(IntegrationPlan::activePlanVersion($tenant->id))->toBeNull();
});

test('ProRenewal prompts once per login from 72 hours before expiry and every ten minutes in grace', function () {
    ['tenant' => $tenant, 'plan' => $plan, 'user' => $user] = $this->entitlementFixture();
    $this->freezeSecond();
    $this->withCredentials();
    $this->signIntoPanel($user);
    $base = 'http://app.atelier.test';
    $url = $base.'/billing/reminder';
    $sub = DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id);
    $version = DB::table('plan_versions')->where('id', $plan->latest_version_id);
    $version->update(['name' => 'Studio Pro']);
    $sub->update(['status' => 'active', 'ends_at' => now()->addDays(3)->addSecond(), 'grace_ends_at' => now()->addDays(10)->addSecond()]);
    $this->postJson($url)->assertOk()->assertJsonPath('show', false);
    $this->travel(1)->seconds();
    $this->get($base.'/leads')->assertOk()->assertSee('data-pro-reminder', false);
    $this->postJson($url)->assertOk()->assertJson(['show' => true, 'phase' => 'upcoming']);
    $this->postJson($url)->assertOk()->assertJsonPath('show', false);
    $this->post($base.'/logout');
    $this->signIntoPanel($user);
    $this->postJson($url)->assertOk()->assertJsonPath('show', true);
    $sub->update(['ends_at' => now(), 'grace_ends_at' => now()->addDays(7)]);
    $this->postJson($url)->assertOk()->assertJson(['show' => true, 'phase' => 'grace', 'retry' => 600]);
    $this->travel(599)->seconds();
    $this->postJson($url)->assertOk()->assertJson(['show' => false, 'retry' => 1]);
    $this->travel(1)->seconds();
    $this->postJson($url)->assertOk()->assertJsonPath('show', true);
    $sub->update(['ends_at' => now()->addMonth(), 'grace_ends_at' => now()->addMonth()->addDays(7)]);
    $this->postJson($url)->assertOk()->assertJson(['show' => false, 'retry' => 0]);
    foreach (['trial', 'suspended', 'expired'] as $status) {
        $sub->update(['status' => $status, 'suspended_from' => $status === 'suspended' ? 'active' : null, 'ends_at' => now()->addDay()]);
        $this->postJson($url)->assertOk()->assertJsonPath('retry', 0);
    }
    $version->update(['monthly_amount_minor' => 0]);
    $sub->update(['status' => 'active']);
    $this->postJson($url)->assertOk()->assertJsonPath('retry', 0);
});
