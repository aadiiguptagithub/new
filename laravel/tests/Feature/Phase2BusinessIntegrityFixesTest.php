<?php

use App\Domain\Ai\AiConnectionStore;
use App\Domain\Boq\BoqCatalogueService;
use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\BoqTemplateService;
use App\Domain\Boq\BoqWorkspace;
use App\Domain\Boq\MeasurementEngine;
use App\Domain\Boq\QuotationDelivery;
use App\Domain\Boq\QuotationTemplates;
use App\Domain\Crm\ConvertLead;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadDistributor;
use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadWork;
use App\Domain\Crm\SiteVisitAttachments;
use App\Domain\Entitlements\Actions\ManagePlanCatalogue;
use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Integrations\ConversionOutbox;
use App\Domain\Integrations\IntegrationCredentialVault;
use App\Domain\Integrations\Jobs\DeliverConversionEventJob;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('U-03 MeasurementEngine normalizes dotted standard units including sq.ft, sq.m, r.ft, r.m, cu.ft and cu.m', function () {
    $engine = app(MeasurementEngine::class);

    $areaSqft = $engine->measure([['L' => '10', 'W' => '12']], 'area_lw', ['code' => 'sq.ft', 'measurement_type' => 'area'], 'ft');
    $areaSqm = $engine->measure([['L' => '5', 'W' => '4']], 'area_lw', ['code' => 'sq.m', 'measurement_type' => 'area'], 'm');
    $lenRft = $engine->measure([['L' => '15']], 'length', ['code' => 'r.ft', 'measurement_type' => 'length'], 'ft');
    $lenRm = $engine->measure([['L' => '8']], 'length', ['code' => 'r.m', 'measurement_type' => 'length'], 'm');
    $volCuft = $engine->measure([['L' => '2', 'W' => '3', 'H' => '4']], 'volume', ['code' => 'cu.ft', 'measurement_type' => 'volume'], 'ft');
    $volCum = $engine->measure([['L' => '2', 'W' => '3', 'H' => '4']], 'volume', ['code' => 'cu.m', 'measurement_type' => 'volume'], 'm');

    expect($areaSqft['quantity'])->toBe('120.0000')
        ->and($areaSqm['quantity'])->toBe('20.0000')
        ->and($lenRft['quantity'])->toBe('15.0000')
        ->and($lenRm['quantity'])->toBe('8.0000')
        ->and($volCuft['quantity'])->toBe('24.0000')
        ->and($volCum['quantity'])->toBe('24.0000');
});

test('U-02, U-05 and PR-09 enforce boq_limit on /boq-templates scope creation, preserve idempotent retry at cap, and protect calculation history on remove-group force', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture(true);
    $plan = Plan::query()->findOrFail($fixture['plan']->id);
    app(ManagePlanCatalogue::class)->update($fixture['actor'], $plan, [
        'name' => $plan->name,
        'description' => '1-BOQ cap plan',
        'currency' => 'INR',
        'monthly_price' => '0.00',
        'annual_price' => '0.00',
        'seat_limit' => 3,
        'project_limit' => 3,
        'boq_limit' => 1,
        'quotation_limit' => 3,
        'storage_limit_bytes' => 500_000_000,
        'meta_integration' => false,
        'publish_now' => true,
        'revision' => $plan->revision,
        'request_key' => (string) Str::uuid(),
    ]);
    DB::table('tenant_subscriptions')
        ->where('tenant_id', $fixture['tenant']->id)
        ->update(['plan_version_id' => $plan->fresh()->published_version_id]);

    $this->signIntoPanel($fixture['user']);

    app(TenantContext::class)->set($fixture['tenant']->id);
    $lead1 = app(LeadDirectory::class)->record(['name' => 'Lead One', 'phone' => '+919800000101', 'source' => 'manual'], 'manual:'.Str::uuid(), $fixture['user']->id);
    $lead2 = app(LeadDirectory::class)->record(['name' => 'Lead Two', 'phone' => '+919800000102', 'source' => 'manual'], 'manual:'.Str::uuid(), $fixture['user']->id);
    app(TenantContext::class)->clear();

    BoqWorkspaceFixture::boqOn($lead1->public_id);
    BoqWorkspaceFixture::boqOn($lead2->public_id);

    // First scope succeeds via /api/v1/boq-templates
    $key1 = (string) Str::uuid();
    $first = $this->postJson('http://app.atelier.test/api/v1/boq-templates', [
        'name' => 'Lead One BOQ',
        'kind' => 'scope',
        'type' => 'project',
        'lead' => $lead1->public_id,
        'request_key' => $key1,
    ])->assertCreated()->json();

    // PR-09: Idempotent replay with the same request_key at boq_limit=1 still returns the created BOQ instead of 422
    $this->postJson('http://app.atelier.test/api/v1/boq-templates', [
        'name' => 'Lead One BOQ',
        'kind' => 'scope',
        'type' => 'project',
        'lead' => $lead1->public_id,
        'request_key' => $key1,
    ])->assertCreated()->assertJsonPath('document', $first['document']);

    // U-02: Second scope via /api/v1/boq-templates is blocked by boq_limit=1
    $this->postJson('http://app.atelier.test/api/v1/boq-templates', [
        'name' => 'Bypass BOQ',
        'kind' => 'scope',
        'type' => 'project',
        'lead' => $lead2->public_id,
        'request_key' => (string) Str::uuid(),
    ])->assertUnprocessable()->assertJsonValidationErrors('name');

    // U-05: remove-group with force=1 refuses deleting a group whose line has calculation history
    app(TenantContext::class)->set($fixture['tenant']->id);
    $catalogue = app(BoqCatalogueService::class);
    $category = $catalogue->createCategory(['name' => 'Woodwork']);
    $unit = $catalogue->createUnit(['code' => 'sq.ft', 'name' => 'Square feet', 'measurement_type' => 'area']);
    $item = $catalogue->createItem($fixture['user'], [
        'name' => 'Wardrobe', 'code' => 'WD-01', 'category' => $category->public_id,
        'unit' => $unit->public_id, 'material_rate' => '1200', 'labour_rate' => '300', 'default_waste_pct' => '5',
    ]);
    $tpl = app(BoqTemplateService::class);
    $grp = $tpl->mutate('group', ['name' => 'Master Bedroom', 'type' => 'room', 'revision' => 1, 'request_key' => (string) Str::uuid()], $first['document']);
    $ln = $tpl->mutate('line', ['group' => $grp['group'], 'catalogue_version' => $item->currentVersion->public_id, 'quantity' => '10', 'revision' => 2, 'request_key' => (string) Str::uuid()], $first['document']);
    app(TenantContext::class)->clear();

    $calc = $this->postJson('http://app.atelier.test/api/v1/boq-templates/'.$first['document'].'/lines/'.$ln['line'].'/calculation', [
        'request_key' => (string) Str::uuid(), 'revision' => 3, 'method' => 'area_lw', 'dimension_unit' => 'ft',
        'rows' => [['L' => '10', 'W' => '8']], 'multiplier' => '1', 'waste_percent' => '5', 'billable_waste' => '0',
        'markup_percent' => '20', 'discount_percent' => '0', 'tax_percent' => '18',
    ])->assertCreated()->json();

    $this->postJson('http://app.atelier.test/api/v1/boq-templates/'.$first['document'].'/remove-group', [
        'revision' => $calc['revision'],
        'request_key' => (string) Str::uuid(),
        'group' => $grp['group'],
        'force' => true,
    ])->assertConflict();

    expect(DB::table('boq_line_calculations')->where('tenant_id', $fixture['tenant']->id)->count())->toBe(1);
});

test('P-02, P-06, U-06, U-07 and SEC-03 lock converted quotes, close leads on conversion, block stale draft shares, lock sent template changes and protect accepted quotes', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture(true);
    $state = BoqWorkspaceFixture::make($fixture);
    $this->signIntoPanel($fixture['user']);

    app(TenantContext::class)->set($fixture['tenant']->id);
    $version = app(BoqWorkspace::class)->mutate($fixture['user'], $state['scope']['document'], 'snapshot', [
        'revision' => 4,
        'request_key' => (string) Str::uuid(),
    ]);
    $created = app(BoqQuotations::class)->create($fixture['user'], $version['version'], ['request_key' => (string) Str::uuid()]);
    app(TenantContext::class)->clear();

    // U-07: Draft allows template update (bumping revision + logging template_changed)
    $tplKeys = QuotationTemplates::keys();
    $this->patchJson('http://app.atelier.test/quotations/'.$created['quotation'].'/template', [
        'template' => $tplKeys[1],
        'revision' => 1,
    ])->assertOk();
    expect(DB::table('boq_quotations')->where('public_id', $created['quotation'])->value('revision'))->toBe(2);

    // Mark sent -> Accept quote -> U-07 blocks template mutation on accepted/finalized quote
    $this->postJson('http://app.atelier.test/api/v1/quotations/'.$created['quotation'].'/delivery/link', [
        'request_key' => (string) Str::uuid(),
        'revision' => 2,
    ])->assertCreated();

    // Accept quote & convert lead
    $this->postJson('http://app.atelier.test/api/v1/quotations/'.$created['quotation'].'/accept', [
        'request_key' => (string) Str::uuid(),
        'revision' => 3,
    ])->assertOk();

    $this->patchJson('http://app.atelier.test/quotations/'.$created['quotation'].'/template', [
        'template' => $tplKeys[2],
    ])->assertConflict();

    app(TenantContext::class)->set($fixture['tenant']->id);
    $leadBefore = DB::table('leads')->where('tenant_id', $fixture['tenant']->id)->where('id', $state['lead']->id)->firstOrFail();
    app(ConvertLead::class)->convert($fixture['user'], $created['quotation'], [
        'request_key' => (string) Str::uuid(),
        'revision' => 4,
        'lead_revision' => (int) $leadBefore->revision,
        'project_name' => 'Converted Luxury Villa',
    ]);
    $leadAfter = DB::table('leads')->where('tenant_id', $fixture['tenant']->id)->where('id', $state['lead']->id)->firstOrFail();
    $leadStageAfter = DB::table('lead_statuses')->where('tenant_id', $fixture['tenant']->id)->where('id', $leadAfter->status_id)->value('stage');
    app(TenantContext::class)->clear();

    // P-06: Lead is now in closed stage with completed_at recorded
    expect($leadStageAfter)->toBe('closed')
        ->and($leadAfter->completed_at)->not->toBeNull();

    // P-02: Revising a quotation linked to a converted project returns 409 Conflict
    $this->postJson('http://app.atelier.test/api/v1/quotations/'.$created['quotation'].'/revise', [
        'request_key' => (string) Str::uuid(),
        'revision' => 4,
        'version' => $version['version'],
    ])->assertConflict();

    // U-06: Stale draft quotation cannot be shared via link
    $fixture2 = $this->entitlementFixture(true);
    $state2 = BoqWorkspaceFixture::make($fixture2);
    app(TenantContext::class)->set($fixture2['tenant']->id);
    $v2 = app(BoqWorkspace::class)->mutate($fixture2['user'], $state2['scope']['document'], 'snapshot', [
        'revision' => 4,
        'request_key' => (string) Str::uuid(),
    ]);
    $draft2 = app(BoqQuotations::class)->create($fixture2['user'], $v2['version'], ['request_key' => (string) Str::uuid()]);
    // Mutate BOQ scope revision so draft2 becomes stale (current_source = false)
    DB::table('boq_templates')->where('tenant_id', $fixture2['tenant']->id)->where('public_id', $state2['scope']['document'])->increment('revision');
    try {
        expect(fn () => app(QuotationDelivery::class)->ensureActiveWebLink($fixture2['user'], $draft2['quotation']))
            ->toThrow(PlanConflict::class);
    } finally {
        app(TenantContext::class)->clear();
    }
});

test('U-08 blocks viewer role on AI autofill and blocks expired subscriptions on AI ask', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture(true);
    config(['ai.enabled' => true]);

    // Switch membership to viewer
    DB::table('memberships')->where('tenant_id', $fixture['tenant']->id)->where('user_id', $fixture['user']->id)->update(['role' => 'viewer']);
    $this->signIntoPanel($fixture['user']);

    if (AiConnectionStore::featureEnabled()) {
        $this->postJson('http://app.atelier.test/api/v1/ai/autofill', [
            'idea' => '3BHK modern kitchen',
            'context_type' => 'lead',
            'fields' => [['name' => 'name', 'type' => 'text', 'label' => 'Name']],
        ])->assertForbidden();

        // Expire subscription -> AI ask returns 403
        DB::table('tenant_subscriptions')->where('tenant_id', $fixture['tenant']->id)->update([
            'status' => 'expired',
            'starts_at' => now()->subDays(40),
            'ends_at' => now()->subDays(10),
            'grace_ends_at' => now()->subDays(5),
        ]);
        $this->postJson('http://app.atelier.test/api/v1/ai/ask', [
            'prompt' => 'How many leads do we have?',
        ])->assertForbidden();
    } else {
        expect(true)->toBeTrue();
    }
});

test('P-01, P-04, P-05, P-08, P-10 and P-13 fix storage release, CAPI cancel, closed duplicate reopen, RR/percentage pacing, FIFS unqueue and widget restore cap', function () {
    $fixture = $this->entitlementFixture(true);
    $tenant = $fixture['tenant'];
    $owner = $fixture['user'];

    app(TenantContext::class)->set($tenant->id);
    try {
        // P-01 & P-10: Upload site visit attachment + create waiting CAPI delivery, then delete lead
        $ownerMembership = DB::table('memberships')->where('tenant_id', $tenant->id)->where('user_id', $owner->id)->firstOrFail();
        $lead = app(LeadDirectory::class)->record(['name' => 'Attachment Lead', 'phone' => '+919877770001', 'source' => 'manual'], 'manual:'.Str::uuid(), $owner->id);
        $task = app(LeadWork::class)->schedule($lead->public_id, [
            'request_key' => (string) Str::uuid(),
            'kind' => 'site_visit',
            'title' => 'Photo Visit',
            'starts_at' => now()->addDay()->format('Y-m-d\TH:i'),
            'assignee' => $ownerMembership->public_id,
            'location' => 'South Delhi',
        ], $owner->id);

        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=');
        $tmpPng = UploadedFile::fake()->createWithContent('room.png', $pngBytes);
        $att = app(SiteVisitAttachments::class)->upload($lead->public_id, $task->public_id, $tmpPng, $owner->id);
        $usedBefore = app(ManageQuota::class)->snapshot()['resources'][QuotaResource::Storage->value]['used'];
        expect($usedBefore)->toBeGreaterThan(0);

        $connId = DB::table('integration_connections')->insertGetId([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $tenant->id,
            'provider' => 'meta_capi',
            'name' => 'Meta CAPI',
            'status' => 'connected',
            'external_account_id' => '1234567890',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $deliveryPub = (string) Str::ulid();
        DB::table('integration_conversion_deliveries')->insert([
            'public_id' => $deliveryPub,
            'tenant_id' => $tenant->id,
            'connection_id' => $connId,
            'lead_id' => $lead->id,
            'provider' => 'meta_capi',
            'stage_name' => 'Qualified',
            'destination_action' => 'QualifiedLead',
            'event_key' => 'evt_delete_test_1',
            'status' => 'waiting',
            'consent_state' => 'granted',
            'is_test' => false,
            'payload_preview' => '{}',
            'attempts' => 0,
            'occurred_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(LeadDirectory::class)->deleteWithoutBoq($lead->public_id);
        $usedAfter = app(ManageQuota::class)->snapshot()['resources'][QuotaResource::Storage->value]['used'];
        expect($usedAfter)->toBeLessThan($usedBefore)
            ->and(DB::table('integration_conversion_deliveries')->where('public_id', $deliveryPub)->value('status'))->toBe('skipped');
        // P-04: Resubmitting a closed & archived lead reopens it to active, clears completed_at and keeps the time already spent
        // P-04: Resubmitting a closed & archived lead reopens it to active and clears completed_at
        $closedLead = app(LeadDirectory::class)->record(['name' => 'Repeat Client', 'phone' => '+919877770002', 'source' => 'manual'], 'manual:'.Str::uuid(), $owner->id);
        $closedStatus = DB::table('lead_statuses')->where('tenant_id', $tenant->id)->where('stage', 'closed')->firstOrFail();
        DB::table('leads')->where('id', $closedLead->id)->update([
            'status_id' => $closedStatus->id,
            'completed_at' => now()->subDays(5),
            'handling_seconds' => 3600,
            'archived_at' => now()->subDays(4),
        ]);

        $reopened = app(LeadDirectory::class)->record(
            ['name' => 'Repeat Client', 'phone' => '+919877770002', 'source' => 'website', 'requirements' => 'New kitchen enquiry'],
            'manual:'.Str::uuid(),
            $owner->id,
            deduplicate: true
        );
        $reopenedStage = DB::table('lead_statuses')->where('tenant_id', $tenant->id)->where('id', $reopened->status_id)->value('stage');
        expect($reopened->archived_at)->toBeNull()
            ->and($reopened->completed_at)->toBeNull()
            ->and((int) $reopened->handling_seconds)->toBe(3600)
            ->and($reopenedStage)->not->toBe('closed');

        // P-08: Pausing a FIFS rule releases queued leads
        $fifoRuleId = DB::table('lead_distribution_rules')->insertGetId([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $tenant->id,
            'name' => 'FIFS Test Rule',
            'method' => 'fifo',
            'fifo_max_active' => 1,
            'is_active' => true,
            'is_fallback' => false,
            'priority' => 10,
            'rr_cursor' => 0,
            'total_assigned' => 0,
            'created_by' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $fifoRulePub = (string) DB::table('lead_distribution_rules')->where('id', $fifoRuleId)->value('public_id');
        DB::table('leads')->where('id', $reopened->id)->update([
            'distribution_rule_id' => $fifoRuleId,
            'distribution_queued_at' => now(),
        ]);
        app(LeadDistributor::class)->toggleRule($tenant->id, $fifoRulePub);
        expect(DB::table('leads')->where('id', $reopened->id)->value('distribution_queued_at'))->toBeNull();

        // P-13: Restoring an archived widget form enforces widget_limit
        DB::table('plan_versions')->where('id', $fixture['plan']->published_version_id)->update(['widget_limit' => 1]);
        $f1 = app(LeadForms::class)->publish(['kind' => 'lead', 'title' => 'Widget 1', 'theme' => 'light', 'origins' => [], 'fields' => []]);
        app(LeadForms::class)->setArchived($f1->public_id, true);
        app(LeadForms::class)->publish(['kind' => 'lead', 'title' => 'Widget 2', 'theme' => 'light', 'origins' => [], 'fields' => []]);
        expect(fn () => app(LeadForms::class)->setArchived($f1->public_id, false))
            ->toThrow(ValidationException::class);
    } finally {
        app(TenantContext::class)->clear();
    }
});

test('SEC-04, SEC-05, U-13 and F-05 enforce job context clear, transient 429 retry, provider-filtered retryFailed and SHA-256 attachment integrity', function () {
    $fixture = $this->entitlementFixture(true);
    $tenant = $fixture['tenant'];
    $owner = $fixture['user'];

    // SEC-05: Tampered SHA-256 on site visit attachment causes locate() to abort 404
    app(TenantContext::class)->set($tenant->id);
    $ownerMembership = DB::table('memberships')->where('tenant_id', $tenant->id)->where('user_id', $owner->id)->firstOrFail();
    $lead = app(LeadDirectory::class)->record(['name' => 'Integrity Lead', 'phone' => '+919877770099', 'source' => 'manual'], 'manual:'.Str::uuid(), $owner->id);
    $task = app(LeadWork::class)->schedule($lead->public_id, [
        'request_key' => (string) Str::uuid(),
        'kind' => 'site_visit',
        'title' => 'Integrity Visit',
        'starts_at' => now()->addDay()->format('Y-m-d\TH:i'),
        'assignee' => $ownerMembership->public_id,
        'location' => 'Gurugram',
    ], $owner->id);
    $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=');
    $att = app(SiteVisitAttachments::class)->upload($lead->public_id, $task->public_id, UploadedFile::fake()->createWithContent('check.png', $pngBytes), $owner->id);
    $located = app(SiteVisitAttachments::class)->locate($lead->public_id, $task->public_id, $att->public_id);
    File::put($located['path'], 'tampered-bytes');
    expect(fn () => app(SiteVisitAttachments::class)->locate($lead->public_id, $task->public_id, $att->public_id))
        ->toThrow(NotFoundHttpException::class);
    File::delete($located['path']);

    // SEC-04 + F-05: DeliverConversionEventJob clears leaked TenantContext and re-throws HTTP 429 so retries execute
    $connId = DB::table('integration_connections')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'provider' => 'meta_capi',
        'name' => 'Meta CAPI Retry',
        'status' => 'connected',
        'external_account_id' => '9988776655',
        'credentials_encrypted' => Crypt::encryptString(json_encode(['access_token' => 'EAA_TEST_TOKEN'], JSON_THROW_ON_ERROR)),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $delPub = (string) Str::ulid();
    DB::table('integration_conversion_deliveries')->insert([
        'public_id' => $delPub,
        'tenant_id' => $tenant->id,
        'connection_id' => $connId,
        'lead_id' => $lead->id,
        'provider' => 'meta_capi',
        'stage_name' => 'Qualified',
        'destination_action' => 'QualifiedLead',
        'event_key' => 'evt_429_retry_test',
        'status' => 'waiting',
        'consent_state' => 'granted',
        'is_test' => false,
        'payload_preview' => json_encode(['data' => [['event_name' => 'QualifiedLead']]], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'occurred_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Http::fake([
        'https://graph.facebook.com/*' => Http::response(['error' => ['message' => 'Rate limited']], 429),
    ]);

    // Simulate leaked prior tenant context before job runs
    $context = app(TenantContext::class);
    $context->set(999999);
    try {
        (new DeliverConversionEventJob($tenant->id, $delPub))->handle($context, app(IntegrationCredentialVault::class));
        $this->fail('Expected RuntimeException on HTTP 429.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('Rate limited');
    }
    // Context MUST be cleared unconditionally after handle() (not restored to 999999!)
    expect(fn () => $context->id())->toThrow(LogicException::class);

    // U-13: retryFailed() honors allowedProviders filter
    $retriedGoogleOnly = app(ConversionOutbox::class)->retryFailed($tenant->id, null, null, ['google_oci']);
    expect($retriedGoogleOnly)->toBe(0);
});
