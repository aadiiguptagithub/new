<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('strict role isolation across sales, site_visitor, site_visitor_lead, and site visit assignment & review', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $tenant = (int) $fixture['tenant']->id;
    $ownerUser = $fixture['user'];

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
    $visitLead = $makeMember('site_visitor_lead', 'Visit Team Lead');
    $estimator = $makeMember('estimator', 'BOQ Estimator');

    // Create a lead assigned to Sales Rep
    app(TenantContext::class)->set($tenant);
    $lead = app(LeadDirectory::class)->record([
        'name' => 'Isolation Client',
        'phone' => '+919876543210',
        'source' => 'manual',
    ], (string) Str::uuid(), $ownerUser->id);
    DB::table('leads')->where('id', $lead->id)->update(['assignee_id' => $sales['id']]);

    $base = 'http://app.atelier.test';
    $leadRef = $lead->url_reference ?? $lead->public_id;

    // 1. Sales can access Leads & schedule an UNASSIGNED site visit, but is blocked from Site Visits & BOQ
    $this->signIntoPanel($sales['user']);
    $this->get($base.'/leads')->assertOk()
        ->assertDontSee('href="'.$base.'/site-visits"', false)
        ->assertDontSee('href="'.$base.'/boq"', false);
    $this->get($base.'/leads/'.$leadRef)->assertOk()->assertDontSee('BOQ &amp; quotation', false);
    $this->get(route('workspace.leads.commercial', $leadRef))->assertForbidden();
    $this->get($base.'/site-visits')->assertForbidden();
    $this->get(route('workspace.boq.index'))->assertForbidden();
    $this->get(route('workspace.quotations.index'))->assertForbidden();

    // Schedule site visit from CRM/Leads (even if assignee is tampered, must save as Unassigned)
    $visitSlot = now('Asia/Kolkata')->addDay()->setTime(11, 0)->format('Y-m-d\TH:i');
    $this->postJson($base.'/leads/'.$lead->public_id.'/tasks', [
        'kind' => 'site_visit',
        'starts_at' => $visitSlot,
        'location' => 'Plot 12, Civil Lines',
        'assignee' => $sales['public_id'],
        'tz' => 'Asia/Kolkata',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated();

    $visitTask = DB::table('lead_tasks')
        ->where('tenant_id', $tenant)
        ->where('lead_id', $lead->id)
        ->where('kind', 'site_visit')
        ->first();
    expect($visitTask)->not->toBeNull()
        ->and($visitTask->assignee_id)->toBeNull();

    $visitUrl = $base.'/site-visits/'.$lead->public_id.'/'.$visitTask->public_id;
    $this->get($visitUrl)->assertForbidden();
    $this->postJson($visitUrl.'/workflow/confirm', [
        'confirm_status' => 'confirmed',
        'confirm_method' => 'call',
    ])->assertForbidden();

    // 2. Site Visitor Lead sees NO Leads and NO BOQ, sees Unassigned visit, and can ONLY assign to Site Visitor
    $this->signIntoPanel($visitLead['user']);
    $this->get($base.'/leads')->assertForbidden();
    $this->get(route('workspace.boq.index'))->assertForbidden();
    $this->get(route('workspace.quotations.index'))->assertForbidden();
    $this->get($base.'/site-visits?state=unassigned')->assertOk()->assertSee('Isolation Client');

    // Trying to assign a Sales Rep or Estimator must fail (422)
    $this->patchJson($visitUrl, [
        'starts_at' => $visitSlot,
        'location' => 'Plot 12, Civil Lines',
        'assignee' => $sales['public_id'],
        'state' => 'open',
    ])->assertStatus(422);

    $this->patchJson($visitUrl, [
        'starts_at' => $visitSlot,
        'location' => 'Plot 12, Civil Lines',
        'assignee' => $estimator['public_id'],
        'state' => 'open',
    ])->assertStatus(422);

    // Assigning to Site Visitor succeeds!
    $this->patchJson($visitUrl, [
        'starts_at' => $visitSlot,
        'location' => 'Plot 12, Civil Lines',
        'assignee' => $visitor['public_id'],
        'state' => 'open',
    ])->assertOk();
    expect((int) DB::table('lead_tasks')->where('id', $visitTask->id)->value('assignee_id'))->toBe($visitor['id']);

    // 3. Site Visitor sees NO Leads, NO BOQ, NO Reviews; executes Confirm -> Start -> Reached -> Submit with GPS
    $this->signIntoPanel($visitor['user']);
    $this->get($base.'/leads')->assertForbidden();
    $this->get(route('workspace.boq.index'))->assertForbidden();
    $this->get(route('workspace.quotations.index'))->assertForbidden();
    $this->get($base.'/site-visits/reviews')->assertForbidden();
    $this->get($base.'/site-visits')->assertOk()->assertSee('Isolation Client');

    $this->postJson($visitUrl.'/workflow/confirm', [
        'confirm_status' => 'confirmed',
        'confirm_method' => 'call',
        'confirm_reason' => 'Client confirmed visit',
    ])->assertOk();
    $this->postJson($visitUrl.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
    $this->postJson($visitUrl.'/workflow/reach', ['gps_lat' => 25.4410, 'gps_lng' => 81.8510])->assertOk();
    $this->postJson($visitUrl.'/workflow/submit', ['boq_answer' => 'yes', 'gps_lat' => 25.4412, 'gps_lng' => 81.8512, 'remarks' => 'All measurements taken'])->assertOk();
    $this->postJson($visitUrl.'/workflow/review', ['decision' => 'approved'])->assertForbidden();

    // 4. Site Visit Settings rejects random roles like sales/estimator/viewer; Site Visitor Lead and Owner/Admin always review
    $this->signIntoPanel($ownerUser);
    $this->get($base.'/site-visits/settings')->assertOk()
        ->assertSee('Site Visitor Lead')
        ->assertDontSee('Sales Co-worker');
    $this->patchJson($base.'/site-visits/settings', [
        'revision' => DB::table('workspace_settings')->where('tenant_id', $tenant)->value('revision') ?? 0,
        'reviewer_roles' => ['site_visitor_lead', 'sales'],
    ])->assertStatus(422);

    // Site Visitor Lead reviews and approves cleanly!
    $this->signIntoPanel($visitLead['user']);
    $this->get($base.'/site-visits/reviews')->assertOk()->assertSee('Isolation Client');
    $this->postJson($visitUrl.'/workflow/review', ['decision' => 'approved', 'remarks' => 'GPS verified on Google Maps'])->assertOk();
    expect(DB::table('lead_tasks')->where('id', $visitTask->id)->value('visit_review_state'))->toBe('approved');

    // Owner/Admin is a reviewer without any setting: the request is allowed and stops only because the visit is already reviewed.
    $this->signIntoPanel($ownerUser);
    $this->postJson($visitUrl.'/workflow/review', ['decision' => 'approved'])->assertConflict();
});

test('permission catalog exposes dedicated site visit assign and review permissions', function () {
    $catalog = Permission::workspaceCatalog();
    expect($catalog)->toHaveKeys(['site_visits.edit', 'site_visits.assign', 'site_visits.review']);
    expect(Permission::workspaceRolePermissions('sales'))->toBe(['leads.edit', 'workspace.read'])
        ->and(Permission::workspaceRolePermissions('site_visitor'))->toBe(['site_visits.edit', 'workspace.read'])
        ->and(Permission::workspaceRolePermissions('site_visitor_lead'))->toBe(['site_visits.edit', 'site_visits.assign', 'site_visits.review', 'workspace.read']);
});
