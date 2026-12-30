<?php

use App\Domain\Boq\BoqWorkspace;
use App\Domain\Identity\Panel;
use App\Domain\Tenancy\TenantContext;
use App\Support\UiCatalogue;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('V61 additions render edit drawers on taxonomy and catalogue, insights on cost reports, and duplicate + copy + preview on forms and widget studio', function () {
    ['user' => $owner] = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($owner);

    $catId = $this->postJson('http://app.atelier.test/api/v1/taxonomy/categories', ['name' => 'Joinery', 'trade' => 'Wood'])
        ->assertCreated()->json('category.public_id');
    $this->postJson('http://app.atelier.test/api/v1/taxonomy/subcategories', ['category' => $catId, 'name' => 'Kitchen'])
        ->assertCreated();
    $unitId = $this->postJson('http://app.atelier.test/api/v1/catalogue/units', ['code' => 'sqft', 'name' => 'Square feet', 'measurement_type' => 'area'])
        ->assertCreated()->json('unit.public_id');
    $itemId = $this->postJson('http://app.atelier.test/api/v1/catalogue/items', [
        'code' => 'KIT-01', 'name' => 'Base Unit', 'category' => $catId, 'unit' => $unitId, 'material_rate' => '1200.00', 'labour_rate' => '300.00',
    ])->assertCreated()->json('item.public_id');

    $this->get('http://app.atelier.test/taxonomy')
        ->assertOk()
        ->assertSee('Save category')
        ->assertSee('Save subcategory');

    $this->get('http://app.atelier.test/catalogue')
        ->assertOk()
        ->assertSee('View details');

    $this->get("http://app.atelier.test/catalogue/items/{$itemId}")
        ->assertOk()
        ->assertSee('Save new rate version');

    $this->get('http://app.atelier.test/reports/cost-margins')
        ->assertOk()
        ->assertSee('Cost reports & margins')
        ->assertSee('BOQ value (pre-tax)')
        ->assertSee('Quotation total (with tax)')
        ->assertSee('Budget health')
        ->assertSee('Cost distribution by trade')
        ->assertSee('Room-by-room investment')
        ->assertSee('Quotation & tax report');

    $navGroups = app(UiCatalogue::class)->groups(Panel::Workspace, 'owner');
    expect(collect($navGroups['Sales'] ?? [])->pluck('label')->all())->toContain('Cost reports')
        ->and(collect($navGroups['Forms & Widgets'] ?? [])->pluck('label')->all())->toContain('Lead Forms', 'Call Questionnaires', 'Popup Form Designs')
        ->and(collect($navGroups['Studio Settings'] ?? [])->pluck('label')->all())->toContain('Company profile', 'Workspace Defaults', 'Lead Statuses', 'Theme & Appearance', 'Team & Roles')
        ->and(collect($navGroups['Studio Settings'] ?? [])->pluck('label')->all())->not->toContain('Cost reports', 'SMTP & Transactional Email', 'reCAPTCHA & Security', 'Meta & widget integrations')
        ->and(collect($navGroups['Support & Updates'] ?? [])->pluck('label')->all())->toContain('Knowledge Base', 'Support Tickets', 'Announcements')
        ->and(collect($navGroups['Account & Billing'] ?? [])->pluck('label')->all())->toBe(['Plan & Billing'])
        ->and(collect($navGroups['Account & Billing'] ?? [])->pluck('label')->all())->not->toContain('My Workspaces');

    $formId = $this->postJson('http://app.atelier.test/lead-forms', [
        'kind' => 'lead',
        'title' => 'Studio Enquiry',
        'definition' => "Budget | text | required\nCity | text",
        'theme' => 'orange',
        'revision' => 0,
    ])->assertOk()->json('data.id');

    $this->get('http://app.atelier.test/lead-forms')
        ->assertOk()
        ->assertSee('Header Popup Code')
        ->assertSee('Copy');

    $this->get("http://app.atelier.test/lead-forms/{$formId}")
        ->assertOk()
        ->assertSee('Copy hosted link')
        ->assertSee('Copy iframe embed')
        ->assertSee('Copy button embed');

    $dupId = $this->postJson("http://app.atelier.test/lead-forms/{$formId}/duplicate")
        ->assertCreated()
        ->json('data.id');
    expect($dupId)->not->toBe($formId);

    $this->get("http://app.atelier.test/settings/widget-studio?form={$formId}")
        ->assertOk()
        ->assertSee('Popup Form Designs')
        ->assertSee('Live Website Popup Preview')
        ->assertSee('Save colors');
});

test('V61 batch 2 covers live search, quote terms settings, status delete, form archive/restore, and template counts + clone group', function () {
    ['user' => $owner, 'tenant' => $tenant] = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($owner);

    // 1. Workspace settings quote_terms & quote_footer
    $this->patch(route('workspace.settings.update'), [
        'revision' => 0,
        'project_types' => "Residential interiors\nModular kitchen",
        'property_types' => "Apartment\nVilla",
        'markup_percent' => '15',
        'discount_percent' => '5',
        'tax_percent' => '18',
        'brand_name' => 'Studio Craft',
        'brand_tagline' => 'Precision interiors',
        'quote_footer' => 'Valid for 15 days.',
        'quote_terms' => '50% advance on confirmation.',
    ])->assertRedirect(route('workspace.settings.edit'));

    $this->get(route('workspace.settings.edit'))
        ->assertOk()
        ->assertSee('Valid for 15 days.')
        ->assertSee('50% advance on confirmation.');

    // 2. Lead status delete
    $this->postJson('http://app.atelier.test/api/v1/leads/statuses', [
        'status_name' => 'Custom Temp Status',
        'stage' => 'active',
    ])->assertCreated();
    $tempStatus = DB::table('lead_statuses')
        ->where('tenant_id', $tenant->id)
        ->where('name', 'Custom Temp Status')
        ->firstOrFail();

    $this->get('http://app.atelier.test/settings/lead-statuses')
        ->assertOk()
        ->assertSee('Custom Temp Status')
        ->assertSee('Delete');

    $this->deleteJson("http://app.atelier.test/api/v1/leads/statuses/{$tempStatus->public_id}")
        ->assertOk()
        ->assertJsonPath('deleted', true);

    // 3. Lead form archive & restore
    $formId = $this->postJson('http://app.atelier.test/lead-forms', [
        'kind' => 'lead',
        'title' => 'Archiveable Form',
        'definition' => 'Scope | text | required',
        'theme' => 'orange',
        'revision' => 0,
    ])->assertOk()->json('data.id');

    $this->patchJson("http://app.atelier.test/lead-forms/{$formId}/archive")
        ->assertOk()
        ->assertJsonPath('archived', true);

    $this->get('http://app.atelier.test/lead-forms?status=archived')
        ->assertOk()
        ->assertSee('Archiveable Form')
        ->assertSee('Restore');

    $this->patchJson("http://app.atelier.test/lead-forms/{$formId}/restore")
        ->assertOk()
        ->assertJsonPath('restored', true);

    // 4. BOQ templates counts & clone-group + live search
    $tplId = $this->postJson('http://app.atelier.test/api/v1/boq-templates', [
        'request_key' => (string) Str::uuid(),
        'name' => 'Master 3BHK Template',
        'kind' => 'template',
        'type' => 'project',
    ])->assertCreated()->json('document');

    $groupId = $this->postJson("http://app.atelier.test/api/v1/boq-templates/{$tplId}/group", [
        'request_key' => (string) Str::uuid(),
        'revision' => 1,
        'name' => 'Living Room',
        'type' => 'room',
    ])->assertOk()->json('group');

    $clonedGroup = $this->postJson("http://app.atelier.test/api/v1/boq-templates/{$tplId}/clone-group", [
        'request_key' => (string) Str::uuid(),
        'revision' => 2,
        'group' => $groupId,
    ])->assertOk()->json('group');
    expect($clonedGroup)->not->toBe($groupId);

    $this->get('http://app.atelier.test/boq-templates')
        ->assertOk()
        ->assertSee('Rooms / scope')
        ->assertSee('Groups')
        ->assertSee('Master 3BHK Template');

    // 5. Live global search
    $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Searchable Lead Alpha',
        'phone' => '+919876543211',
        'source' => 'manual',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated();

    $this->getJson('http://app.atelier.test/api/v1/search?q=Searchable')
        ->assertOk()
        ->assertJsonPath('groups.0.label', 'Leads')
        ->assertJsonPath('groups.0.items.0.title', 'Searchable Lead Alpha');
});

test('v61 boq item drawer custom units, lead forms bulk directory and quotation version bar work end-to-end', function () {
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);

    $scopeId = $state['scope']['document'];
    $roomId = $state['room']['group'];
    $categoryId = DB::table('boq_categories')
        ->where('tenant_id', $fixture['tenant']->id)
        ->value('public_id');

    // 1. BOQ Builder renders item editor steps + Create custom unit… option
    $this->get("http://app.atelier.test/boqs/{$scopeId}")
        ->assertOk()
        ->assertSee('Select work item & room')
        ->assertSee('Unit rate & client pricing')
        ->assertSee('+ Create custom unit…');

    // 2. Live item-preview + item save with __custom__ unit and billable waste
    $itemPayload = [
        'request_key' => (string) Str::uuid(),
        'revision' => 4,
        'name' => 'Custom Fluted Panel',
        'code' => 'CFP-01',
        'group' => $roomId,
        'room_display' => $roomId,
        'category' => $categoryId,
        'unit' => '__custom__',
        'custom_unit_code' => 'panel',
        'custom_unit_name' => 'Wall panel',
        'custom_unit_type' => 'count',
        'material_rate' => '1000.00',
        'labour_rate' => '500.00',
        'included' => true,
        'measurement' => [
            'method' => 'manual',
            'dimension_unit' => 'ft',
            'rows' => [['Q' => '10']],
            'multiplier' => '1',
            'waste_percent' => '10',
            'billable_waste' => true,
            'markup_percent' => '20',
            'discount_percent' => '0',
            'tax_percent' => '18',
        ],
    ];

    $this->postJson("http://app.atelier.test/boqs/{$scopeId}/item-preview", $itemPayload)
        ->assertOk()
        ->assertJsonPath('unit_snapshot.code', 'panel')
        ->assertJsonPath('consumption_quantity', '11.0000')
        ->assertJsonPath('billable_quantity', '11.0000')
        ->assertJsonPath('unit_selling_rate_minor', 180000);

    $saved = $this->postJson("http://app.atelier.test/boqs/{$scopeId}/item", [
        ...$itemPayload,
        'request_key' => (string) Str::uuid(),
    ])->assertOk()->json();

    expect($saved['revision'])->toBe(6);
    $this->assertDatabaseHas('boq_units', [
        'tenant_id' => $fixture['tenant']->id,
        'code' => 'panel',
        'name' => 'Wall panel',
    ]);

    // 3. Save BOQ version & verify Quotations V61 version selector + preview
    app(TenantContext::class)->set($fixture['tenant']->id);
    $version = app(BoqWorkspace::class)->mutate($fixture['user'], $scopeId, 'snapshot', [
        'revision' => 6,
        'request_key' => (string) Str::uuid(),
        'revision_reason' => 'Revised material specification',
    ]);
    app(TenantContext::class)->clear();

    $quote = $this->postJson('http://app.atelier.test/api/v1/quotations', [
        'request_key' => (string) Str::uuid(),
        'version' => $version['version'],
    ])->assertCreated()->json();

    $this->get('http://app.atelier.test/quotations')
        ->assertOk()
        ->assertSee('Quotations')
        ->assertSee('View / PDF');

    $this->get("http://app.atelier.test/quotations/{$quote['quotation']}")
        ->assertOk()
        ->assertSee('Download PDF')
        ->assertSee('Send via Email')
        ->assertSee('Send on WhatsApp');

    $this->get('http://app.atelier.test/reports/cost-margins')
        ->assertOk()
        ->assertSee($quote['number'])
        ->assertSee('Room-by-room investment')
        ->assertSee('BOQ & quotation margin directory');

    $this->get("http://app.atelier.test/reports/cost-margins?scope={$scopeId}")
        ->assertOk()
        ->assertSee($quote['number']);

    $this->get("http://app.atelier.test/reports/cost-margins?quotation={$quote['quotation']}")
        ->assertOk()
        ->assertSee($quote['number'])
        ->assertSee('Quotation & tax report');

    // 4. Lead Forms directory, drawers & bulk archive/restore
    $formId = $this->postJson('http://app.atelier.test/lead-forms', [
        'kind' => 'lead',
        'title' => 'Wardrobe Design Enquiry',
        'slug' => 'wardrobe',
        'service' => 'Wardrobe',
        'button' => 'Book Free Consultation',
        'theme' => 'orange',
        'revision' => 0,
        'definition' => "City | text | required\nBudget | select | | Under ₹1 lakh, ₹1–3 lakh",
    ])->assertOk()->json('data.id');

    $this->get('http://app.atelier.test/lead-forms')
        ->assertOk()
        ->assertSee('Popup designs')
        ->assertSee('Add New Form')
        ->assertSee('Captured leads')
        ->assertSee('Wardrobe Design Enquiry')
        ->assertSee('Header Popup Code');

    $this->post('http://app.atelier.test/lead-forms/bulk', [
        'kind' => 'lead',
        'action' => 'archive',
        'forms' => [$formId],
    ])->assertRedirect(route('workspace.lead-forms.index', ['kind' => 'lead', 'status' => 'archived']));

    $this->post('http://app.atelier.test/lead-forms/bulk', [
        'kind' => 'lead',
        'action' => 'restore',
        'forms' => [$formId],
    ])->assertRedirect(route('workspace.lead-forms.index', ['kind' => 'lead', 'status' => 'active']));
});

test('drawer fragments escape untrusted input, pending BOQ items calculate in one click, and context bar stays unified', function () {
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);

    // 1. F-04 regression: untrusted <script> in catalogue drawer fragment is HTML-escaped
    $categoryId = DB::table('boq_categories')->where('tenant_id', $fixture['tenant']->id)->value('public_id');
    $unitId = DB::table('boq_units')->where('tenant_id', $fixture['tenant']->id)->value('public_id');
    $xssItem = $this->postJson('http://app.atelier.test/api/v1/catalogue/items', [
        'code' => 'XSS-01',
        'name' => '<script>alert("xss")</script>',
        'specification' => '<img src=x onerror=alert(1)>',
        'category' => $categoryId,
        'unit' => $unitId,
        'material_rate' => '500.00',
        'labour_rate' => '100.00',
    ])->assertCreated()->json('item.public_id');

    $this->get("http://app.atelier.test/catalogue/items/{$xssItem}")
        ->assertOk()
        ->assertDontSee('<script>alert("xss")</script>', false)
        ->assertDontSee('<img src=x onerror=alert(1)>', false)
        ->assertSee('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', false);

    // 2. Uncalculated BOQ line blocks snapshot until calculate-pending calculates all pending items
    $scopeId = $state['scope']['document'];
    $roomId = $state['room']['group'];
    $versionId = DB::table('boq_catalogue_item_versions')->where('tenant_id', $fixture['tenant']->id)->value('public_id');

    $this->postJson("http://app.atelier.test/api/v1/boq-templates/{$scopeId}/line", [
        'request_key' => (string) Str::uuid(),
        'revision' => 4,
        'group' => $roomId,
        'catalogue_version' => $versionId,
        'quantity' => '3',
    ])->assertOk();

    // Unified lead-first context bar + Calculate pending items CTA shown on BOQ Builder
    $this->get("http://app.atelier.test/boqs/{$scopeId}")
        ->assertOk()
        ->assertSee('ACTIVE LEAD')
        ->assertSee('Switch lead &amp; BOQ', false)
        ->assertSee('Calculate 1 pending item');

    // Saving company profile syncs contact_name to logged-in user's header display name
    $this->patch('http://app.atelier.test/profile', [
        'name' => 'Ankit Design Studio',
        'contact_name' => 'Ankit Yadav',
        'city' => 'Allahabad',
    ])->assertRedirect(route('workspace.profile.show'));
    expect($fixture['user']->fresh()->name)->toBe('Ankit Yadav');

    // Unconverted lead hides Client profile & Project & files tabs
    $leadPublicId = $state['lead']->public_id;
    $this->followingRedirects()->get("http://app.atelier.test/leads/{$leadPublicId}")
        ->assertOk()
        ->assertSee('BOQ &amp; quotation', false)
        ->assertDontSee('Client profile')
        ->assertDontSee('Project &amp; files', false);

    $calculated = $this->postJson("http://app.atelier.test/api/v1/boqs/{$scopeId}/calculate-pending", [
        'request_key' => (string) Str::uuid(),
        'revision' => 5,
    ])->assertOk()->assertJsonPath('ready', true)->assertJsonPath('calculated', 1)->json();

    // Now BOQ version save (publish) succeeds
    $this->postJson("http://app.atelier.test/api/v1/boqs/{$scopeId}/snapshot", [
        'request_key' => (string) Str::uuid(),
        'revision' => $calculated['revision'],
        'reason' => 'All pending lines calculated',
    ])->assertOk()->assertJsonStructure(['version', 'revision']);
});

test('v61 call drawer, dialer outcome dispositions, custom questionnaire link and client answers store on lead detail', function () {
    $fixture = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);

    $leadId = $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Kavita Rao',
        'phone' => '+919876543219',
        'source' => 'manual',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    // 1. Leads & Site Visits render Call button wired to log-call-drawer + dialer attribute
    $this->get('http://app.atelier.test/leads')
        ->assertOk()
        ->assertSee('data-dialog-open="log-call-drawer"', false)
        ->assertSee('data-dial-phone="+919876543219"', false);

    // 2. Call drawer partial renders Connected/Not connected chips and 10 preset questions
    $this->get("http://app.atelier.test/leads/{$leadId}/call-drawer?from=leads")
        ->assertOk()
        ->assertSee('High interest questionnaire')
        ->assertSee('Cut the call')
        ->assertSee('Dial now');

    // 3. Submit V61 Interested call with customized questionnaire + follow-up + site visit
    $callPage = $this->followingRedirects()->post("http://app.atelier.test/leads/{$leadId}/call-outcome", [
        'connection' => 'Connected',
        'disposition' => 'Interested',
        'notes' => 'Client wants 3BHK turnkey interiors',
        'request_key' => (string) Str::uuid(),
        'prepare_questionnaire' => '1',
        'custom_form_title' => 'Interior design requirements',
        'definition' => "Project type | select | required | Residential|Commercial\nProject area (sq.ft) | number | required\nCompletion date | date",
        'follow_up_preset' => '2h',
        'schedule_site_visit' => '1',
        'visit_starts_at' => now('Asia/Kolkata')->addDay()->setTime(11, 30)->format('Y-m-d\TH:i'),
        'visit_location' => 'Civil Lines, Allahabad',
        'from_page' => 'detail',
    ]);
    $callPage->assertOk()->assertSee('Client questionnaire link ready');
    preg_match('#http://forms\.atelier\.test/q/[A-Z0-9-]+\#[a-f0-9]{64}#i', $callPage->getContent(), $match);
    $qUrl = $match[0] ?? null;
    expect($qUrl)->toBeString()->toContain('http://forms.atelier.test/q/');

    // 4. Client submits public questionnaire URL with number + date + select fields
    $parts = parse_url($qUrl);
    $shareId = basename($parts['path']);
    $token = $parts['fragment'];

    $this->postJson("http://forms.atelier.test/q/{$shareId}/answers", [
        'token' => $token,
        'answers' => [
            'field_1' => 'Residential',
            'field_2' => '1850',
            'field_3' => '2027-03-15',
        ],
    ], ['Origin' => 'http://forms.atelier.test'])->assertOk()->assertJson(['received' => true]);

    // 5. Client answers appear on Lead details -> Requirements tab
    $this->followingRedirects()->get("http://app.atelier.test/leads/{$leadId}?tab=requirements")
        ->assertOk()
        ->assertSee('Interior design requirements')
        ->assertSee('Residential')
        ->assertSee('1850')
        ->assertSee('2027-03-15');
});
