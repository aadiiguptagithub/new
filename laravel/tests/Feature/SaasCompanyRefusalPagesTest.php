<?php

// What the SaaS Admin is told when a company action is refused.
//  1. A workspace slug another company already uses is a mistake in the form: the Add company drawer
//     comes back with the reason next to the field and with everything that was typed. No company is made.
//  2. Sending the very same request again (double click, back + resubmit) still answers with the first result.
//  3. A refusal on a company page (stale page, nothing to change) is a readable 409 that sends the admin
//     back to the company page; a refused change of a member is told on the company page itself.
//     Only the plan pages offer "Return to plans".
// Every rule is checked with several cases.

use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PlanCatalogue;

uses(DatabaseTransactions::class, EntitlementFixture::class, PlanCatalogue::class);

const SLUG_TAKEN = 'Another company already uses this workspace slug. Choose a different one.';
const COMPANY_ADMIN = 'http://admin.atelier.test';

function refusalCompanyPayload(array $overrides = []): array
{
    return array_replace(['request_key' => (string) Str::uuid(), 'form' => 'new-company', 'name' => 'Refusal Studio '.Str::random(8),
        'slug' => 'refusal-'.Str::lower((string) Str::ulid()), 'contact_name' => 'Studio Owner', 'contact_email' => Str::lower(Str::random(16)).'@example.test', 'city' => 'Jaipur'], $overrides);
}

it('keeps the Add company form open and names the slug when another company already uses it', function (string $case): void {
    Notification::fake();
    $this->planActor();
    $taken = Tenant::create(['name' => 'First studio', 'slug' => 'taken-'.Str::lower((string) Str::ulid())]);
    $payload = refusalCompanyPayload(['slug' => $taken->slug] + match ($case) {
        'owner invitation' => [],
        'owner password typed' => ['owner_password' => 'Refusal-pass-'.Str::random(12).'!9'],
        'with business details' => ['business_type' => 'architect', 'gstin' => '08ABCDE1234F1Z5', 'business_address' => '12 Test Marg'],
        'same name too' => ['name' => 'First studio'],
    });
    $before = DB::table('tenants')->count();
    $users = DB::table('users')->count();

    $this->withCredentials()->from(COMPANY_ADMIN.'/companies')->post(COMPANY_ADMIN.'/companies', $payload)
        ->assertRedirect(COMPANY_ADMIN.'/companies');

    $page = $this->get(COMPANY_ADMIN.'/companies')->assertOk();
    $page->assertSee(SLUG_TAKEN)
        ->assertSee('value="'.$payload['name'].'"', false)
        ->assertSee('value="'.$payload['contact_email'].'"', false)
        ->assertDontSee('Refresh this plan')
        ->assertDontSee('Return to plans');
    expect(DB::table('tenants')->count())->toBe($before)
        ->and(DB::table('users')->count())->toBe($users)
        ->and(DB::table('account_invitations')->where('email', $payload['contact_email'])->count())->toBe(0);
    Notification::assertNothingSent();
})->with(['owner invitation', 'owner password typed', 'with business details', 'same name too']);

it('answers the API with the slug as the field in error', function (string $slugOf): void {
    Notification::fake();
    $this->planActor();
    $taken = Tenant::create(['name' => 'First studio', 'slug' => 'taken-'.Str::lower((string) Str::ulid())]);
    $slug = $slugOf === 'taken' ? $taken->slug : 'free-'.Str::lower((string) Str::ulid());

    $response = $this->withCredentials()->postJson(COMPANY_ADMIN.'/api/v1/platform/companies', refusalCompanyPayload(['slug' => $slug]));

    if ($slugOf === 'taken') {
        $response->assertUnprocessable()->assertJsonPath('errors.slug.0', SLUG_TAKEN);
        expect(DB::table('tenants')->where('slug', $slug)->count())->toBe(1);
    } else {
        $response->assertCreated();
        $this->assertDatabaseHas('tenants', ['slug' => $slug]);
    }
})->with(['taken', 'free']);

it('still answers a repeated Add company request with the first result', function (int $times): void {
    Notification::fake();
    $this->planActor();
    $payload = refusalCompanyPayload();
    $first = $this->withCredentials()->postJson(COMPANY_ADMIN.'/api/v1/platform/companies', $payload)->assertCreated()->json('company');

    for ($i = 0; $i < $times; $i++) {
        $this->postJson(COMPANY_ADMIN.'/api/v1/platform/companies', $payload)->assertCreated()->assertJsonPath('company', $first);
    }

    expect(DB::table('tenants')->where('slug', $payload['slug'])->count())->toBe(1);
})->with([1, 3]);

it('refuses a second company on the same slug even with a new request key and other details', function (): void {
    Notification::fake();
    $this->planActor();
    $payload = refusalCompanyPayload();
    $this->withCredentials()->postJson(COMPANY_ADMIN.'/api/v1/platform/companies', $payload)->assertCreated();

    $this->postJson(COMPANY_ADMIN.'/api/v1/platform/companies', refusalCompanyPayload(['slug' => $payload['slug']]))
        ->assertUnprocessable()->assertJsonPath('errors.slug.0', SLUG_TAKEN);

    expect(DB::table('tenants')->where('slug', $payload['slug'])->count())->toBe(1);
});

it('sends the SaaS Admin back to the company page when a company action is refused', function (string $case): void {
    Notification::fake();
    $this->planActor();
    $company = Tenant::create(['name' => 'Refused studio', 'slug' => 'refused-'.Str::lower((string) Str::ulid()), 'contact_name' => 'Owner', 'contact_email' => 'owner-'.Str::lower(Str::random(8)).'@example.test']);
    $member = (string) Str::ulid();
    DB::table('memberships')->insert(['tenant_id' => $company->id, 'user_id' => User::factory()->create()->id, 'public_id' => $member, 'role' => 'sales', 'status' => 'active']);
    $page = COMPANY_ADMIN.'/companies/'.$company->public_id;
    $key = ['request_key' => (string) Str::uuid()];
    [$method, $path, $body, $reason] = match ($case) {
        'a stale profile edit' => ['patch', '', $key + ['revision' => 99, 'name' => 'Renamed', 'contact_name' => 'Owner', 'contact_email' => 'owner@example.test'], 'This company changed. Refresh before making another change.'],
        'a status the company already has' => ['post', '/status', $key + ['revision' => 1, 'status' => 'active'], 'The company already has this status.'],
        'a stale suspend' => ['post', '/status', $key + ['revision' => 7, 'status' => 'suspended'], 'This company changed. Refresh before making another change.'],
        'member access with nothing changed' => ['patch', '/members/'.$member, $key + ['revision' => 1, 'role' => 'sales', 'status' => 'active'], 'The membership already has this role and status.'],
        'a stale delete' => ['delete', '', $key + ['revision' => 42], 'This company changed. Refresh before deleting it.'],
    };

    $answer = $this->withCredentials()->from($page)->{$method}($page.$path, $body);
    if ($case === 'member access with nothing changed') {
        // The member form is on the company page itself: the reason is shown there, without an error page in between.
        $answer->assertStatus(302);
        $this->get((string) $answer->headers->get('Location'))->assertOk()->assertSee($reason)->assertSee('Refused studio')->assertDontSee('This could not be done');
    } else {
        $answer->assertStatus(409)
            ->assertSee($reason)
            ->assertSee('This could not be done')
            ->assertSee('Go back')
            ->assertSee('href="'.$page.'"', false)
            ->assertDontSee('Refresh this plan')
            ->assertDontSee('Return to plans');
    }
    $this->assertDatabaseHas('tenants', ['id' => $company->id, 'name' => 'Refused studio', 'status' => 'active', 'revision' => 1]);
    $this->assertDatabaseHas('memberships', ['public_id' => $member, 'role' => 'sales', 'status' => 'active']);
})->with(['a stale profile edit', 'a status the company already has', 'a stale suspend', 'member access with nothing changed', 'a stale delete']);

it('keeps the JSON answer of a refused company action for scripts', function (string $case): void {
    $this->planActor();
    $company = Tenant::create(['name' => 'Refused studio', 'slug' => 'refused-'.Str::lower((string) Str::ulid())]);
    $url = COMPANY_ADMIN.'/api/v1/platform/companies/'.$company->public_id;
    [$path, $body, $reason] = match ($case) {
        'same status' => ['/status', ['revision' => 1, 'status' => 'active'], 'The company already has this status.'],
        'stale status' => ['/status', ['revision' => 5, 'status' => 'suspended'], 'This company changed. Refresh before making another change.'],
    };

    $this->withCredentials()->postJson($url.$path, ['request_key' => (string) Str::uuid()] + $body)->assertStatus(409)
        ->assertExactJson(['message' => $reason, 'code' => 'PLAN_CONFLICT']);
})->with(['same status', 'stale status']);

//  4. A plan code another plan already uses is the same kind of mistake: the New plan drawer comes back with
//     the reason next to the code and everything that was typed; the same request sent again keeps its first answer.

const PLAN_CODE_TAKEN = 'Another plan already uses this code. Choose a different one.';

it('keeps the New plan form open and names the code when another plan already uses it', function (string $case): void {
    $this->planActor();
    $taken = $this->planPayload();
    $this->withCredentials()->postJson(COMPANY_ADMIN.'/api/v1/platform/plans', $taken)->assertCreated();
    $payload = $this->planPayload(['code' => $taken['code'], 'form' => 'create-plan'] + match ($case) {
        'same code, other name and price' => ['name' => 'Second plan', 'monthly_price' => '10.00', 'annual_price' => '100.00'],
        'same code, free plan' => ['name' => 'Free second', 'monthly_price' => '0', 'annual_price' => '0'],
        'same code, same name' => ['name' => $taken['name']],
    });
    $before = DB::table('plans')->count();

    $this->from(COMPANY_ADMIN.'/plans')->post(COMPANY_ADMIN.'/plans', $payload)->assertRedirect(COMPANY_ADMIN.'/plans');

    $this->get(COMPANY_ADMIN.'/plans')->assertOk()
        ->assertSee(PLAN_CODE_TAKEN)
        ->assertSee('value="'.$payload['name'].'"', false)
        ->assertDontSee('Refresh this plan');
    expect(DB::table('plans')->count())->toBe($before)
        ->and(DB::table('plans')->where('code', $taken['code'])->count())->toBe(1);
})->with(['same code, other name and price', 'same code, free plan', 'same code, same name']);

it('answers the API with the plan code as the field in error and keeps repeated requests safe', function (string $case): void {
    $this->planActor();
    $first = $this->planPayload();
    $created = $this->withCredentials()->postJson(COMPANY_ADMIN.'/api/v1/platform/plans', $first)->assertCreated()->json('data.id');

    $response = $this->postJson(COMPANY_ADMIN.'/api/v1/platform/plans', match ($case) {
        'new key, same code' => $this->planPayload(['code' => $first['code']]),
        'same key, same data' => $first,
        'same key, other price' => array_replace($first, ['monthly_price' => '42.00']),
        'new key, new code' => $this->planPayload(),
    });

    match ($case) {
        'new key, same code' => $response->assertUnprocessable()->assertJsonPath('errors.code.0', PLAN_CODE_TAKEN),
        'same key, same data' => $response->assertCreated()->assertJsonPath('data.id', $created),
        'same key, other price' => $response->assertConflict()->assertJsonPath('code', 'PLAN_CONFLICT'),
        'new key, new code' => $response->assertCreated(),
    };
    expect(DB::table('plans')->where('code', $first['code'])->count())->toBe(1);
})->with(['new key, same code', 'same key, same data', 'same key, other price', 'new key, new code']);

//  5. Staff without the company and subscription lists (Support) land on a home page that points to their own
//     work, not on a notice about modules still being developed. Every other role keeps the dashboard.

it('shows each SaaS role a home page about its own work', function (string $role, bool $ticketsLink): void {
    $this->planActor($role);

    $page = $this->withCredentials()->get(COMPANY_ADMIN.'/')->assertOk()
        ->assertDontSee('Business modules will become available')
        ->assertDontSee('A foundation for your work');

    if ($ticketsLink) {
        $page->assertSee('Open support tickets')->assertSee('href="'.COMPANY_ADMIN.'/tickets"', false)->assertSee('Manage account security');
        $this->get(COMPANY_ADMIN.'/tickets')->assertOk();
    } else {
        $page->assertDontSee('Open support tickets')->assertSee('Current trials');
    }
})->with([
    'support' => ['support', true],
    'owner' => ['owner', false],
    'finance' => ['finance', false],
    'operations' => ['operations', false],
]);
