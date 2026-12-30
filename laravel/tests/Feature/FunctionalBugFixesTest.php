<?php

use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\BoqWorkspace;
use App\Domain\Boq\QuotationDelivery;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\PlanCatalogue;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class, PlanCatalogue::class);

test('BUG-01, BUG-02, BUG-04, BUG-09, BUG-12: SaaS Admin search, INR invoice KPIs, active dashboard nav and audit CSV changes column', function () {
    $fixture = $this->entitlementFixture();
    $actor = $this->planActor();
    $this->withCredentials();

    // BUG-09: Sidebar Dashboard link is active on both / and /dashboard
    $dashHtml = $this->get('http://admin.atelier.test/dashboard')->assertOk()->getContent();
    expect($dashHtml)->toContain('aria-current="page"');
    expect($dashHtml)->not->toContain('Customize SaaS Admin Theme &amp; Appearance');

    // BUG-02: Live platform search returns matching companies, plans and invoices
    $planVersionId = (int) $fixture['plan']->published_version_id;
    DB::table('saas_invoices')->insert([
        [
            'number' => 'ABQ-MN-INR999001',
            'tenant_id' => $fixture['tenant']->id,
            'plan_version_id' => $planVersionId,
            'company_name' => $fixture['tenant']->name,
            'plan_name' => 'Searchable Pro Plan',
            'source' => 'manual',
            'source_id' => 987001,
            'channel' => 'cash',
            'cycle' => 'monthly',
            'amount_minor' => 100000,
            'currency' => 'INR',
            'issued_at' => now(),
        ],
        [
            'number' => 'ABQ-MN-INR999002',
            'tenant_id' => $fixture['tenant']->id,
            'plan_version_id' => $planVersionId,
            'company_name' => $fixture['tenant']->name,
            'plan_name' => 'Studio Addon Plan',
            'source' => 'manual',
            'source_id' => 987002,
            'channel' => 'upi',
            'cycle' => 'annual',
            'amount_minor' => 50000,
            'currency' => 'INR',
            'issued_at' => now(),
        ],
    ]);

    $searchRes = $this->getJson('http://admin.atelier.test/api/v1/platform/search?q='.urlencode($fixture['tenant']->name))
        ->assertOk()
        ->json('groups');
    $groupLabels = collect($searchRes)->pluck('label')->all();
    expect($groupLabels)->toContain('Companies')->toContain('Invoices & Payments');

    // BUG-04: INR KPI totals accurately sum INR ledger rows
    $invoicesHtml = $this->get('http://admin.atelier.test/invoices?company='.$fixture['tenant']->public_id)
        ->assertOk()
        ->getContent();
    expect($invoicesHtml)->toContain('₹1,500.00');

    // BUG-03: /payments joins capture/manual records and supports method filtering independently of /invoices
    $upiPaymentsHtml = $this->get('http://admin.atelier.test/payments?company='.$fixture['tenant']->public_id.'&method=upi')
        ->assertOk()
        ->getContent();
    expect($upiPaymentsHtml)->toContain('Studio Addon Plan')->not->toContain('Searchable Pro Plan');

    // BUG-07: Dual-table company show page isolates members_per_page and events_per_page
    $companyShowHtml = $this->get('http://admin.atelier.test/companies/'.$fixture['tenant']->public_id.'?members_per_page=10')
        ->assertOk()
        ->getContent();
    expect($companyShowHtml)->toContain('members_per_page=50');

    // BUG-11: Searchable remote company picker JSON endpoint returns matching options
    $pickerOptions = $this->getJson('http://admin.atelier.test/api/v1/platform/companies-picker?scope=all&q='.urlencode($fixture['tenant']->name))
        ->assertOk()
        ->json('options');
    expect(collect($pickerOptions)->pluck('value')->all())->toContain($fixture['tenant']->public_id);

    // BUG-12: Audit CSV includes Changes column
    $csv = $this->get('http://admin.atelier.test/audit/export')
        ->assertOk()
        ->streamedContent();
    expect($csv)->toContain('Event,Action,Subject,Actor,Company,Changes,"Recorded UTC"');
});

test('BUG-14, BUG-15, BUG-17, BUG-18, BUG-21: accepted final guard, IST date/year boundary, 0-prefixed WhatsApp phone and valid-stage instalment remainder', function () {
    // 31 Dec 2026 20:00 UTC === 1 Jan 2027 01:30 IST
    $this->travelTo(CarbonImmutable::parse('2026-12-31 20:00:00 UTC'));
    $fixture = $this->entitlementFixture();
    // Sharing on WhatsApp is a plan feature.
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['personal_whatsapp' => true]);
    $state = BoqWorkspaceFixture::make($fixture);

    app(TenantContext::class)->set($fixture['tenant']->id);
    $ws = app(BoqWorkspace::class);

    // BUG-21: trailing invalid stage in raw JSON does not drop remainder from last valid stage
    DB::table('boq_templates')->where('public_id', $state['scope']['document'])->update([
        'quote_valid_until' => '2027-02-15',
        'payment_schedule' => json_encode([
            ['label' => 'Booking', 'percent' => '33.33'],
            ['label' => 'Handover', 'percent' => '66.67'],
            ['label' => '', 'percent' => '0'],
        ], JSON_THROW_ON_ERROR),
        'revision' => 5,
    ]);
    $summary = $ws->summary($ws->scope($state['scope']['document']));
    $scheduleSum = array_sum(array_column($summary['payment_schedule'], 'amount_minor'));
    expect($scheduleSum)->toBe((int) $summary['totals']['grand_total_minor']);

    $v1 = $ws->mutate($fixture['user'], $state['scope']['document'], 'snapshot', [
        'revision' => 5,
        'request_key' => (string) Str::uuid(),
    ])['version'];
    $quotations = app(BoqQuotations::class);
    $q1 = $quotations->create($fixture['user'], $v1, ['request_key' => (string) Str::uuid()]);

    // BUG-15: IST year 2027 & date 2027-01-01 used instead of UTC 2026-12-31
    expect($q1['number'])->toStartWith('Q-2027-');
    $q1Row = $quotations->find($q1['quotation']);
    $snap = json_decode((string) $q1Row->snapshot, true, flags: JSON_THROW_ON_ERROR);
    expect($snap['date'])->toBe('2027-01-01');

    // BUG-17: 0-prefixed 11-digit Indian number normalizes to 91XXXXXXXXXX. Sharing on WhatsApp marks the draft as sent, so the client never gets a PDF stamped Draft
    $share = app(QuotationDelivery::class)->shareDirect($fixture['user'], $q1['quotation'], [
        'channel' => 'whatsapp',
        'include' => 'weblink',
        'phone' => '09876543210',
    ]);
    expect($share['whatsapp_url'])->toStartWith('https://wa.me/919876543210?text=');
    expect($quotations->find($q1['quotation'])->status)->toBe('sent');

    $marked = $quotations->markSent($fixture['user'], $q1['quotation'], [
        'request_key' => (string) Str::uuid(),
        'channel' => 'whatsapp',
    ]);
    expect($marked['status'])->toBe('sent');

    // BUG-14: Accepting Q1 and running invalidate() for a higher revision does NOT wipe out accepted final Q1
    $q1Sent = $quotations->find($q1['quotation']);
    $quotations->transition($fixture['user'], $q1['quotation'], 'accept', [
        'revision' => (int) $q1Sent->revision,
        'request_key' => (string) Str::uuid(),
    ]);
    BoqQuotations::invalidate($fixture['tenant']->id, (int) $q1Sent->template_id, 99);
    $afterInvalidate = $quotations->find($q1['quotation']);
    expect($afterInvalidate->status)->toBe('accepted')->and((bool) $afterInvalidate->is_final)->toBeTrue();
    app(TenantContext::class)->clear();
});
