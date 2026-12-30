<?php

use App\Domain\Boq\BoqCatalogueService;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('D4-E lead-owned BOQ exact totals, charges, move/exclude and immutable snapshot replay', function () {
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/api/v1/boqs/'.$state['scope']['document'];
    $this->getJson($url)->assertOk()->assertJsonPath('boq.totals.grand_total_minor', 159300)->assertJsonPath('boq.groups.0.total_minor', 159300)->assertJsonPath('boq.ready', true)->assertJsonMissingPath('boq.tenant_id');
    $settings = ['request_key' => (string) Str::uuid(), 'revision' => 4, 'budget' => '2000', 'additional_charge' => '10', 'charge_tax_percent' => '18', 'charge_label' => 'Extra finishing'];
    $this->postJson($url.'/settings', $settings)->assertOk()->assertJsonPath('revision', 5);
    $this->getJson($url)->assertOk()->assertJsonPath('boq.totals.grand_total_minor', 160480)->assertJsonPath('boq.totals.charge_tax_minor', 180)->assertJsonPath('boq.totals.budget_remaining_minor', 39520);
    $snapshot = ['request_key' => (string) Str::uuid(), 'revision' => 5, 'reason' => 'Updated finish allowance'];
    $saved = $this->postJson($url.'/snapshot', $snapshot)->assertOk()->json();
    $this->postJson($url.'/snapshot', $snapshot)->assertOk()->assertExactJson($saved);
    $this->postJson($url.'/snapshot', ['request_key' => (string) Str::uuid(), 'revision' => 5])->assertOk()->assertJsonPath('version', $saved['version']);
    $this->postJson($url.'/settings', $settings + ['total_minor' => 1])->assertUnprocessable();
    $this->postJson($url.'/settings', array_replace($settings, ['budget' => '100']))->assertConflict();
    $builder = str_replace('/api/v1', '', $url);
    $this->post('http://app.atelier.test/boq-templates/'.$state['scope']['document'].'/group?builder=1', [
        'name' => 'Bedroom', 'type' => 'room', 'request_key' => (string) Str::uuid(), 'revision' => 5,
    ])->assertRedirect('http://app.atelier.test/boqs/'.DB::table('boq_templates')->where('public_id', $state['scope']['document'])->value('url_reference'));
    $group = DB::table('boq_template_groups')->where('tenant_id', $fixture['tenant']->id)->where('name', 'Bedroom')->value('public_id');
    $this->postJson($url.'/line', ['request_key' => (string) Str::uuid(), 'revision' => 6, 'line' => $state['line']['line'], 'group' => $group, 'included' => false])->assertOk();
    $this->getJson($url)->assertOk()->assertJsonPath('boq.totals.grand_total_minor', 1180)->assertJsonPath('boq.lines.0.included', false)->assertJsonPath('boq.ready', false);
    $this->postJson($url.'/snapshot', ['request_key' => (string) Str::uuid(), 'revision' => 7])->assertConflict();
    $version = DB::table('boq_workspace_versions')->where('public_id', $saved['version'])->firstOrFail();
    expect(json_decode($version->snapshot, true)['totals']['grand_total_minor'])->toBe(160480);
    $this->get(str_replace('/api/v1', '', $url))->assertOk()->assertSee('Excluded')->assertSee('Living room')->assertSee('Bedroom');
    $this->get('http://app.atelier.test/ui/boq')->assertRedirect($builder);
    $this->get($builder.'?room='.$state['room']['group'])->assertOk()->assertSee('0 lines shown');
    $this->get($builder.'?version='.$saved['version'])->assertOk()->assertSee('Updated finish allowance')->assertSee('1,604.80');
    $export = $this->get(str_replace('/api/v1', '', $url).'/export')->assertOk()->streamedContent();
    expect($export)->toContain('Text: =HYPERLINK')->toContain('Grand total (INR)');
    DB::table('boq_workspace_versions')->where('id', $version->id)->update(['snapshot_hash' => str_repeat('0', 64)]);
    $this->get($builder.'?version='.$saved['version'])->assertConflict();
});

test('the BOQ drawer saves custom items and advanced takeoff atomically and retains quotation history', function () {
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $tenant = $fixture['tenant']->id;
    $scope = $state['scope']['document'];
    $url = 'http://app.atelier.test/boqs/'.$scope;
    $api = 'http://app.atelier.test/api/v1/boqs/'.$scope;
    $payload = [
        'request_key' => (string) Str::uuid(), 'revision' => 4, 'group' => $state['room']['group'],
        'included' => '1', 'name' => 'Custom window lining', 'code' => 'LINING-01', 'brand' => 'Demo Finish',
        'specification' => 'Solid finish', 'execution_notes' => 'Fit after plaster',
        'category' => DB::table('boq_categories')->where('tenant_id', $tenant)->value('public_id'),
        'unit' => DB::table('boq_units')->where('tenant_id', $tenant)->value('public_id'),
        'material_rate' => '50.00', 'labour_rate' => '20.00',
        'measurement' => [
            'method' => 'length', 'dimension_unit' => 'ft', 'rows' => [['L' => '3', 'W' => '2', 'N' => '2']],
            'multiplier' => '1', 'waste_percent' => '0', 'billable_waste' => '0',
            'markup_percent' => '10', 'discount_percent' => '0', 'tax_percent' => '0',
        ],
    ];
    $this->postJson($url.'/item', $payload)->assertUnprocessable();
    $this->assertDatabaseMissing('boq_catalogue_items', ['tenant_id' => $tenant, 'code' => 'LINING-01']);
    $this->getJson($api)->assertOk()->assertJsonPath('boq.revision', 4)->assertJsonCount(1, 'boq.lines');

    $payload['measurement']['method'] = 'area_lw';
    $this->postJson($url.'/item-preview', $payload)->assertOk()->assertJsonPath('measured_quantity', '12.0000')->assertJsonPath('total_minor', 92400);
    $this->assertDatabaseMissing('boq_catalogue_items', ['tenant_id' => $tenant, 'code' => 'LINING-01']);
    $saved = $this->postJson($url.'/item', $payload)->assertOk()->assertJsonPath('revision', 6)
        ->assertJsonPath('result.measured_quantity', '12.0000')->assertJsonPath('result.total_minor', 92400)->json();
    $this->postJson($url.'/item', $payload)->assertOk()->assertExactJson($saved);
    $this->get($url.'?edit_item='.$saved['line'])->assertOk()->assertSee('Edit BOQ item')->assertSee('Demo Finish')->assertSee('Fit after plaster');
    $this->postJson($url.'/price-line', ['line' => $saved['line'], 'revision' => 6, 'request_key' => (string) Str::uuid(), 'quantity' => '5'])
        ->assertUnprocessable()->assertJsonValidationErrors('quantity');

    app(TenantContext::class)->set($tenant);
    $catalogue = app(BoqCatalogueService::class);
    $trade = $catalogue->createCategory(['name' => 'Window finishes']);
    $unit = $catalogue->createUnit(['code' => 'sqm', 'name' => 'Square metres', 'measurement_type' => 'area']);
    app(TenantContext::class)->clear();
    $edit = array_replace($payload, ['line' => $saved['line'], 'revision' => 6, 'material_rate' => '60.00', 'request_key' => (string) Str::uuid(),
        'category' => $trade->public_id, 'unit' => $unit->public_id, 'room_display' => $state['room']['group']]);
    $edit['measurement']['dimension_unit'] = 'm';
    $this->postJson($url.'/item', array_replace($edit, ['room_display' => (string) Str::ulid()]))
        ->assertUnprocessable()->assertJsonValidationErrors('group');
    $this->postJson($url.'/item-preview', $edit)->assertOk()->assertJsonPath('unit_snapshot.code', 'sqm')
        ->assertJsonPath('consumption_quantity', '12.0000')->assertJsonPath('billable_quantity', '12.0000')
        ->assertJsonPath('unit_selling_rate_minor', 8800);
    $this->postJson($url.'/item', $edit)->assertOk()->assertJsonPath('revision', 7)->assertJsonPath('result.unit_snapshot.code', 'sqm')
        ->assertJsonPath('result.total_minor', 105600);
    $this->get($url.'?edit_item='.$saved['line'])->assertOk()->assertSee('Window finishes')->assertSee('Square metres (sqm)');
    $this->assertDatabaseHas('boq_catalogue_item_versions', ['tenant_id' => $tenant, 'material_rate_minor' => 5000]);
    $this->getJson($api)->assertOk()->assertJsonPath('boq.lines.1.name', 'Custom window lining');
    $prepare = ['revision' => 7, 'request_key' => (string) Str::uuid()];
    $quote = $this->postJson($url.'/prepare-quotation', $prepare)->assertOk()->json();
    $this->postJson($url.'/prepare-quotation', $prepare)->assertOk()->assertExactJson($quote);
    $this->get('http://app.atelier.test/quotations/'.$quote['quotation'])->assertOk()->assertSee('Custom window lining');
    $this->postJson($url.'/remove-item', ['line' => $saved['line'], 'revision' => 7, 'request_key' => (string) Str::uuid()])
        ->assertOk()->assertJsonPath('revision', 8);
    $this->getJson($api)->assertOk()->assertJsonCount(1, 'boq.lines');
    $this->get($url.'?version='.$quote['version'])->assertOk()->assertSee('Custom window lining');
    $line = DB::table('boq_template_lines')->where('public_id', $saved['line'])->firstOrFail();
    expect($line->archived_at)->not->toBeNull();
    $calculations = DB::table('boq_line_calculations')->where('line_id', $line->id)->orderBy('version')->pluck('result');
    expect($calculations)->toHaveCount(2);
    expect(json_decode($calculations->first(), true, flags: JSON_THROW_ON_ERROR)['unit_snapshot']['code'])->toBe('sqft');
});

test('BOQ item saves return a directly usable panel and keep the group for the next item', function () {
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $scope = $state['scope']['document'];
    $group = $state['room']['group'];
    $url = 'http://app.atelier.test/boqs/'.$scope;
    $payload = [
        'request_key' => (string) Str::uuid(), 'revision' => 4, 'group' => $group, 'room_display' => $group,
        'included' => '1', 'name' => 'Rapid-entry fixture', 'code' => 'RAPID-01',
        'category' => DB::table('boq_categories')->where('tenant_id', $fixture['tenant']->id)->value('public_id'),
        'unit' => DB::table('boq_units')->where('tenant_id', $fixture['tenant']->id)->value('public_id'),
        'material_rate' => '15.00', 'labour_rate' => '5.00',
        'measurement' => ['method' => 'manual', 'dimension_unit' => 'ft', 'rows' => [['Q' => '2', 'N' => '1']],
            'multiplier' => '1', 'waste_percent' => '0', 'billable_waste' => '0',
            'markup_percent' => '0', 'discount_percent' => '0', 'tax_percent' => '0'],
        'add_another' => '1', 'boq_editor' => '1',
    ];
    $fragment = ['X-Panel-Fragment' => '1', 'Accept' => 'text/html'];

    $response = $this->post($url.'/item', $payload, $fragment)->assertOk()
        ->assertSee('data-v28-view="boq-builder"', false)->assertSee('data-initial-dialog', false)
        ->assertSee('Save &amp; add another', false)->assertSee('Rapid-entry fixture');
    $destination = $response->headers->get('X-Panel-Location');
    expect($destination)->toStartWith('/boqs/')->toEndWith('?add_item_group='.$group);
    $this->post($url.'/item', $payload, $fragment)->assertOk()->assertHeader('X-Panel-Location', $destination);
    $stored = $this->getJson('http://app.atelier.test/api/v1/boqs/'.$scope)->assertJsonCount(2, 'boq.lines')
        ->assertJsonPath('boq.lines.1.result.total_minor', 4000)->json('boq');
    $this->post($url.'/item', array_replace($payload, [
        'request_key' => (string) Str::uuid(), 'revision' => $stored['revision'], 'name' => '',
    ]), $fragment)->assertRedirect($url);
    $this->getJson('http://app.atelier.test/api/v1/boqs/'.$scope)->assertJsonPath('boq.revision', $stored['revision']);
});

test('D4-E no foreign scopes or nested IDs, viewer writes, invalid money or missing calculations', function () {
    $a = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($a);
    $b = $this->entitlementFixture();
    $foreign = BoqWorkspaceFixture::make($b);
    $this->withCredentials();
    $this->signIntoPanel($a['user']);
    $url = 'http://app.atelier.test/api/v1/boqs/'.$state['scope']['document'];
    $this->postJson($url.'/line', ['request_key' => (string) Str::uuid(), 'revision' => 4, 'line' => $state['line']['line'], 'group' => $foreign['room']['group'], 'included' => true])->assertNotFound();
    $this->postJson($url.'/settings', ['request_key' => (string) Str::uuid(), 'revision' => 4, 'budget' => '-1', 'additional_charge' => '0', 'charge_tax_percent' => '0', 'charge_label' => 'Extra'])->assertUnprocessable();
    $this->postJson($url.'/snapshot', ['request_key' => (string) Str::uuid(), 'revision' => 3])->assertConflict();
    $this->signIntoPanel($b['user']);
    $this->getJson($url)->assertNotFound();
    $this->get(str_replace('/api/v1', '', $url).'/export')->assertNotFound();
    DB::table('memberships')->where('tenant_id', $a['tenant']->id)->update(['role' => 'viewer']);
    $this->signIntoPanel($a['user']);
    $this->getJson($url)->assertOk();
    $this->postJson($url.'/snapshot', ['request_key' => (string) Str::uuid(), 'revision' => 4])->assertForbidden();
});

test('D4-E creates a draft directly from a lead without client conversion', function () {
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    // One lead has one working BOQ: a second BOQ on the same lead is refused.
    $this->postJson('http://app.atelier.test/leads/'.$state['lead']->public_id.'/boq', ['request_key' => (string) Str::uuid(), 'name' => 'Second lead estimate'])
        ->assertConflict();
    expect(DB::table('boq_templates')->where('lead_id', $state['lead']->id)->where('kind', 'scope')->count())->toBe(1);

    app(TenantContext::class)->set($fixture['tenant']->id);
    $lead = app(LeadDirectory::class)->record(['name' => 'Fresh enquiry', 'source' => 'manual', 'phone' => '+910000000077'], 'manual:'.Str::uuid(), $fixture['user']->id);
    BoqWorkspaceFixture::boqOn($lead->public_id);
    $this->resumeWorkspaceRequests();
    $data = ['request_key' => (string) Str::uuid(), 'name' => 'First lead estimate'];
    $url = 'http://app.atelier.test/leads/'.$lead->public_id.'/boq';
    $created = $this->postJson($url, $data)->assertCreated()->json('document');
    $this->postJson($url, $data)->assertCreated()->assertJsonPath('document', $created);
    $this->get('http://app.atelier.test/boqs/'.$created)->assertOk();
    $this->assertDatabaseHas('boq_templates', ['public_id' => $created, 'lead_id' => $lead->id, 'kind' => 'scope']);
});

test('D4-E fifty calculated lines keep constant bounded query count and exact totals', function () {
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/api/v1/boqs/'.$state['scope']['document'];
    $counts = [];
    try {
        foreach ([1, 50] as $size) {
            if ($size === 50) {
                $line = (array) DB::table('boq_template_lines')->where('public_id', $state['line']['line'])->firstOrFail();
                $calculation = (array) DB::table('boq_line_calculations')->where('id', $line['current_calculation_id'])->firstOrFail();
                unset($line['id'], $line['short_id'], $calculation['id']);
                for ($index = 1; $index < 50; $index++) {
                    $lineId = DB::table('boq_template_lines')->insertGetId(array_replace($line, ['public_id' => (string) Str::ulid(), 'current_calculation_id' => null, 'position' => $index]));
                    $id = DB::table('boq_line_calculations')->insertGetId(array_replace($calculation, ['public_id' => (string) Str::ulid(), 'line_id' => $lineId, 'request_hash' => hash('sha256', 'workspace-list-'.$index)]));
                    DB::table('boq_template_lines')->where('id', $lineId)->update(['current_calculation_id' => $id]);
                }
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson($url)->assertOk()->assertJsonCount($size, 'boq.lines')->assertJsonPath('boq.totals.grand_total_minor', $size === 1 ? 159300 : 7965000);
            $counts[] = count(array_filter(DB::getQueryLog(), fn ($query) => str_starts_with($query['query'], 'select') && str_contains($query['query'], 'boq_')));
            DB::disableQueryLog();
        }
        expect($counts)->toBe([4, 4]);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});

test('inline BOQ pricing saves server totals and preserves takeoff defaults and catalogue rates', function () {
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $scope = $state['scope']['document'];
    $url = 'http://app.atelier.test/boqs/'.$scope;
    $line = $state['line']['line'];
    $tenant = $fixture['tenant']->id;
    $category = DB::table('boq_categories')->where('tenant_id', $tenant)->value('id');
    $subcategory = DB::table('boq_subcategories')->insertGetId([
        'public_id' => (string) Str::ulid(), 'tenant_id' => $tenant, 'category_id' => $category, 'name' => 'Wall Panels',
    ]);
    DB::table('boq_catalogue_items')->where('tenant_id', $tenant)->update(['subcategory_id' => $subcategory]);
    $payload = [
        'line' => $line, 'revision' => 4, 'request_key' => (string) Str::uuid(), 'quantity' => '20',
        'material_rate' => '120.00', 'labour_rate' => '30.00', 'markup_percent' => '20',
    ];

    $this->get($url)->assertOk()->assertSee('Qty for =HYPERLINK')->assertSee('data-boq-price-field="material_rate"', false)
        ->assertSee('boq-work-row')->assertSee('Interior work')->assertSee('boq-subgroup-row')->assertSee('Wall Panels');
    $saved = $this->postJson($url.'/price-line', $payload)->assertOk()
        ->assertJsonPath('revision', 5)->assertJsonPath('result.measured_quantity', '20.0000')
        ->assertJsonPath('result.total_minor', 382320)->assertJsonPath('totals.grand_total_minor', 382320)
        ->assertJsonPath('result.waste_percent', '10')->json();
    $this->postJson($url.'/price-line', $payload)->assertOk()->assertExactJson($saved);
    $this->postJson($url.'/price-line', array_replace($payload, ['material_rate' => '99']))->assertConflict();
    $this->assertDatabaseHas('boq_catalogue_item_versions', ['tenant_id' => $fixture['tenant']->id, 'material_rate_minor' => 10000]);
    $this->get($url)->assertOk()->assertSee('data-boq-money="360000"', false)->assertSee('3,823.20');
});

test('BOQ quote validity is shown in the project overview and retained in the immutable quote', function () {
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $host = 'http://app.atelier.test';
    $url = $host.'/boqs/'.$state['scope']['document'];
    $settings = [
        'revision' => 4, 'request_key' => (string) Str::uuid(), 'budget' => '1050000',
        'additional_charge' => '0', 'charge_tax_percent' => '0', 'charge_label' => 'Additional work',
        'quote_valid_until' => '2099-11-15',
    ];
    $this->postJson($url.'/settings', $settings)->assertOk()->assertJsonPath('revision', 5);
    $this->get($url)->assertOk()->assertSee('ACTIVE LEAD')->assertSee('Quote validity')->assertSee('15 Nov 2099')
        ->assertSee('10,50,000.00')->assertSee('Convert to Quotation V1');
    $quote = $this->postJson($url.'/prepare-quotation', ['revision' => 5, 'request_key' => (string) Str::uuid()])
        ->assertOk()->json('quotation');
    $this->get($host.'/quotations/'.$quote)->assertOk()->assertSee('Valid until 15 Nov 2099');
    $this->postJson($url.'/settings', array_replace($settings, [
        'revision' => 5, 'request_key' => (string) Str::uuid(), 'quote_valid_until' => null,
    ]))->assertOk();
    $this->getJson($host.'/api/v1/quotations/'.$quote)->assertOk()
        ->assertJsonPath('quotation.snapshot.quote_valid_until', '2099-11-15');
});

test('the rate catalogue adds a pinned item to the chosen BOQ room', function () {
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $host = 'http://app.atelier.test';
    $scope = $state['scope']['document'];
    $room = $state['room']['group'];
    $version = DB::table('boq_catalogue_item_versions')->where('tenant_id', $fixture['tenant']->id)->value('public_id');
    $catalogue = $host.'/catalogue?scope='.$scope.'&room='.$room;
    $this->get($catalogue)->assertOk()->assertSee('Choose room')->assertSee('Living room');
    $this->post($host.'/boq-templates/'.$scope.'/line?catalogue=1', [
        'group' => $room, 'catalogue_version' => $version, 'quantity' => '1', 'revision' => 4, 'request_key' => (string) Str::uuid(),
    ])->assertRedirect($catalogue);
    $this->getJson($host.'/api/v1/boqs/'.$scope)->assertOk()->assertJsonCount(2, 'boq.lines')
        ->assertJsonPath('boq.lines.1.group', $room)->assertJsonPath('boq.lines.1.rate_version', $version);

    $currentRevision = (int) DB::table('boq_templates')->where('public_id', $scope)->value('revision');
    $this->get($host.'/boqs/'.$scope)->assertOk()->assertSeeText('Rooms with calculation history or quotations cannot be deleted.');
    $this->postJson($host.'/boq-templates/'.$scope.'/remove-group?builder=1', [
        'group' => $room,
        'force' => '1',
        'revision' => $currentRevision,
        'request_key' => (string) Str::uuid(),
    ])->assertConflict();
    expect(DB::table('boq_template_groups')->where('public_id', $room)->exists())->toBeTrue();
});

test('BOQ payment installments repeater, studio terms, and WebP line reference image carry into immutable quotation snapshots', function () {
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $host = 'http://app.atelier.test';
    $scope = $state['scope']['document'];
    $url = $host.'/boqs/'.$scope;
    $api = $host.'/api/v1/boqs/'.$scope;

    // 1. Installments not summing to 100% fail validation
    $baseSettings = [
        'request_key' => (string) Str::uuid(),
        'revision' => 4,
        'budget' => '2500.00',
        'additional_charge' => '0.00',
        'charge_tax_percent' => '18',
        'charge_label' => 'Design fee',
        'payment_schedule_present' => '1',
    ];
    $this->postJson($api.'/settings', $baseSettings + [
        'installments' => [
            ['label' => 'Booking Advance', 'percent' => '10'],
            ['label' => 'Material Dispatch', 'percent' => '45'],
        ],
    ])->assertUnprocessable()->assertJsonValidationErrors('installments');

    // 2. Valid 4-stage installments (10 / 45 / 35 / 10 = 100%) + custom terms save cleanly
    $this->postJson($api.'/settings', array_replace($baseSettings, ['request_key' => (string) Str::uuid()]) + [
        'installments' => [
            ['label' => 'Booking Advance', 'percent' => '10'],
            ['label' => 'Material Dispatch', 'percent' => '45'],
            ['label' => 'On-Site Installation', 'percent' => '35'],
            ['label' => 'Final Handover', 'percent' => '10'],
        ],
        'terms_conditions' => "Production begins after 3D approval.\nHardware carries manufacturer warranty.",
    ])->assertOk()->assertJsonPath('revision', 5);

    // 3. Upload a PNG reference image on a BOQ item -> auto-converted to compact WebP data URI
    $png = UploadedFile::fake()->image('walnut-laminate.png', 420, 320);
    $tenant = $fixture['tenant']->id;
    $itemRes = $this->post($url.'/item', [
        'request_key' => (string) Str::uuid(),
        'revision' => 5,
        'group' => $state['room']['group'],
        'room_display' => $state['room']['group'],
        'included' => '1',
        'name' => 'Walnut Fluted Media Panel',
        'code' => 'PNL-777',
        'specification' => '18mm ply with charcoal walnut louvers',
        'category' => DB::table('boq_categories')->where('tenant_id', $tenant)->value('public_id'),
        'unit' => DB::table('boq_units')->where('tenant_id', $tenant)->value('public_id'),
        'material_rate' => '650.00',
        'labour_rate' => '150.00',
        'reference_image' => $png,
        'measurement' => [
            'method' => 'manual',
            'dimension_unit' => 'ft',
            'rows' => [['Q' => '10', 'N' => '1']],
            'multiplier' => '1',
            'waste_percent' => '0',
            'billable_waste' => '0',
            'markup_percent' => '0',
            'discount_percent' => '0',
            'tax_percent' => '18',
        ],
    ]);
    $itemRes->assertRedirect();

    $currentRev = (int) DB::table('boq_templates')->where('public_id', $scope)->value('revision');
    $boqJson = $this->getJson($api)->assertOk()->json('boq');
    $grandTotal = (int) $boqJson['totals']['grand_total_minor'];
    $scheduleSum = array_sum(array_column($boqJson['payment_schedule'], 'amount_minor'));
    expect($boqJson['payment_schedule'])->toHaveCount(4)
        ->and($scheduleSum)->toBe($grandTotal)
        ->and($boqJson['lines'][1]['image'] ?? '')->toStartWith('data:image/webp;base64,');

    // 4. Prepare Quotation V1 and verify saved BOQ version hash + Quotation A4 rendering
    $prepared = $this->postJson($api.'/prepare-quotation', [
        'revision' => $currentRev,
        'request_key' => (string) Str::uuid(),
    ])->assertOk()->json();

    // Verify saved BOQ version hash passes after MySQL JSON normalization
    $this->get($url.'?version='.$prepared['version'])->assertOk();

    // Verify Quotation preview renders milestones, custom terms, and moodboard WebP thumbnail
    $this->get($host.'/quotations/'.$prepared['quotation'])
        ->assertOk()
        ->assertSee('Payment schedule &amp; milestones', false)
        ->assertSee('Booking Advance')
        ->assertSee('Material Dispatch')
        ->assertSee('Production begins after 3D approval.')
        ->assertSee('qa4-line-thumb', false)
        ->assertSee('data:image/webp;base64,', false);
});
