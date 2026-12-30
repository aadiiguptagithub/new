<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\SiteVisitMeasurements;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('site visit measurement formulas calculate accurately across imperial and metric units', function () {
    expect(SiteVisitMeasurements::calculate('area_lw', 'ft', 14, 12, 0, 0, 1))
        ->toBe(['value' => 168.0, 'unit' => 'sq.ft']);

    expect(SiteVisitMeasurements::calculate('area_lh', 'in', 72, 0, 84, 0, 1))
        ->toBe(['value' => 42.0, 'unit' => 'sq.ft']);

    expect(SiteVisitMeasurements::calculate('wall_net', 'ft', 12, 0, 10, 20, 1))
        ->toBe(['value' => 100.0, 'unit' => 'sq.ft']);

    expect(SiteVisitMeasurements::calculate('four_walls', 'ft', 14, 12, 10, 35, 1))
        ->toBe(['value' => 485.0, 'unit' => 'sq.ft']);

    expect(SiteVisitMeasurements::calculate('running_length', 'ft', 10.5, 0, 0, 0, 2))
        ->toBe(['value' => 21.0, 'unit' => 'rft']);

    expect(SiteVisitMeasurements::calculate('perimeter', 'm', 4, 3, 0, 0, 1))
        ->toBe(['value' => 14.0, 'unit' => 'rm']);

    expect(SiteVisitMeasurements::calculate('volume', 'cm', 100, 50, 200, 0, 1))
        ->toBe(['value' => 1.0, 'unit' => 'cu.m']);

    expect(SiteVisitMeasurements::calculate('count', 'ft', 0, 0, 0, 0, 8))
        ->toBe(['value' => 8.0, 'unit' => 'nos']);
});

test('site visitor can add repeater measurements with photos, view timestamps in modal & full view, and delete entries', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $tenant = (int) $fixture['tenant']->id;
    $ownerUser = $fixture['user'];
    DB::table('plan_versions')
        ->where('id', $fixture['plan']->latest_version_id)
        ->update([QuotaResource::Storage->limitColumn() => 50 * 1024 * 1024]);

    $makeMember = function (string $role, string $name) use ($tenant): array {
        $user = User::factory()->create(['name' => $name, 'password' => 'acceptance-test-passphrase']);
        $publicId = (string) Str::ulid();
        $id = DB::table('memberships')->insertGetId([
            'public_id' => $publicId,
            'tenant_id' => $tenant,
            'user_id' => $user->id,
            'role' => $role,
            'status' => 'active',
        ]);

        return ['user' => $user, 'id' => $id, 'public_id' => $publicId];
    };

    $sales = $makeMember('sales', 'Sales Rep');
    $visitor = $makeMember('site_visitor', 'Field Visitor');

    app(TenantContext::class)->set($tenant);
    $lead = app(LeadDirectory::class)->record([
        'name' => 'Measurement Test Client',
        'phone' => '+919876543211',
        'source' => 'manual',
    ], (string) Str::uuid(), $ownerUser->id);

    $taskPublicId = (string) Str::ulid();
    $taskId = DB::table('lead_tasks')->insertGetId([
        'public_id' => $taskPublicId,
        'tenant_id' => $tenant,
        'lead_id' => $lead->id,
        'kind' => 'site_visit',
        'task_type' => 'site_visit',
        'title' => 'Living Room Survey',
        'location' => 'Flat 4B, Civil Lines',
        'starts_at' => now('UTC')->addHour(),
        'assignee_id' => $visitor['id'],
        'state' => 'open',
        'request_key' => (string) Str::uuid(),
        'request_fingerprint' => hash('sha256', (string) Str::uuid()),
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);

    $base = 'http://app.atelier.test';
    $storeUrl = $base.'/site-visits/'.$lead->public_id.'/'.$taskPublicId.'/measurements';
    $showUrl = $base.'/site-visits/'.$lead->public_id.'/'.$taskPublicId;

    // Sales rep cannot post measurements
    $this->signIntoPanel($sales['user']);
    $this->postJson($storeUrl, [
        'room_title' => 'Living Room',
        'request_key' => (string) Str::uuid(),
        'items' => [
            ['label' => 'Floor', 'formula' => 'area_lw', 'unit' => 'ft', 'length' => 12, 'width' => 10, 'qty' => 1],
        ],
    ])->assertForbidden();

    // Assigned site visitor saves multi-row repeater measurements + photo
    $this->signIntoPanel($visitor['user']);
    $reqKey = (string) Str::uuid();
    $photo = UploadedFile::fake()->image('living-wall.jpg', 640, 480);

    $res = $this->post($storeUrl, [
        'room_title' => 'Living Room',
        'request_key' => $reqKey,
        'items' => [
            [
                'label' => 'False Ceiling Area',
                'formula' => 'area_lw',
                'unit' => 'ft',
                'length' => 14,
                'width' => 12,
                'qty' => 1,
                'notes' => 'Cove lighting on all 4 sides',
            ],
            [
                'label' => '4 Walls Paint Net',
                'formula' => 'four_walls',
                'unit' => 'ft',
                'length' => 14,
                'width' => 12,
                'height' => 10,
                'deduction' => 35,
            ],
            [
                'label' => 'Spot Light Points',
                'formula' => 'count',
                'unit' => 'ft',
                'qty' => 10,
            ],
        ],
        'item_photos' => [
            0 => $photo,
        ],
    ]);

    $res->assertRedirect($showUrl.'?section=measurements');

    // Duplicate request_key is idempotent
    $this->postJson($storeUrl, [
        'room_title' => 'Living Room',
        'request_key' => $reqKey,
        'items' => [
            ['label' => 'False Ceiling Area', 'formula' => 'area_lw', 'unit' => 'ft', 'length' => 14, 'width' => 12, 'qty' => 1],
        ],
    ])->assertOk();

    $report = json_decode((string) DB::table('lead_tasks')->where('id', $taskId)->value('visit_report'), true);
    $entries = $report['visit_measurements'] ?? [];
    expect($entries)->toHaveCount(1)
        ->and($entries[0]['room_title'])->toBe('Living Room')
        ->and($entries[0]['author_name'])->toBe('Field Visitor')
        ->and($entries[0]['recorded_at'])->not->toBeEmpty()
        ->and($entries[0]['items'])->toHaveCount(3)
        ->and((float) $entries[0]['items'][0]['result'])->toBe(168.0)
        ->and($entries[0]['items'][0]['result_unit'])->toBe('sq.ft')
        ->and($entries[0]['items'][0]['photo'])->not->toBeNull()
        ->and((float) $entries[0]['items'][1]['result'])->toBe(485.0)
        ->and((float) $entries[0]['items'][2]['result'])->toBe(10.0)
        ->and($entries[0]['items'][2]['result_unit'])->toBe('nos');

    // Verify photo was saved in the Measurements folder
    $measFolderId = DB::table('visit_folders')
        ->where('tenant_id', $tenant)
        ->where('task_id', $taskId)
        ->where('name', 'Measurements')
        ->value('id');
    expect($measFolderId)->not->toBeNull();

    $attachment = DB::table('lead_task_attachments')
        ->where('tenant_id', $tenant)
        ->where('public_id', $entries[0]['items'][0]['photo']['public_id'])
        ->first();
    expect($attachment)->not->toBeNull()
        ->and((int) $attachment->folder_id)->toBe((int) $measFolderId);

    // Renders cleanly in modal AND full view with Measurements tab active
    $this->get($showUrl.'?modal=1&section=measurements')
        ->assertOk()
        ->assertSee('Measurements')
        ->assertSee('Living Room')
        ->assertSee('False Ceiling Area')
        ->assertSee('168.00')
        ->assertSee('485.00')
        ->assertSee('10.00')
        ->assertSee('IST');

    $this->get($showUrl.'?section=measurements')
        ->assertOk()
        ->assertSee('Living Room')
        ->assertSee('False Ceiling Area')
        ->assertSee('485.00');

    // Delete measurement entry
    $entryId = $entries[0]['id'];
    $this->deleteJson($storeUrl.'/'.$entryId)->assertOk()->assertJson(['deleted' => true]);

    $afterDelete = json_decode((string) DB::table('lead_tasks')->where('id', $taskId)->value('visit_report'), true);
    expect($afterDelete['visit_measurements'] ?? [])->toHaveCount(0);

    // Submitted visits are read-only (422)
    DB::table('lead_tasks')->where('id', $taskId)->update(['visit_submitted_at' => now('UTC')]);
    $this->postJson($storeUrl, [
        'room_title' => 'Kitchen',
        'request_key' => (string) Str::uuid(),
        'items' => [
            ['label' => 'Countertop', 'formula' => 'running_length', 'unit' => 'ft', 'length' => 12, 'qty' => 1],
        ],
    ])->assertStatus(422);
});

test('assigning from modal or detail page stays in place and modal workflow steps never jump to detail page', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $tenant = (int) $fixture['tenant']->id;
    $ownerUser = $fixture['user'];
    DB::table('plan_versions')
        ->where('id', $fixture['plan']->latest_version_id)
        ->update([QuotaResource::Storage->limitColumn() => 50 * 1024 * 1024]);

    $makeMember = function (string $role, string $name) use ($tenant): array {
        $user = User::factory()->create(['name' => $name, 'password' => 'acceptance-test-passphrase']);
        $publicId = (string) Str::ulid();
        $id = DB::table('memberships')->insertGetId([
            'public_id' => $publicId,
            'tenant_id' => $tenant,
            'user_id' => $user->id,
            'role' => $role,
            'status' => 'active',
        ]);

        return ['user' => $user, 'id' => $id, 'public_id' => $publicId];
    };

    $visitLead = $makeMember('site_visitor_lead', 'Visit Team Lead');
    $visitor = $makeMember('site_visitor', 'Field Visitor One');
    $visitorTwo = $makeMember('site_visitor', 'Field Visitor Two');

    app(TenantContext::class)->set($tenant);
    $lead = app(LeadDirectory::class)->record([
        'name' => 'Modal Workflow Client',
        'phone' => '+919876543299',
        'source' => 'manual',
    ], (string) Str::uuid(), $ownerUser->id);

    $taskPublicId = (string) Str::ulid();
    $taskId = DB::table('lead_tasks')->insertGetId([
        'public_id' => $taskPublicId,
        'tenant_id' => $tenant,
        'lead_id' => $lead->id,
        'kind' => 'site_visit',
        'task_type' => 'site_visit',
        'title' => 'Kitchen Survey',
        'location' => 'Flat 9A, Civil Lines',
        'starts_at' => now('UTC')->addHours(2),
        'assignee_id' => null,
        'state' => 'open',
        'reschedule_count' => 0,
        'request_key' => (string) Str::uuid(),
        'request_fingerprint' => hash('sha256', (string) Str::uuid()),
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);

    $base = 'http://app.atelier.test';
    $leadRef = $lead->url_reference ?? $lead->public_id;
    $updateUrl = $base.'/site-visits/'.$lead->public_id.'/'.$taskPublicId;
    $workflowUrl = $base.'/site-visits/'.$lead->public_id.'/'.$taskPublicId.'/workflow';

    // 1. Site Visitor Lead quick-assigns from MODAL -> redirects back with modal=1, reschedule_count stays 0
    $this->signIntoPanel($visitLead['user']);
    $this->withHeaders(['X-Visit-Modal' => '1'])
        ->patch($updateUrl, [
            'quick_assign' => '1',
            'assignee' => $visitor['public_id'],
            'return_to' => 'visit',
            'modal' => '1',
        ])
        ->assertRedirect($base.'/site-visits/'.$leadRef.'/'.$taskPublicId.'?modal=1');

    $afterAssign = DB::table('lead_tasks')->where('id', $taskId)->first();
    expect((int) $afterAssign->assignee_id)->toBe($visitor['id'])
        ->and((int) $afterAssign->reschedule_count)->toBe(0);

    // 2. Quick-reassign from DETAIL PAGE -> stays on detail page (no modal=1, not /site-visits)
    $this->flushHeaders();
    $this->patch($updateUrl, [
        'quick_assign' => '1',
        'assignee' => $visitorTwo['public_id'],
        'return_to' => 'visit',
    ])->assertRedirect($base.'/site-visits/'.$leadRef.'/'.$taskPublicId);

    expect((int) DB::table('lead_tasks')->where('id', $taskId)->value('assignee_id'))->toBe($visitorTwo['id']);

    // 3. Assigned Site Visitor executes Confirm -> Start -> Reach -> Submit from MODAL: all keep modal=1
    $this->signIntoPanel($visitorTwo['user']);
    $modalHeaders = ['X-Visit-Modal' => '1'];

    $this->withHeaders($modalHeaders)->post($workflowUrl.'/confirm', [
        'confirm_status' => 'confirmed',
        'confirm_method' => 'call',
        'confirm_reason' => 'Client confirmed visit',
        'modal' => '1',
    ])->assertRedirect($base.'/site-visits/'.$lead->public_id.'/'.$taskPublicId.'?section=report&modal=1');

    $this->withHeaders($modalHeaders)->post($workflowUrl.'/start', [
        'gps_lat' => '25.448472',
        'gps_lng' => '81.760779',
        'gps_accuracy' => '25',
        'modal' => '1',
    ])->assertRedirect($base.'/site-visits/'.$lead->public_id.'/'.$taskPublicId.'?section=report&modal=1');

    $this->withHeaders($modalHeaders)->post($workflowUrl.'/reach', [
        'gps_lat' => '25.448500',
        'gps_lng' => '81.760800',
        'gps_accuracy' => '18',
        'modal' => '1',
    ])->assertRedirect($base.'/site-visits/'.$lead->public_id.'/'.$taskPublicId.'?section=report&modal=1');

    $this->withHeaders($modalHeaders)->post($workflowUrl.'/submit', [
        'gps_lat' => '25.448510',
        'gps_lng' => '81.760810',
        'gps_accuracy' => '15',
        'state' => 'complete',
        'boq_answer' => 'yes',
        'remarks' => 'Measurements & photos done in modal',
        'modal' => '1',
    ])->assertRedirect($base.'/site-visits/'.$lead->public_id.'/'.$taskPublicId.'?section=report&modal=1');

    // Verify modal renders cleanly with Completed & Pending review
    $this->get($base.'/site-visits/'.$lead->public_id.'/'.$taskPublicId.'?section=report&modal=1')
        ->assertOk()
        ->assertSee('data-sv-workspace-root', false)
        ->assertSee('Completed')
        ->assertSee('Pending review');
});
