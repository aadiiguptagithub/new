<?php

use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\EntitlementFixture;

uses(DatabaseTransactions::class, EntitlementFixture::class);

test('S02 scheduled expiry is repeatable and leaves no selected tenant behind', function () {
    ['tenant' => $tenant] = $this->entitlementFixture();
    app(TenantContext::class)->clear();
    $this->travel(15)->days();
    // Existing test records are preserved; verify this fixture and convergence,
    // without assuming it is the only subscription due in the database.
    $this->artisan('subscriptions:refresh')->expectsOutputToContain('Subscription transitions applied:')->assertSuccessful();
    $this->artisan('subscriptions:refresh')->expectsOutputToContain('applied: 0')->assertSuccessful();
    expect(DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->value('status'))->toBe('expired');
    expect(DB::table('subscription_events')->where('tenant_id', $tenant->id)->count())->toBe(2);
    expect(fn () => app(TenantContext::class)->id())->toThrow(LogicException::class);
});

test('a free plan is renewed before it lapses and a lapsed free workspace is restored', function () {
    ['tenant' => $tenant, 'plan' => $plan] = $this->entitlementFixture();
    app(TenantContext::class)->clear();
    DB::table('plan_versions')->where('id', $plan->latest_version_id)->update([
        'monthly_amount_minor' => 0, 'annual_amount_minor' => 0, 'quarterly_amount_minor' => 0, 'half_yearly_amount_minor' => 0,
    ]);
    $subscription = fn (): object => DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->firstOrFail();

    DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->update([
        'status' => 'active', 'cycle' => 'monthly', 'ends_at' => now()->addDay(), 'grace_ends_at' => now()->addDay(),
    ]);
    $this->artisan('subscriptions:refresh')->assertSuccessful();
    expect($subscription()->status)->toBe('active')
        ->and(now()->addDays(20)->lessThan($subscription()->ends_at))->toBeTrue();

    DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->update([
        'status' => 'expired', 'starts_at' => now()->subMonths(3), 'ends_at' => now()->subMonths(2), 'grace_ends_at' => now()->subMonths(2),
    ]);
    $this->artisan('subscriptions:refresh')->assertSuccessful();
    expect($subscription()->status)->toBe('active')
        ->and(now()->lessThan($subscription()->ends_at))->toBeTrue();

    $this->artisan('subscriptions:refresh')->assertSuccessful();
    expect(DB::table('subscription_events')->where('tenant_id', $tenant->id)->where('action', 'subscription.free_renewed')->count())->toBe(2);
});
