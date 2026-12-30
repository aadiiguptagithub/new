<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadWork;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('single page visit details and assignment actions follow visitor lead and CRM roles', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $tenant = (int) $fixture['tenant']->id;
    app(TenantContext::class)->set($tenant);
    $users = [];
    $members = [];
    foreach (['visitor' => 'site_visitor', 'other' => 'site_visitor', 'head' => 'site_visitor_lead', 'crm' => 'sales'] as $key => $role) {
        $users[$key] = User::factory()->create(['password' => 'acceptance-test-passphrase']);
        $members[$key] = (string) Str::ulid();
        DB::table('memberships')->insert([
            'public_id' => $members[$key], 'tenant_id' => $tenant, 'user_id' => $users[$key]->id, 'role' => $role, 'status' => 'active',
        ]);
    }
    $lead = app(LeadDirectory::class)->record(['name' => 'Shared visit detail', 'phone' => '+919876509876', 'source' => 'manual'], (string) Str::uuid(), null);
    DB::table('leads')->where('id', $lead->id)->update(['assignee_id' => DB::table('memberships')->where('public_id', $members['crm'])->value('id')]);
    $schedule = ['kind' => 'site_visit', 'starts_at' => now()->addDay()->toDateTimeString(), 'location' => 'Interior site', 'assignee' => $members['visitor'], 'request_key' => (string) Str::uuid()];
    $task = app(LeadWork::class)->schedule($lead->public_id, $schedule, $fixture['user']->id);
    // A lead has one open visit at a time, so the other visitor's visit belongs to another lead.
    $otherLead = app(LeadDirectory::class)->record(['name' => 'Other visit detail', 'phone' => '+919876509877', 'source' => 'manual'], (string) Str::uuid(), null);
    $otherTask = app(LeadWork::class)->schedule($otherLead->public_id, array_replace($schedule, ['assignee' => $members['other'], 'request_key' => (string) Str::uuid()]), $fixture['user']->id);
    expect(fn () => app(LeadWork::class)->schedule($lead->public_id, array_replace($schedule, ['assignee' => $members['other'], 'request_key' => (string) Str::uuid()]), $fixture['user']->id))
        ->toThrow(ValidationException::class, 'already has an open site visit');
    $base = 'http://app.atelier.test';
    $url = $base.'/site-visits/'.$lead->public_id.'/'.$task->public_id;
    $this->signIntoPanel($users['visitor']);
    $this->get($url)->assertOk()->assertSee('data-visit-confirm', false)->assertDontSee('data-visit-start', false);
    $this->postJson($url.'/workflow/confirm', [
        'confirm_status' => 'confirmed',
        'confirm_method' => 'call',
        'confirm_reason' => 'Client confirmed visit',
    ])->assertOk();
    $this->get($url)->assertOk()->assertViewHas('canWorkVisit', true)->assertViewHas('canAssignVisit', false)
        ->assertSee('data-visit-start', false)->assertDontSee('data-visit-stop', false)
        ->assertSee('data-visit-status="pending"', false)->assertSee('class="sv-history-date"', false)
        ->assertSee('id="visit-report"', false)->assertSee('id="visit-questionnaires"', false)
        ->assertSee('id="visit-remarks"', false)->assertSee('id="visit-files"', false)->assertSee('id="visit-crm"', false)
        ->assertDontSee('aria-label="Site visit sections"', false)
        ->assertViewHas('leadVisits', fn ($visits) => $visits->total() === 1);
    $this->get($base.'/site-visits')->assertOk()->assertSee('data-visit-start', false);
    $this->get($base.'/site-visits/clients/'.$lead->public_id)->assertOk()
        ->assertViewIs('workspace.site-visits.client-details')->assertSee('Client information')
        ->assertViewHas('leadVisits', fn ($visits) => $visits->total() === 1)
        ->assertDontSee('aria-label="Lead detail sections"', false);
    $this->get($url.'?section=report')->assertOk()->assertSee('Start visit')->assertDontSee('Schedule future visit');
    $this->get($url.'?section=files')->assertOk()->assertSee('Upload files');
    $this->get($url.'?section=review')->assertForbidden();
    $this->get($url.'/drawer')->assertForbidden();
    $this->get($base.'/site-visits/'.$lead->public_id.'/'.$otherTask->public_id)->assertNotFound();
    $this->get($base.'/site-visits/'.$otherLead->public_id.'/'.$otherTask->public_id)->assertNotFound();
    $this->postJson($base.'/site-visits', [])->assertForbidden();

    $this->signIntoPanel($users['crm']);
    $leadRef = $lead->url_reference ?? $lead->public_id;
    $this->get($base.'/leads/'.$leadRef)->assertOk()->assertSee('Site Visit')->assertDontSee('data-dialog-open="new-lead-visit"', false);
    $this->get($base.'/leads/'.$leadRef.'/site-visits')->assertNotFound();
    // Sales reads the visit on the lead page; the Site Visits screens are not theirs.
    $this->get($base.'/site-visits/clients/'.$leadRef)->assertForbidden();
    $this->get($url.'?section=files')->assertForbidden();
    $this->postJson($url.'/folders', ['name' => 'Not allowed'])->assertForbidden();
    $this->postJson($base.'/site-visits', [])->assertForbidden();
    // Sales may ask for a visit of their own lead, but not while one is still open.
    $this->postJson($base.'/api/v1/leads/'.$lead->public_id.'/tasks', array_replace($schedule, ['starts_at' => now()->addDay()->format('Y-m-d\TH:i'), 'request_key' => (string) Str::uuid()]))->assertUnprocessable();

    $this->signIntoPanel($users['head']);
    DB::table('lead_tasks')->where('tenant_id', $tenant)->where('id', $task->id)->update(['reschedule_count' => 1]);
    // The Site Visitor Lead assigns, reviews and may add to the visit record, but never does the on-site steps.
    $this->get($url)->assertOk()->assertViewIs('workspace.site-visits.client-details')->assertViewHas('canAssignVisit', true)->assertViewHas('canWorkVisit', true)
        ->assertSee('data-visit-status="rescheduled"', false)
        ->assertDontSee('data-visit-start', false)->assertDontSee('data-visit-stop', false);
    $this->get($base.'/site-visits')->assertOk()->assertDontSee('data-visit-start', false)->assertDontSee('data-visit-stop', false);
    $this->get($url.'/drawer')->assertOk()->assertSee('Visit date')->assertDontSee('Site files')->assertDontSee('Visit progress')->assertDontSee('Upload files');
    $this->get($url.'?section=files')->assertOk()->assertSee('Upload files');
    $this->postJson($url.'/workflow/start')->assertForbidden();
    $appointment = ['starts_at' => now('Asia/Kolkata')->addDays(2)->format('Y-m-d\TH:i'),
        'location' => 'New interior appointment', 'assignee' => $members['other'], 'request_key' => (string) Str::uuid()];
    $this->postJson($base.'/site-visits', ['lead' => $lead->public_id] + $appointment)->assertUnprocessable();
    app(TenantContext::class)->set($tenant);
    $freeLead = app(LeadDirectory::class)->record(['name' => 'Free visit detail', 'phone' => '+919876509878', 'source' => 'manual'], (string) Str::uuid(), null);
    app(TenantContext::class)->clear();
    $this->postJson($base.'/site-visits', ['lead' => $freeLead->public_id] + $appointment)->assertCreated();
    DB::table('lead_tasks')->where('tenant_id', $tenant)->where('id', $task->id)->update(['reschedule_count' => 0]);
    $this->signIntoPanel($users['visitor']);
    $this->postJson($url.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
    $this->get($base.'/site-visits/active')->assertOk()->assertSee('data-visit-reach', false)->assertDontSee('data-visit-start', false);
    $this->postJson($url.'/workflow/reach', ['gps_lat' => 25.4360, 'gps_lng' => 81.8465])->assertOk();
    $this->get($base.'/site-visits/active')->assertOk()->assertSee('data-visit-stop', false)->assertDontSee('data-visit-start', false);
    $this->get($url)->assertOk()->assertSee('data-visit-stop', false)->assertDontSee('data-visit-start', false)
        ->assertSee('data-visit-status="active"', false);
    $this->get($url.'?section=report')->assertOk()->assertSee('form="visit-'.$task->public_id.'-report-submit"', false);
    $this->postJson($url.'/workflow/submit', ['boq_answer' => 'yes', 'remarks' => 'Visit ready for review', 'gps_lat' => 25.4359, 'gps_lng' => 81.8464])->assertOk();
    $this->get($url)->assertOk()->assertDontSee('data-visit-start', false)->assertDontSee('data-visit-stop', false)
        ->assertSee('data-visit-status="review"', false)->assertSee('Pending review');
    $this->get($base.'/site-visits/completed')->assertOk()->assertDontSee('data-visit-start', false)->assertDontSee('data-visit-stop', false);
    $this->signIntoPanel($users['head']);
    $this->get($url.'?section=review')->assertOk()->assertSee('Visit ready for review')->assertSee('Approve visit');
    $this->postJson($url.'/workflow/review', ['decision' => 'approved'])->assertOk();
    $this->get($url)->assertOk()->assertSee('data-visit-status="completed"', false);
    DB::table('lead_tasks')->where('tenant_id', $tenant)->where('id', $task->id)->update(['visit_review_state' => 'needs_follow_up']);
    $this->get($url)->assertOk()->assertSee('data-visit-status="follow-up"', false)->assertSee('Needs follow-up');
    $otherTenant = $this->entitlementFixture();
    $this->signIntoPanel($otherTenant['user']);
    $this->get($url)->assertNotFound();
});

test('previous and next leads include only distinct clients with visits visible to the visitor', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $tenant = (int) $fixture['tenant']->id;
    app(TenantContext::class)->set($tenant);
    $visitor = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $visitorRef = (string) Str::ulid();
    DB::table('memberships')->insert(['public_id' => $visitorRef, 'tenant_id' => $tenant, 'user_id' => $visitor->id, 'role' => 'site_visitor', 'status' => 'active']);
    $ownerRef = DB::table('memberships')->where('tenant_id', $tenant)->where('user_id', $fixture['user']->id)->value('public_id');
    $visits = [];
    foreach (['Previous client', 'Current client', 'Hidden client', 'Next client'] as $name) {
        $lead = app(LeadDirectory::class)->record(['name' => $name, 'phone' => '+9198'.random_int(10000000, 99999999), 'source' => 'manual'], (string) Str::uuid(), null);
        $task = app(LeadWork::class)->schedule($lead->public_id, [
            'kind' => 'site_visit', 'starts_at' => now()->addDay()->toDateTimeString(), 'location' => 'Interior site',
            'assignee' => $name === 'Hidden client' ? $ownerRef : $visitorRef, 'request_key' => (string) Str::uuid(),
        ], $fixture['user']->id);
        $visits[$name] = [$lead, $task];
    }
    [$current, $task] = $visits['Current client'];
    // An earlier, finished visit of the same client: the client still counts once.
    DB::table('lead_tasks')->where('id', $task->id)->update(['state' => 'complete', 'finished_at' => now()]);
    $task = app(LeadWork::class)->schedule($current->public_id, [
        'kind' => 'site_visit', 'starts_at' => now()->addDays(2)->toDateTimeString(), 'location' => 'Second visit',
        'assignee' => $visitorRef, 'request_key' => (string) Str::uuid(),
    ], $fixture['user']->id);
    $other = $this->entitlementFixture();
    $this->signIntoPanel($visitor);
    $response = $this->get('http://app.atelier.test/site-visits/'.$current->public_id.'/'.$task->public_id)->assertOk()
        ->assertViewHas('leadTotal', 3)->assertViewHas('leadPosition', 2)
        ->assertViewHas('previousLead', fn ($lead) => $lead->public_id === $visits['Previous client'][0]->public_id)
        ->assertViewHas('nextLead', fn ($lead) => $lead->public_id === $visits['Next client'][0]->public_id)
        ->assertDontSee('Hidden client')->assertSee('rel="prev"', false)->assertSee('rel="next"', false);
    $this->get('http://app.atelier.test/site-visits/clients/'.$visits['Previous client'][0]->public_id)->assertOk()->assertViewHas('previousLead', null);
    $this->get('http://app.atelier.test/site-visits/clients/'.$visits['Next client'][0]->public_id)->assertOk()->assertViewHas('nextLead', null);
    $this->get('http://app.atelier.test/site-visits/clients/'.$visits['Hidden client'][0]->public_id)->assertForbidden();
    $this->signIntoPanel($other['user']);
    $this->get('http://app.atelier.test/site-visits/clients/'.$current->public_id)->assertNotFound();
});
