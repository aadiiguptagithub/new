<?php

use App\Domain\Billing\ProRenewal;
use App\Domain\Billing\SaasFinanceReport;
use App\Domain\Entitlements\BillingCycle;
use App\Domain\Entitlements\Models\Plan;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const PHASE_C_ADMIN = 'http://admin.atelier.test';

/** @return array<string, mixed> */
function phaseCPlanForm(array $prices): array
{
    return $prices + [
        'request_key' => (string) Str::uuid(), 'currency' => 'INR', 'seat_limit' => 5, 'project_limit' => 20,
        'storage_limit_gb' => '5', 'admin_password' => 'acceptance-test-passphrase',
    ];
}

function phaseCRunningSubscription(array $fixture, string $cycle = 'monthly', int $endsInDays = 3): object
{
    DB::table('tenant_subscriptions')->where('tenant_id', $fixture['tenant']->id)->update([
        'status' => 'active', 'cycle' => $cycle, 'starts_at' => now()->subDays(20),
        'ends_at' => now()->addDays($endsInDays), 'grace_ends_at' => now()->addDays($endsInDays + 7),
    ]);

    return DB::table('tenant_subscriptions')->where('tenant_id', $fixture['tenant']->id)->first();
}

test('a paid plan is never free on a billing term and the plan form refuses a missing yearly price', function () {
    $paid = (object) ['monthly_amount_minor' => 99900, 'quarterly_amount_minor' => 0, 'half_yearly_amount_minor' => 0, 'annual_amount_minor' => 0];
    $free = (object) ['monthly_amount_minor' => 0, 'quarterly_amount_minor' => 0, 'half_yearly_amount_minor' => 0, 'annual_amount_minor' => 0];
    expect(BillingCycle::amountFromVersion($paid, 'annual'))->toBe(1198800)
        ->and(BillingCycle::amountFromVersion($paid, 'half_yearly'))->toBe(599400)
        ->and(BillingCycle::amountFromVersion($free, 'annual'))->toBe(0);

    $this->withCredentials();
    $fixture = $this->entitlementFixture(false);
    $this->signIntoPanel($fixture['actor']);
    $create = fn (array $prices) => $this->postJson(PHASE_C_ADMIN.'/plans', phaseCPlanForm($prices + [
        'form' => 'create-plan', 'name' => 'Phase C plan', 'code' => 'phase-c-'.strtolower(Str::random(8)),
    ]));

    $create(['monthly_price' => '999.00', 'annual_price' => '0'])->assertJsonValidationErrors('annual_price');
    $create(['monthly_price' => '0', 'annual_price' => '9990.00'])->assertJsonValidationErrors('monthly_price');
    $create(['monthly_price' => '999.00', 'annual_price' => '9990.00', 'quarterly_price' => '3500.00'])->assertJsonValidationErrors('quarterly_price');
    $create(['monthly_price' => '0', 'annual_price' => '0', 'half_yearly_price' => '500.00'])->assertJsonValidationErrors('half_yearly_price');
    $create(['monthly_price' => '999.00', 'annual_price' => '9990.00', 'quarterly_price' => '2700.00'])->assertSuccessful();
});

test('a term price that was following the monthly price keeps following it when the monthly price changes', function () {
    $fixture = $this->entitlementFixture(false);
    $this->signIntoPanel($fixture['actor']);
    $code = 'phase-c-'.strtolower(Str::random(8));
    $this->from(PHASE_C_ADMIN.'/plans')->post(PHASE_C_ADMIN.'/plans', phaseCPlanForm([
        'form' => 'create-plan', 'name' => 'Phase C follow', 'code' => $code, 'monthly_price' => '1000.00', 'annual_price' => '10000.00',
    ]))->assertSessionHasNoErrors();
    $plan = Plan::query()->where('code', $code)->with('latestVersion')->firstOrFail();
    expect((int) $plan->latestVersion->quarterly_amount_minor)->toBe(300000)
        ->and((int) $plan->latestVersion->half_yearly_amount_minor)->toBe(600000);

    // The edit form sends back the prices it was showing; only the half-yearly one is a real discount.
    $this->from(PHASE_C_ADMIN.'/plans/'.$plan->public_id)->post(PHASE_C_ADMIN.'/plans/'.$plan->public_id.'/versions', phaseCPlanForm([
        'form' => 'version-plan', 'revision' => $plan->revision, 'monthly_price' => '1500.00', 'annual_price' => '15000.00',
        'quarterly_price' => '3000.00', 'half_yearly_price' => '5000.00',
    ]))->assertSessionHasNoErrors();

    $latest = $plan->fresh()->latestVersion()->firstOrFail();
    expect((int) $latest->monthly_amount_minor)->toBe(150000)
        ->and((int) $latest->quarterly_amount_minor)->toBe(450000)
        ->and((int) $latest->half_yearly_amount_minor)->toBe(500000);
});

test('every paid plan gets the grace days, whatever it is called', function () {
    $paid = (object) ['name' => 'Studio Business', 'plan_id' => 0, 'monthly_amount_minor' => 249900, 'quarterly_amount_minor' => 0, 'half_yearly_amount_minor' => 0, 'annual_amount_minor' => 2399000];
    $free = (object) ['name' => 'Studio Pro', 'plan_id' => 0, 'monthly_amount_minor' => 0, 'quarterly_amount_minor' => 0, 'half_yearly_amount_minor' => 0, 'annual_amount_minor' => 0];

    expect(ProRenewal::applies($paid, 'monthly'))->toBeTrue()
        ->and(ProRenewal::applies($paid, 'quarterly'))->toBeTrue()
        ->and(ProRenewal::applies($free, 'monthly'))->toBeFalse();
});

test('free plans stay out of the renewals due list while paid plans are listed', function () {
    $paid = $this->entitlementFixture();
    $free = $this->entitlementFixture();
    DB::table('plan_versions')->where('id', $free['plan']->latest_version_id)->update(['monthly_amount_minor' => 0, 'annual_amount_minor' => 0]);
    $paidSub = phaseCRunningSubscription($paid);
    $freeSub = phaseCRunningSubscription($free);
    // A leftover item from before the fix must be closed by the next refresh.
    DB::table('renewal_work')->insert(['tenant_id' => $free['tenant']->id, 'subscription_id' => $freeSub->id, 'due_at' => $freeSub->ends_at, 'kind' => 'renewal', 'created_at' => now()]);

    $this->withCredentials();
    $this->signIntoPanel($paid['actor']);
    $listed = fn (): array => $this->getJson(PHASE_C_ADMIN.'/api/v1/platform/renewals?per_page=100')->assertOk()->json('data.*.subscription');
    expect($listed())->not->toContain($freeSub->public_id);

    $this->artisan('renewals:refresh')->assertSuccessful();
    expect($listed())->toContain($paidSub->public_id)->not->toContain($freeSub->public_id);

    expect(DB::table('renewal_work')->where('subscription_id', $paidSub->id)->whereNull('resolved_at')->where('kind', 'renewal')->exists())->toBeTrue()
        ->and(DB::table('renewal_work')->where('subscription_id', $freeSub->id)->whereNull('resolved_at')->exists())->toBeFalse()
        ->and(DB::table('renewal_work')->where('subscription_id', $freeSub->id)->count())->toBe(1);
    $this->get(PHASE_C_ADMIN.'/renewals')->assertOk();
});

test('money a company paid stays in the finance report after the company is deleted', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $tenant = $fixture['tenant']->fresh();
    $issuedAt = now()->subDays(2);
    $invoice = [
        'tenant_id' => $tenant->id, 'plan_version_id' => $fixture['plan']->latest_version_id, 'company_name' => $tenant->name,
        'plan_name' => 'Acceptance plan', 'source' => 'manual', 'channel' => 'upi', 'cycle' => 'half_yearly', 'currency' => 'INR',
    ];
    DB::table('saas_invoices')->insert($invoice + ['number' => 'ABQ-MN-'.Str::ulid(), 'source_id' => 990000001, 'amount_minor' => 540000, 'issued_at' => $issuedAt]);
    // A cancelled invoice was never revenue.
    DB::table('saas_invoices')->insert($invoice + ['number' => 'ABQ-MN-'.Str::ulid(), 'source_id' => 990000002, 'amount_minor' => 70000, 'issued_at' => $issuedAt,
        'cancelled_at' => now(), 'cancelled_by' => $fixture['actor']->id, 'cancel_reason' => 'Entered twice']);
    $from = CarbonImmutable::now('UTC')->subDays(10);
    $until = CarbonImmutable::now('UTC')->addDay();
    $paidTotal = fn (): int => (int) app(SaasFinanceReport::class)->activity($from, $until, 'half_yearly', 'paid')
        ->where('company_name', $tenant->name)->sum('amount_minor');
    expect($paidTotal())->toBe(540000);

    $this->signIntoPanel($fixture['actor']);
    $this->deleteJson(PHASE_C_ADMIN.'/companies/'.$tenant->public_id, [
        'request_key' => (string) Str::uuid(), 'revision' => $tenant->revision, 'admin_password' => 'acceptance-test-passphrase',
    ])->assertOk()->assertJsonPath('deleted', true);

    expect(DB::table('saas_invoices')->where('tenant_id', $tenant->id)->count())->toBe(2)
        ->and(DB::table('saas_revenue_archive')->where('company_name', $tenant->name)->exists())->toBeFalse()
        ->and($paidTotal())->toBe(540000);
    $this->get(PHASE_C_ADMIN.'/reports?from='.$from->toDateString().'&to='.$until->toDateString().'&timezone=UTC')
        ->assertOk()->assertSee('Company deleted')->assertSee('owed in total');
});

test('admin billing screens show quarterly and half-yearly terms with their own price', function () {
    $fixture = $this->entitlementFixture();
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['quarterly_amount_minor' => 27000, 'half_yearly_amount_minor' => 0]);
    phaseCRunningSubscription($fixture, 'quarterly', 40);
    $this->signIntoPanel($fixture['actor']);

    $this->get(PHASE_C_ADMIN.'/subscriptions?company='.$fixture['tenant']->public_id)->assertOk()
        ->assertSee('Quarterly billing')->assertSee('270.00')->assertSee('/ 3 mo')
        ->assertSee('<option value="half_yearly">Half-Yearly</option>', false)
        ->assertSee('<option value="quarterly">Quarterly</option>', false);
    $this->get(PHASE_C_ADMIN.'/payments/manual?company='.$fixture['tenant']->public_id)->assertOk()->assertSee('(Quarterly) · ₹270.00');
    $this->withCredentials()->getJson(PHASE_C_ADMIN.'/api/v1/platform/companies-picker?scope=paid&q='.$fixture['tenant']->slug)->assertOk()
        ->assertJsonFragment(['label' => $fixture['tenant']->name.' · Acceptance plan (Quarterly) · ₹270.00']);
    $this->get(PHASE_C_ADMIN.'/reports')->assertOk()->assertSee('<option value="half_yearly"', false);

    // Monthly recurring revenue spreads a quarterly price over its three months; the dashboard shows the
    // same outstanding figure as the finance report.
    $mrr = (int) DB::table('tenant_subscriptions as ms')->join('plan_versions as mv', 'mv.id', '=', 'ms.plan_version_id')
        ->where('ms.tenant_id', $fixture['tenant']->id)->selectRaw(BillingCycle::sqlMonthlyCase('ms', 'mv').' as mrr')->value('mrr');
    expect($mrr)->toBe(9000);
    $this->get(PHASE_C_ADMIN.'/')->assertOk()->assertSee('Outstanding balance');
});
