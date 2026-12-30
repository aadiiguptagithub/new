<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Entitlements\BillingCycle;
use App\Domain\Entitlements\EntitlementDenied;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\StorageAllowance;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** @param array<string, mixed> $overrides */
function phase6Order(int $tenantId, int $versionId, array $overrides = []): int
{
    return (int) DB::table('billing_orders')->insertGetId($overrides + [
        'public_id' => (string) Str::ulid(), 'tenant_id' => $tenantId, 'plan_version_id' => $versionId,
        'request_key_hash' => hash('sha256', (string) Str::uuid()), 'cycle' => 'monthly', 'amount_minor' => 99900, 'currency' => 'INR',
        'provider_account' => hash('sha256', 'phase6-test-account'), 'provider_mode' => 'test', 'status' => 'creating',
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

test('storage is shown in the same decimal units the admin typed it in', function () {
    expect(StorageAllowance::label(StorageAllowance::bytes('5')))->toBe('5 GB')
        ->and(StorageAllowance::label(StorageAllowance::bytes('1.5')))->toBe('1.5 GB')
        ->and(StorageAllowance::label(250000000))->toBe('250 MB')
        ->and(StorageAllowance::label(0))->toBe('0 MB');
});

test('reports price a quarterly or half-yearly subscription at its own term price', function () {
    $fixture = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;
    $subscription = DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->firstOrFail();
    DB::table('plan_versions')->where('id', $subscription->plan_version_id)->update([
        'monthly_amount_minor' => 100000, 'quarterly_amount_minor' => 270000, 'half_yearly_amount_minor' => 0, 'annual_amount_minor' => 960000,
    ]);
    $amount = function (string $cycle) use ($tenantId): int {
        DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->update(['cycle' => $cycle]);

        return (int) DB::table('tenant_subscriptions as s')->join('plan_versions as v', 'v.id', '=', 's.plan_version_id')
            ->where('s.tenant_id', $tenantId)->selectRaw(BillingCycle::sqlAmountCase().' as amount')->value('amount');
    };

    expect($amount('monthly'))->toBe(100000)
        ->and($amount('quarterly'))->toBe(270000)
        // No half-yearly price set: six months at the monthly price, never one month.
        ->and($amount('half_yearly'))->toBe(600000)
        ->and($amount('annual'))->toBe(960000);
});

test('a checkout nobody paid for a week is closed, a fresh one is left alone', function () {
    $fixture = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;
    $versionId = (int) DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->value('plan_version_id');
    $old = phase6Order($tenantId, $versionId, ['created_at' => now()->subDays(9)]);
    $fresh = phase6Order($tenantId, $versionId, ['created_at' => now()->subDays(2)]);

    $this->artisan('billing:expire-orders')->assertSuccessful();

    expect(DB::table('billing_orders')->where('id', $old)->value('status'))->toBe('cancelled')
        ->and(DB::table('billing_orders')->where('id', $fresh)->value('status'))->toBe('creating');
});

test('a plan limit shows a readable page in the browser and JSON to scripts', function () {
    $handler = app(ExceptionHandler::class);
    $denied = new EntitlementDenied('Your plan allows 2 team members.');

    $page = $handler->render(Request::create('http://app.atelier.test/team', 'GET'), $denied);
    expect($page->getStatusCode())->toBe(403)
        ->and($page->getContent())->toContain('Not included in your plan')->toContain('Your plan allows 2 team members.');

    $json = $handler->render(Request::create('http://app.atelier.test/team', 'GET', server: ['HTTP_ACCEPT' => 'application/json']), $denied);
    expect($json->getStatusCode())->toBe(403)
        ->and(json_decode((string) $json->getContent(), true)['code'])->toBe('ENTITLEMENT_DENIED');
});

test('the status every new lead starts in cannot be deleted', function () {
    $fixture = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;
    app(TenantContext::class)->set($tenantId);
    $directory = app(LeadDirectory::class);
    $directory->record(['name' => 'Phase Six Lead', 'phone' => '+9197'.random_int(10000000, 99999999), 'source' => 'manual'], (string) Str::uuid(), null);
    $new = DB::table('lead_statuses')->where('tenant_id', $tenantId)->where('code', 'new')->first();
    expect($new)->not->toBeNull();
    DB::table('leads')->where('tenant_id', $tenantId)->update(['status_id' => DB::table('lead_statuses')->where('tenant_id', $tenantId)->where('code', '<>', 'new')->value('id')]);

    expect(fn () => $directory->deleteStatus($new->public_id))->toThrow(PlanConflict::class, 'cannot be removed');
    expect(DB::table('lead_statuses')->where('id', $new->id)->exists())->toBeTrue();
});
