<?php

use App\Domain\Ai\AiPanelContextBuilder;
use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\Jobs\SendDirectQuotationEmail;
use App\Domain\Boq\QuotationDelivery;
use App\Domain\Boq\QuotationPdf;
use App\Domain\Crm\LeadDistributor;
use App\Domain\Crm\Models\LeadConversion;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Integrations\ConversionOutbox;
use App\Domain\Integrations\InboundLeadProcessor;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('T3-B1 atelier:seed-plans seeds and publishes the four baseline plans idempotently', function () {
    PlatformUser::factory()->create([
        'role' => 'owner',
        'status' => 'active',
        'password' => Hash::make('acceptance-test-passphrase'),
    ]);
    $codes = ['atelier-free', 'starter', 'interior-pro', 'studio-enterprise'];
    DB::table('plans')->whereIn('code', $codes)->update(['code' => DB::raw("CONCAT(code, '-old-', id)")]);

    expect(Artisan::call('atelier:seed-plans'))->toBe(0);

    foreach ($codes as $code) {
        $plan = DB::table('plans')->where('code', $code)->first();
        expect($plan)->not->toBeNull()
            ->and($plan->status)->toBe('published')
            ->and((int) $plan->published_version_id)->toBeGreaterThan(0)
            ->and(strlen((string) $plan->public_id))->toBe(26);
    }

    // Re-running must be idempotent
    expect(Artisan::call('atelier:seed-plans'))->toBe(0);
    expect(DB::table('plans')->whereIn('code', $codes)->count())->toBe(4);
});

test('T3-B2 and T3-B3 expose scannerReady when COMPANY_SCAN_REQUIRED is false and require currency with prices', function () {
    $platformOwner = PlatformUser::factory()->create([
        'role' => 'owner',
        'status' => 'active',
        'password' => Hash::make('acceptance-test-passphrase'),
    ]);
    $this->withCredentials();
    $this->signIntoPanel($platformOwner);

    config()->set('company_documents.required', false);
    $res = $this->get('http://admin.atelier.test/companies');
    $res->assertOk();
    $res->assertViewHas('scannerReady', true);

    // T3-B3: plan update with prices but missing currency must fail validation (not 500)
    $planPublic = (string) Str::ulid();
    $planId = DB::table('plans')->insertGetId([
        'public_id' => $planPublic,
        'code' => 'phase6-plan-'.strtolower(Str::random(6)),
        'name' => 'Phase 6 Draft Plan',
        'description' => 'Draft',
        'status' => 'draft',
        'created_by' => $platformOwner->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('plan_versions')->insert([
        'public_id' => (string) Str::ulid(),
        'plan_id' => $planId,
        'version' => 1,
        'name' => 'Phase 6 Draft Plan',
        'description' => 'Draft',
        'currency' => 'INR',
        'monthly_amount_minor' => 0,
        'annual_amount_minor' => 0,
        'seat_limit' => 3,
        'project_limit' => 3,
        'storage_limit_bytes' => 262144000,
        'boq_limit' => 3,
        'quotation_limit' => 3,
        'widget_limit' => 4,
        'meta_integration' => false,
        'google_integration' => false,
        'created_by' => $platformOwner->id,
        'created_at' => now(),
    ]);

    $this->patchJson("http://admin.atelier.test/plans/{$planPublic}", [
        'name' => 'Updated Plan',
        'monthly_price' => '999',
        'annual_price' => '9990',
        'seat_limit' => 5,
        'project_limit' => 50,
        'storage_mb' => 2048,
    ])->assertUnprocessable()->assertJsonValidationErrors(['currency']);
});

test('T1-01 and T1-02 mark-all-read uses tenant-scoped session key and /notifications receives topbar notifications', function () {
    $fixture = $this->entitlementFixture(true);
    $owner = $fixture['user'];
    $tenant = $fixture['tenant'];

    $this->withCredentials();
    $this->signIntoPanel($owner);

    $this->post('http://app.atelier.test/notifications/read', [
        'signature' => 'test-sig-123',
    ])->assertRedirect();

    $page = $this->get('http://app.atelier.test/notifications');
    $page->assertOk();
    $page->assertViewHas('topbarNotifications');
    $page->assertViewHas('notificationsReadAt', fn ($val): bool => is_string($val) && $val !== '');
});

test('T1-03 long custom role names up to 60 chars truncate slug cleanly to <= 40 chars without DB error', function () {
    $fixture = $this->entitlementFixture(true);
    $owner = $fixture['user'];
    $tenant = $fixture['tenant'];

    $this->withCredentials();
    $this->signIntoPanel($owner);

    $longName = 'Senior Interior Commercial Estimation And Procurement Lead';
    expect(mb_strlen($longName))->toBeGreaterThan(45);

    $this->postJson('http://app.atelier.test/team/roles', [
        'name' => $longName,
        'permissions' => [Permission::ReadWorkspace->value, Permission::EditLeads->value],
    ])->assertCreated();

    $slug = (string) DB::table('workspace_roles')
        ->where('tenant_id', $tenant->id)
        ->where('name', $longName)
        ->value('slug');
    expect($slug)->not->toBe('')
        ->and(mb_strlen($slug))->toBeLessThanOrEqual(40);
});

test('T1-06 paused connector skips webhook ingest before creating or incrementing form mappings', function () {
    $fixture = $this->entitlementFixture(true);
    $tenant = $fixture['tenant'];

    $connId = DB::table('integration_connections')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'provider' => 'website',
        'name' => 'Paused Site',
        'status' => 'paused',
        'site_key' => 'ssk_'.strtolower(Str::random(24)),
        'external_account_id' => 'https://paused.example.com',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $conn = DB::table('integration_connections')->where('id', $connId)->first();

    $res = app(InboundLeadProcessor::class)->ingest(
        connection: $conn,
        externalEventId: 'evt-paused-1',
        externalFormId: 'form-should-not-create',
        rawFields: ['name' => 'Paused Lead', 'email' => 'paused@example.com'],
        rawAttribution: [],
        pageUrl: 'https://paused.example.com/contact',
        consentState: 'granted',
        isTest: false,
    );

    expect($res['status'])->toBe('skipped');
    expect(DB::table('integration_form_mappings')
        ->where('tenant_id', $tenant->id)
        ->where('connection_id', $connId)
        ->count())->toBe(0);
});

test('T2-01 SendDirectQuotationEmail releases send_queued draft when sender is suspended before job runs', function () {
    $fixture = $this->entitlementFixture(true);
    $owner = $fixture['user'];
    $tenant = $fixture['tenant'];

    $this->withCredentials();
    $this->signIntoPanel($owner);
    $leadPublic = $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Queued Mail Lead',
        'email' => 'client@example.com',
        'source' => 'manual',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');
    BoqWorkspaceFixture::boqOn($leadPublic);
    $this->post("http://app.atelier.test/leads/{$leadPublic}/boq", [
        'name' => 'Queued Quote BOQ',
        'request_key' => (string) Str::uuid(),
    ])->assertRedirect();

    $leadId = (int) DB::table('leads')->where('tenant_id', $tenant->id)->where('public_id', $leadPublic)->value('id');
    $scope = DB::table('boq_templates')->where('tenant_id', $tenant->id)->where('lead_id', $leadId)->firstOrFail();
    $verId = DB::table('boq_workspace_versions')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'template_id' => $scope->id,
        'scope_revision' => $scope->revision,
        'snapshot' => json_encode(['ready' => true, 'name' => 'Queued Quote BOQ', 'lead' => ['name' => 'Queued Mail Lead', 'email' => 'client@example.com', 'phone' => null], 'lines' => [], 'charge_label' => null, 'totals' => ['subtotal_minor' => 100000, 'discount_minor' => 0, 'taxable_minor' => 100000, 'tax_minor' => 18000, 'total_minor' => 118000, 'additional_charge_minor' => 0, 'charge_tax_minor' => 0, 'grand_total_minor' => 118000]], JSON_THROW_ON_ERROR),
        'snapshot_hash' => hash('sha256', 'v-queued-p6'),
        'created_by' => $owner->id,
        'created_at' => now(),
    ]);

    $quotePublic = (string) Str::ulid();
    $quoteId = DB::table('boq_quotations')->insertGetId([
        'public_id' => $quotePublic,
        'tenant_id' => $tenant->id,
        'template_id' => $scope->id,
        'workspace_version_id' => $verId,
        'lead_id' => $leadId,
        'number' => 'QT-P6-001',
        'edition' => 1,
        'source_revision' => $scope->revision,
        'status' => 'send_queued',
        'is_final' => false,
        'snapshot' => json_encode(['company' => ['name' => 'Studio']], JSON_THROW_ON_ERROR),
        'snapshot_hash' => str_repeat('b', 64),
        'revision' => 1,
        'created_by' => $owner->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Suspend the sender before the queued mail job runs
    User::whereKey($owner->id)->update(['status' => 'suspended']);

    $job = new SendDirectQuotationEmail(
        tenantId: $tenant->id,
        actorId: $owner->id,
        quotationPublicId: $quotePublic,
        toEmail: 'client@example.com',
        include: 'pdf_only',
        bodyText: 'Please find attached.',
    );
    $job->handle(
        app(TenantContext::class),
        app(BoqQuotations::class),
        app(QuotationDelivery::class),
        app(QuotationPdf::class),
    );

    $updated = DB::table('boq_quotations')->where('id', $quoteId)->first();
    expect($updated->status)->toBe('draft')
        ->and((int) $updated->revision)->toBe(2);
    expect(DB::table('boq_quotation_events')
        ->where('tenant_id', $tenant->id)
        ->where('quotation_id', $quoteId)
        ->where('kind', 'email_failed')
        ->exists())->toBeTrue();
});

test('T2-02 LeadConversionPolicy ignores stale request membership attribute on POST and rejects suspended member', function () {
    $fixture = $this->entitlementFixture(true);
    $owner = $fixture['user'];
    $tenant = $fixture['tenant'];

    $membership = DB::table('memberships')->where('tenant_id', $tenant->id)->where('user_id', $owner->id)->first();
    $postRequest = Request::create('/conversions', 'POST');
    $postRequest->attributes->set('membership', (object) [
        'tenant_id' => $tenant->id,
        'user_id' => $owner->id,
        'role' => 'owner',
        'custom_role_permissions' => null,
    ]);
    app()->instance('request', $postRequest);

    // Suspend membership in DB while stale attribute still says owner/active
    DB::table('memberships')->where('id', $membership->id)->update(['status' => 'suspended']);

    $tenantContext = app(TenantContext::class);
    $tenantContext->set($tenant->id);
    try {
        expect(Gate::forUser($owner)->allows('create', LeadConversion::class))->toBeFalse();
    } finally {
        $tenantContext->clear();
    }
});

test('T2-04 and T2-05 ConversionOutbox parses formatted INR budgets and AiPanelContextBuilder reads quotation snapshots', function () {
    $fixture = $this->entitlementFixture(true);
    $owner = $fixture['user'];
    $tenant = $fixture['tenant'];

    $payload = app(ConversionOutbox::class)->buildPayload(
        connection: (object) ['provider' => 'meta_capi'],
        settings: ['currency' => 'INR', 'send_lead_value' => true, 'match_keys' => ['email']],
        lead: (object) [
            'public_id' => (string) Str::ulid(),
            'name' => 'Aarav Sharma',
            'email' => 'aarav@example.com',
            'phone' => '+919876543210',
            'city' => 'Mumbai',
            'intake' => json_encode(['budget' => '₹12,50,000.00'], JSON_THROW_ON_ERROR),
        ],
        provenance: [],
        destinationAction: 'ConvertedLead',
        eventKey: 'evt-budget-1',
        occurredAt: CarbonImmutable::now(),
        isTest: false,
    );

    expect($payload['data'][0]['custom_data']['value'] ?? null)->toBe(1250000.0);

    // T2-04: AiPanelContextBuilder reads recipient.name & amounts.total_minor
    $this->withCredentials();
    $this->signIntoPanel($owner);
    $leadPublic = $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Meera Kapoor',
        'email' => 'meera@example.com',
        'source' => 'manual',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');
    BoqWorkspaceFixture::boqOn($leadPublic);
    $this->post("http://app.atelier.test/leads/{$leadPublic}/boq", [
        'name' => 'Villa Scope',
        'request_key' => (string) Str::uuid(),
    ])->assertRedirect();

    $leadId = (int) DB::table('leads')->where('tenant_id', $tenant->id)->where('public_id', $leadPublic)->value('id');
    $scope = DB::table('boq_templates')->where('tenant_id', $tenant->id)->where('lead_id', $leadId)->firstOrFail();
    $verId = DB::table('boq_workspace_versions')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'template_id' => $scope->id,
        'scope_revision' => $scope->revision,
        'snapshot' => json_encode(['ready' => true, 'name' => 'Villa Scope', 'lead' => ['name' => 'Meera Kapoor', 'email' => 'meera@example.com', 'phone' => null], 'lines' => [], 'charge_label' => null, 'totals' => ['subtotal_minor' => 25000000, 'discount_minor' => 0, 'taxable_minor' => 25000000, 'tax_minor' => 4500000, 'total_minor' => 29500000, 'additional_charge_minor' => 0, 'charge_tax_minor' => 0, 'grand_total_minor' => 29500000]], JSON_THROW_ON_ERROR),
        'snapshot_hash' => hash('sha256', 'v-ai-p6'),
        'created_by' => $owner->id,
        'created_at' => now(),
    ]);
    $quotePublic = (string) Str::ulid();
    DB::table('boq_quotations')->insert([
        'public_id' => $quotePublic,
        'tenant_id' => $tenant->id,
        'template_id' => $scope->id,
        'workspace_version_id' => $verId,
        'lead_id' => $leadId,
        'number' => 'QT-AI-101',
        'edition' => 1,
        'source_revision' => $scope->revision,
        'status' => 'draft',
        'is_final' => false,
        'snapshot' => json_encode([
            'recipient' => ['name' => 'Meera Kapoor'],
            'lines' => [
                [
                    'name' => 'Italian Marble Flooring',
                    'quantity' => 500,
                    'unit' => 'sqft',
                    'amounts' => ['total_minor' => 25000000],
                ],
            ],
        ], JSON_THROW_ON_ERROR),
        'snapshot_hash' => str_repeat('d', 64),
        'revision' => 1,
        'created_by' => $owner->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $req = Request::create('/quotations/'.$quotePublic, 'GET');
    $req->setUserResolver(fn () => $owner);
    Auth::guard('web')->setUser($owner);

    $tenantContext = app(TenantContext::class);
    $tenantContext->set($tenant->id);
    try {
        $built = app(AiPanelContextBuilder::class)->build($req, Panel::Workspace, '/quotations/'.$quotePublic);
    } finally {
        $tenantContext->clear();
    }

    $detail = $built['context']['focused_record'] ?? [];
    expect($detail['client_name'] ?? null)->toBe('Meera Kapoor')
        ->and($detail['line_items'][0]['description'] ?? null)->toBe('Italian Marble Flooring')
        ->and($detail['line_items'][0]['unit'] ?? null)->toBe('sqft')
        ->and($detail['line_items'][0]['amount_inr'] ?? null)->toContain('2,50,000');
});

test('T2-06 LeadDistributor rejects rules when all targets are unticked', function () {
    $fixture = $this->entitlementFixture(true);
    $owner = $fixture['user'];
    $tenant = $fixture['tenant'];

    $memberPublic = (string) DB::table('memberships')
        ->where('tenant_id', $tenant->id)
        ->where('user_id', $owner->id)
        ->value('public_id');

    expect(fn () => app(LeadDistributor::class)->saveRule($tenant->id, null, [
        'name' => 'All Unticked Rule',
        'method' => 'round_robin',
        'match_mode' => 'all',
        'is_active' => true,
        'is_fallback' => false,
        'conditions' => [],
        'targets' => [
            ['membership_public_id' => $memberPublic, 'weight' => 100, 'is_active' => false],
        ],
    ], $owner->id))->toThrow(ValidationException::class);
});
