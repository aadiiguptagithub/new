<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\VisitSteps;

uses(DatabaseTransactions::class, PanelSession::class, EntitlementFixture::class, VisitSteps::class);

test('site visitors see and update only their assigned visits while admins see the team', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $tenant = (int) $fixture['tenant']->id;
    app(TenantContext::class)->set($tenant);
    $visitor = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $visitorId = DB::table('memberships')->insertGetId([
        'public_id' => (string) Str::ulid(), 'tenant_id' => $tenant, 'user_id' => $visitor->id,
        'role' => 'site_visitor', 'status' => 'active',
    ]);
    $adminId = (int) DB::table('memberships')->where('tenant_id', $tenant)->where('user_id', $fixture['user']->id)->value('id');
    $makeVisit = function (string $name, int $assignee) use ($tenant): array {
        $lead = app(LeadDirectory::class)->record([
            'name' => $name, 'phone' => '+9198'.random_int(10000000, 99999999), 'source' => 'manual',
        ], (string) Str::uuid(), null);
        $task = (string) Str::ulid();
        DB::table('lead_tasks')->insert([
            'public_id' => $task, 'tenant_id' => $tenant, 'lead_id' => $lead->id, 'assignee_id' => $assignee,
            'kind' => 'site_visit', 'state' => 'open', 'starts_at' => now()->addDay(), 'priority' => 'normal',
            'location' => 'Test site', 'request_key' => hash('sha256', (string) Str::uuid()),
            'request_fingerprint' => hash('sha256', (string) Str::uuid()), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$lead, $task];
    };
    [$ownLead, $ownTask] = $makeVisit('Assigned visitor lead', $visitorId);
    [$otherLead, $otherTask] = $makeVisit('Hidden team lead', $adminId);
    // Owning a lead must never expose another visitor's visit.
    DB::table('leads')->where('id', $otherLead->id)->update(['assignee_id' => $visitorId]);
    $this->signIntoPanel($fixture['user']);
    $this->get('http://app.atelier.test/site-visits')->assertOk()
        ->assertSee('Assigned visitor lead')->assertSee('Hidden team lead')->assertDontSee('Site Visit Leads');
    $this->signIntoPanel($visitor);
    $this->get('http://app.atelier.test/site-visits/reviews')->assertForbidden();
    $this->get('http://app.atelier.test/site-visits')->assertOk()
        ->assertSee('Assigned visitor lead')->assertDontSee('Hidden team lead');
    $ownUrl = 'http://app.atelier.test/site-visits/'.$ownLead->public_id.'/'.$ownTask;
    $otherUrl = 'http://app.atelier.test/site-visits/'.$otherLead->public_id.'/'.$otherTask;
    $this->get($ownUrl.'/drawer')->assertForbidden();
    $this->get($ownUrl.'?section=report')->assertOk();
    $this->get($otherUrl.'/drawer')->assertForbidden();
    $this->postJson($otherUrl.'/workflow/start')->assertForbidden();
    $this->postJson($otherUrl.'/workflow/submit')->assertForbidden();
    $payload = ['starts_at' => now('Asia/Kolkata')->addDay()->format('Y-m-d\TH:i'), 'location' => 'Test site', 'state' => 'complete'];
    $this->patchJson($otherUrl, $payload)->assertForbidden();
    $this->patchJson($ownUrl, $payload)->assertForbidden();
    $this->confirmVisit($ownUrl);
    $this->postJson($ownUrl.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
    $this->reachSite($ownUrl);
    $this->postJson($ownUrl.'/workflow/submit', ['boq_answer' => 'yes', 'gps_lat' => 25.4359, 'gps_lng' => 81.8464])->assertOk();
    expect(DB::table('lead_tasks')->where('public_id', $ownTask)->value('state'))->toBe('complete');
    expect(Permission::EditLeads->allowed(Panel::Workspace, 'site_visitor'))->toBeFalse();
});
