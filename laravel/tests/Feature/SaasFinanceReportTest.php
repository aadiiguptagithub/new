<?php

use App\Domain\Identity\Models\PlatformUser;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

function reportInvoice(array $fixture, int $source, string $date, array $changes = []): array
{
    return array_replace([
        'number' => 'ABQ-MN-'.Str::ulid(), 'tenant_id' => $fixture['tenant']->id, 'plan_version_id' => $fixture['plan']->published_version_id,
        'company_name' => $fixture['tenant']->name, 'plan_name' => $fixture['plan']->name, 'source' => 'manual', 'source_id' => $source,
        'channel' => 'cash', 'cycle' => 'monthly', 'amount_minor' => 10000, 'currency' => 'INR', 'issued_at' => $date,
    ], $changes);
}

test('B05 finance reports reconcile payment and approved refund dates at local midnight, including unpaid renewals and upgrades', function () {
    $this->travelTo(now()->parse('2026-11-30 12:00:00', 'UTC'));
    $fixture = $this->entitlementFixture();
    ['actor' => $maker, 'tenant' => $tenant, 'user' => $customer, 'plan' => $plan] = $fixture;
    $reviewer = PlatformUser::factory()->create(['role' => 'finance', 'password' => 'acceptance-test-passphrase']);
    $dangerous = ' =SUM(2,3)';
    $paid = reportInvoice($fixture, 92000001, '2026-11-29 18:30:00', ['company_name' => $dangerous, 'plan_name' => '+Demo']);
    DB::table('saas_invoices')->insert($paid);
    $older = reportInvoice($fixture, 92000002, '2026-11-29 18:29:59');
    $oldInvoice = DB::table('saas_invoices')->insertGetId($older);
    $annual = reportInvoice($fixture, 92000003, '2026-11-30 12:00:00', ['cycle' => 'annual', 'amount_minor' => 100000]);
    DB::table('saas_invoices')->insert($annual);
    foreach (['approved', 'pending'] as $state) {
        DB::table('saas_refunds')->insert([
            'tenant_id' => $tenant->id, 'invoice_id' => $oldInvoice, 'public_id' => (string) Str::ulid(),
            'reference' => Crypt::encryptString('REF-'.$state), 'reference_hash' => hash('sha256', 'finance-fixture-'.$state),
            'amount_minor' => 2500, 'state' => $state, 'recorded_by' => $maker->id,
            'reviewed_by' => $state === 'approved' ? $reviewer->id : null, 'reviewed_at' => $state === 'approved' ? '2026-11-30 08:00:00' : null,
            'request_key_hash' => hash('sha256', (string) Str::uuid()),
        ]);
    }
    $subscription = DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->firstOrFail();
    DB::table('tenant_subscriptions')->where('id', $subscription->id)->update([
        'status' => 'grace', 'starts_at' => '2026-10-30 06:00:00', 'ends_at' => '2026-11-30 06:00:00', 'grace_ends_at' => '2026-12-03 06:00:00',
    ]);
    DB::table('subscription_period_grants')->insert([
        'tenant_id' => $tenant->id, 'subscription_id' => $subscription->id, 'verification_hash' => hash('sha256', 'finance-grant'),
        'payload_hash' => hash('sha256', 'finance-grant-payload'), 'response' => '{}', 'created_at' => now(),
    ]);
    $free = $this->entitlementFixture();
    DB::table('plan_versions')->where('id', $free['plan']->published_version_id)->update(['monthly_amount_minor' => 0, 'annual_amount_minor' => 0]);
    $freeSubscription = DB::table('tenant_subscriptions')->where('tenant_id', $free['tenant']->id)->firstOrFail();
    $order = (string) Str::ulid();
    DB::table('billing_orders')->insert([
        'public_id' => $order, 'tenant_id' => $free['tenant']->id, 'plan_version_id' => $plan->published_version_id,
        'request_key_hash' => hash('sha256', $order), 'cycle' => 'monthly', 'amount_minor' => 10000,
        'currency' => 'INR', 'provider_mode' => 'test', 'provider_account' => hash('sha256', 'finance-report-fixture'),
        'status' => 'reconciling', 'upgrade_from_subscription_id' => $freeSubscription->id,
        'upgrade_from_version_id' => $freeSubscription->plan_version_id, 'upgrade_from_revision' => $freeSubscription->revision,
        'created_at' => '2026-11-30 07:00:00',
    ]);
    $base = 'http://admin.atelier.test/reports';
    $filters = ['from' => '2026-11-30', 'to' => '2026-11-30', 'timezone' => 'Asia/Kolkata', 'cycle' => 'monthly'];
    $this->withCredentials();
    $this->signIntoPanel($customer);
    // A studio's own /reports page is its lead analytics. It never carries the SaaS finance figures.
    $this->get('http://app.atelier.test/reports')->assertOk()->assertViewMissing('refunded')->assertViewMissing('unpaid');
    $this->signIntoPanel(PlatformUser::factory()->create(['role' => 'support', 'password' => 'acceptance-test-passphrase']));
    $this->get($base)->assertForbidden();
    $this->get($base.'/export?'.http_build_query($filters))->assertForbidden();
    $this->assertDatabaseMissing('platform_audit_events', ['action' => 'billing.finance.exported']);

    $this->signIntoPanel($reviewer);
    $report = $this->get($base.'?'.http_build_query($filters))->assertOk();
    $report->assertViewHas('paid', 10000)->assertViewHas('refunded', 2500)->assertViewHas('net', 7500)->assertViewHas('unpaid', 20000)
        ->assertSee($paid['number'])->assertSee($older['number'])->assertSee($order)->assertDontSee($annual['number']);
    $report->assertViewHas('entries', fn ($rows) => $rows->count() === 4);
    $this->get($base.'?'.http_build_query($filters + ['status' => 'unpaid']))->assertOk()
        ->assertViewHas('entries', fn ($rows) => $rows->count() === 2)->assertViewHas('net', 7500);
    $download = $this->get($base.'/export?'.http_build_query($filters))->assertOk()->assertDownload('saas-finance.csv')->streamedContent();
    $rows = array_map(fn (string $line) => str_getcsv($line, escape: ''), preg_split('/\r?\n/', rtrim($download)));
    expect($rows)->toHaveCount(5);
    $match = array_values(array_filter($rows, fn (array $row) => $row[2] === 'paid'))[0];
    expect($match)->toBe(['2026-11-30 00:00:00', 'Asia/Kolkata', 'paid', $paid['number'], 'Text: '.$dangerous, 'Text: +Demo', 'monthly', '10000', 'INR']);
    $this->assertDatabaseHas('platform_audit_events', ['action' => 'billing.finance.exported', 'actor_id' => $reviewer->id]);
    $this->getJson($base.'?'.http_build_query(array_replace($filters, ['to' => '2026-11-29'])))->assertUnprocessable();
    $this->getJson($base.'?timezone=Wrong%2FTimezone')->assertUnprocessable();
});

test('B05 report bounds a DST day, paginates deterministically and uses two ledger queries', function () {
    $fixture = $this->entitlementFixture(false);
    $this->signIntoPanel($fixture['actor']);
    $first = reportInvoice($fixture, 92000101, '2026-11-01 03:59:59');
    $last = reportInvoice($fixture, 92000102, '2026-11-02 05:00:00');
    $inside = array_map(fn (int $id) => reportInvoice($fixture, $id, '2026-11-01 04:00:00'), range(92000200, 92000226));
    $inside[] = reportInvoice($fixture, 92000300, '2026-11-02 04:59:59');
    DB::table('saas_invoices')->insert([$first, $last, ...$inside]);
    $url = 'http://admin.atelier.test/reports?from=2026-11-01&to=2026-11-01&timezone=America%2FNew_York&status=paid';
    DB::enableQueryLog();
    try {
        $report = $this->get($url)->assertOk()->assertViewHas('paid', 280000)
            ->assertDontSee($first['number'])->assertDontSee($last['number']);
        $queries = array_filter(DB::getQueryLog(), fn (array $item) => str_contains($item['query'], 'union all'));
        expect($queries)->toHaveCount(2);
        $pageOne = $report->viewData('entries');
        expect($pageOne->count())->toBe(25)->and($pageOne->hasMorePages())->toBeTrue();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
    $pageTwo = $this->get($url.'&page=2')->assertOk()->viewData('entries');
    expect($pageTwo->count())->toBe(3)->and($pageTwo->hasMorePages())->toBeFalse();
    expect($pageOne->getCollection()->pluck('event_key')->intersect($pageTwo->getCollection()->pluck('event_key')))->toBeEmpty();
});

test('invalid report filters keep the attempted timezone and suppress stale totals and export', function () {
    $fixture = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($fixture['actor']);
    $url = 'http://admin.atelier.test/reports';
    $this->from($url.'?cycle=annual')->followingRedirects()->get($url.'?timezone=Not%2FAZone&cycle=monthly')
        ->assertOk()->assertSee('valid timezone')->assertSee('value="Not/AZone"', false)
        ->assertSee('value="monthly" selected', false)->assertSee('Results are hidden')
        ->assertDontSee('Export revenue report')->assertDontSee('Payments received');
});
