<?php

// Rules of the lead -> sales -> site visit flow: who may hold a lead, who may go on site,
// and what a visit needs before each step.

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadHandlers;
use App\Domain\Crm\LeadWork;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const FLOW_APP = 'http://app.atelier.test';
const FLOW_GPS = ['gps_lat' => 28.61, 'gps_lng' => 77.20];

function flowMember(int $tenant, string $name, string $role, ?int $customRoleId = null): object
{
    $user = User::factory()->create(['name' => $name, 'password' => 'acceptance-test-passphrase']);
    $publicId = (string) Str::ulid();
    $id = DB::table('memberships')->insertGetId([
        'public_id' => $publicId, 'tenant_id' => $tenant, 'user_id' => $user->id, 'role' => $role,
        'custom_role_id' => $customRoleId, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return (object) ['id' => $id, 'public_id' => $publicId, 'user' => $user, 'name' => $name];
}

/**
 * A studio whose plan has site visits and auto distribution, with one co-worker per role asked for.
 *
 * @param  array<string, string>  $roles  key => built-in role
 * @return array{0: array<string, mixed>, 1: int, 2: array<string, object>}
 */
function flowStudio(TestCase $test, array $roles): array
{
    $fixture = (fn () => $this->entitlementFixture())->call($test);
    $tenant = (int) $fixture['tenant']->id;
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['automation_level' => 'standard', 'site_visit' => true]);
    $members = ['owner' => (object) [
        'id' => (int) DB::table('memberships')->where('tenant_id', $tenant)->where('user_id', $fixture['user']->id)->value('id'),
        'public_id' => (string) DB::table('memberships')->where('tenant_id', $tenant)->where('user_id', $fixture['user']->id)->value('public_id'),
        'user' => $fixture['user'], 'name' => $fixture['user']->name,
    ]];
    foreach ($roles as $key => $role) {
        $members[$key] = flowMember($tenant, ucfirst($key).' Person', $role);
    }
    $test->withCredentials();

    return [$fixture, $tenant, $members];
}

function flowLead(int $tenant, object $owner, string $name, ?object $holder = null): object
{
    app(TenantContext::class)->set($tenant);
    $lead = app(LeadDirectory::class)->record(
        ['name' => $name, 'source' => 'manual', 'phone' => '+9198'.random_int(10000000, 99999999)] + ($holder !== null ? ['assignee_id' => $holder->id] : []),
        'manual:'.Str::uuid(), $owner->user->id,
    );
    app(TenantContext::class)->clear();

    return $lead;
}

function flowHolder(object $lead): ?int
{
    $holder = DB::table('leads')->where('id', $lead->id)->value('assignee_id');

    return $holder === null ? null : (int) $holder;
}

function flowStage(object $lead): string
{
    return (string) DB::table('leads')->join('lead_statuses', 'lead_statuses.id', '=', 'leads.status_id')->where('leads.id', $lead->id)->value('lead_statuses.code');
}

function flowVisit(object $lead): object
{
    return DB::table('lead_tasks')->where('lead_id', $lead->id)->where('kind', 'site_visit')->orderByDesc('id')->firstOrFail();
}

function flowBook(TestCase $test, object $lead, string $when = '+1 day'): TestResponse
{
    return $test->postJson(FLOW_APP.'/leads/'.$lead->public_id.'/tasks', [
        'kind' => 'site_visit', 'starts_at' => now('Asia/Kolkata')->modify($when)->format('Y-m-d\TH:i'),
        'location' => 'Plot 12, Civil Lines', 'tz' => 'Asia/Kolkata', 'request_key' => (string) Str::uuid(),
    ]);
}

function flowVisitUrl(object $lead): string
{
    return FLOW_APP.'/site-visits/'.$lead->public_id.'/'.flowVisit($lead)->public_id;
}

function flowStep(TestCase $test, object $lead, string $step, array $data = FLOW_GPS): TestResponse
{
    // Final Submit always carries the client's BOQ answer.
    $payload = $step === 'submit' ? $data + ['boq_answer' => 'yes'] : $data;

    return $test->postJson(flowVisitUrl($lead).'/workflow/'.$step, $payload);
}

function flowGive(TestCase $test, object $lead, object $visitor): TestResponse
{
    return $test->patchJson(flowVisitUrl($lead), ['quick_assign' => 1, 'assignee' => $visitor->public_id]);
}

function flowConfirm(TestCase $test, object $lead, string $status = 'confirmed', array $extra = []): TestResponse
{
    return flowStep($test, $lead, 'confirm', ['confirm_status' => $status, 'confirm_method' => 'call'] + $extra);
}

function flowCall(TestCase $test, object $lead, array $data): TestResponse
{
    return $test->postJson(FLOW_APP.'/leads/'.$lead->public_id.'/call-outcome', $data + [
        'connection' => 'Connected', 'disposition' => 'Interested', 'notes' => 'Wants a 3BHK interior', 'request_key' => (string) Str::uuid(),
    ]);
}

function flowCalls(object $lead): int
{
    return DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.call')->count();
}

/** A lead held by Sales with a booked visit that the given visitor is assigned to. */
function flowAssignedVisit(TestCase $test, int $tenant, array $members, string $name, string $visitorKey = 'visitor'): object
{
    $lead = flowLead($tenant, $members['owner'], $name, $members['sales'] ?? null);
    app(TenantContext::class)->set($tenant);
    app(LeadWork::class)->schedule($lead->public_id, [
        'kind' => 'site_visit', 'starts_at' => now('UTC')->addDay()->toDateTimeString(), 'assignee' => $members[$visitorKey]->public_id,
        'location' => 'Plot 12, Civil Lines', 'request_key' => (string) Str::uuid(),
    ], $members['owner']->user->id);
    app(TenantContext::class)->clear();

    return $lead;
}

// ---------------------------------------------------------------------------------------------
// Who may hold a lead
// ---------------------------------------------------------------------------------------------

test('the Owner can give a lead only to the Owner, a Manager or a Sales co-worker', function () {
    [, $tenant, $m] = flowStudio($this, ['sales' => 'sales', 'manager' => 'manager', 'estimator' => 'estimator', 'visitor' => 'site_visitor', 'visitLead' => 'site_visitor_lead', 'viewer' => 'viewer']);
    $lead = flowLead($tenant, $m['owner'], 'Handler Check');
    $this->signIntoPanel($m['owner']->user);

    foreach (['estimator', 'visitor', 'visitLead', 'viewer'] as $outsider) {
        $this->patchJson(FLOW_APP.'/leads/'.$lead->public_id.'/assign', ['assignee' => $m[$outsider]->public_id])
            ->assertStatus(422)->assertJsonPath('errors.assignee.0', LeadHandlers::REFUSAL);
        expect(flowHolder($lead))->toBeNull();
    }
    foreach (['sales', 'manager', 'owner'] as $handler) {
        $this->patchJson(FLOW_APP.'/leads/'.$lead->public_id.'/assign', ['assignee' => $m[$handler]->public_id])->assertOk();
        expect(flowHolder($lead))->toBe($m[$handler]->id);
    }

    // The same rule holds when a lead is created or edited with a co-worker picked.
    $this->postJson(FLOW_APP.'/leads', ['name' => 'New With Wrong Holder', 'phone' => '+919811100001', 'source' => 'manual',
        'request_key' => (string) Str::uuid(), 'assignee' => $m['estimator']->public_id])
        ->assertStatus(422)->assertJsonPath('errors.assignee.0', LeadHandlers::REFUSAL);
    $this->postJson(FLOW_APP.'/leads', ['name' => 'New With Sales', 'phone' => '+919811100002', 'source' => 'manual',
        'request_key' => (string) Str::uuid(), 'assignee' => $m['sales']->public_id])->assertCreated();
    expect((int) DB::table('leads')->where('tenant_id', $tenant)->where('name', 'New With Sales')->value('assignee_id'))->toBe($m['sales']->id);

    $current = DB::table('leads')->where('id', $lead->id)->first(['revision', 'status_id']);
    $this->patchJson(FLOW_APP.'/leads/'.$lead->public_id, [
        'revision' => $current->revision, 'status' => DB::table('lead_statuses')->where('id', $current->status_id)->value('public_id'),
        'assignee' => $m['visitor']->public_id,
    ])->assertStatus(422)->assertJsonPath('errors.assignee.0', LeadHandlers::REFUSAL);
    expect(flowHolder($lead))->toBe($m['owner']->id);
});

test('a custom role can hold a lead only when it has CRM & Leads access', function () {
    [, $tenant, $m] = flowStudio($this, []);
    $role = fn (string $name, array $permissions): int => DB::table('workspace_roles')->insertGetId([
        'public_id' => (string) Str::ulid(), 'tenant_id' => $tenant, 'slug' => Str::slug($name), 'name' => $name,
        'permissions' => json_encode($permissions), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $caller = flowMember($tenant, 'Tele Caller', 'viewer', $role('Tele Caller', ['leads.edit']));
    $drafter = flowMember($tenant, 'BOQ Drafter', 'viewer', $role('BOQ Drafter', ['boq.edit', 'boq.view']));
    $lead = flowLead($tenant, $m['owner'], 'Custom Role Check');
    $this->signIntoPanel($m['owner']->user);

    $this->patchJson(FLOW_APP.'/leads/'.$lead->public_id.'/assign', ['assignee' => $drafter->public_id])
        ->assertStatus(422)->assertJsonPath('errors.assignee.0', LeadHandlers::REFUSAL);
    $this->patchJson(FLOW_APP.'/leads/'.$lead->public_id.'/assign', ['assignee' => $caller->public_id])->assertOk();
    expect(flowHolder($lead))->toBe($caller->id);
});

test('an auto distribution rule takes only lead handlers and skips a receiver who stopped being one', function () {
    [, $tenant, $m] = flowStudio($this, ['sales' => 'sales', 'estimator' => 'estimator', 'visitor' => 'site_visitor']);
    $this->signIntoPanel($m['owner']->user);
    $rule = fn (array $receivers): TestResponse => $this->postJson(FLOW_APP.'/lead-distribution/rules', [
        'name' => 'Catch all '.Str::random(4), 'priority' => 10, 'match_mode' => 'all', 'method' => 'round_robin', 'is_fallback' => 1,
        'targets' => array_map(fn (object $member): array => ['member' => $member->public_id, 'weight' => 0, 'is_active' => 1], $receivers),
    ]);

    $rule([$m['estimator'], $m['visitor']])->assertStatus(422);
    expect(DB::table('lead_distribution_rules')->where('tenant_id', $tenant)->count())->toBe(0);

    $rule([$m['sales']])->assertSuccessful();
    expect(flowHolder(flowLead($tenant, $m['owner'], 'Routed To Sales')))->toBe($m['sales']->id);

    // The receiver is moved to the BOQ team: the rule no longer hands them leads.
    DB::table('memberships')->where('id', $m['sales']->id)->update(['role' => 'estimator']);
    expect(flowHolder(flowLead($tenant, $m['owner'], 'Nobody To Take It')))->toBeNull();
});

test('the Owner can give a lead by hand to a Sales co-worker who is inside an auto rule', function () {
    [, $tenant, $m] = flowStudio($this, ['sales' => 'sales', 'sales2' => 'sales']);
    $this->signIntoPanel($m['owner']->user);
    $this->postJson(FLOW_APP.'/lead-distribution/rules', [
        'name' => 'Sales rule', 'priority' => 10, 'match_mode' => 'all', 'method' => 'round_robin', 'is_fallback' => 1,
        'targets' => [['member' => $m['sales']->public_id, 'weight' => 0, 'is_active' => 1]],
    ])->assertSuccessful();
    $lead = flowLead($tenant, $m['owner'], 'Hand Over', $m['sales2']);
    expect(flowHolder($lead))->toBe($m['sales2']->id);

    $this->patchJson(FLOW_APP.'/leads/'.$lead->public_id.'/assign', ['assignee' => $m['sales']->public_id])->assertOk();
    expect(flowHolder($lead))->toBe($m['sales']->id);

    // And away from them again, although the rule manages that co-worker.
    $this->patchJson(FLOW_APP.'/leads/'.$lead->public_id.'/assign', ['assignee' => $m['sales2']->public_id])->assertOk();
    expect(flowHolder($lead))->toBe($m['sales2']->id);

    $page = $this->get(FLOW_APP.'/leads/'.($lead->url_reference ?? $lead->public_id))->assertOk();
    $page->assertSee('ld-hero-owner-select', false)->assertDontSee('Managed by Auto Distribution');
});

// ---------------------------------------------------------------------------------------------
// Who goes on site, who reviews
// ---------------------------------------------------------------------------------------------

test('the Owner can take a visit, do it on site, and the Site Visitor Lead reviews it', function () {
    [, $tenant, $m] = flowStudio($this, ['sales' => 'sales', 'visitLead' => 'site_visitor_lead']);
    $lead = flowLead($tenant, $m['owner'], 'Owner Goes', $m['sales']);
    $this->signIntoPanel($m['owner']->user);
    flowBook($this, $lead)->assertCreated();

    flowGive($this, $lead, $m['owner'])->assertOk();
    expect((int) flowVisit($lead)->assignee_id)->toBe($m['owner']->id);
    flowConfirm($this, $lead)->assertOk();
    flowStep($this, $lead, 'start')->assertOk();
    flowStep($this, $lead, 'reach')->assertOk();
    flowStep($this, $lead, 'submit')->assertOk();
    expect(flowVisit($lead)->state)->toBe('complete');

    // Their own visit goes to the Site Visitor Lead for review.
    flowStep($this, $lead, 'review', ['decision' => 'approved'])->assertForbidden();
    expect(flowVisit($lead)->visit_review_state)->toBe('pending');

    $this->signIntoPanel($m['visitLead']->user);
    flowStep($this, $lead, 'review', ['decision' => 'approved'])->assertOk();
    expect(flowVisit($lead)->visit_review_state)->toBe('approved');
});

test('with no other reviewer in the studio the Owner reviews their own visit', function () {
    [, $tenant, $m] = flowStudio($this, ['sales' => 'sales']);
    $lead = flowAssignedVisit($this, $tenant, $m, 'Solo Owner', 'owner');
    $this->signIntoPanel($m['owner']->user);
    flowConfirm($this, $lead)->assertOk();
    flowStep($this, $lead, 'start')->assertOk();
    flowStep($this, $lead, 'reach')->assertOk();
    flowStep($this, $lead, 'submit')->assertOk();

    flowStep($this, $lead, 'review', ['decision' => 'approved'])->assertOk();
    expect(flowVisit($lead)->visit_review_state)->toBe('approved');
});

test('the Owner reviews a visitor\'s visit without any setting and can step in on a visit', function () {
    [, $tenant, $m] = flowStudio($this, ['sales' => 'sales', 'visitor' => 'site_visitor']);
    $reviewed = flowAssignedVisit($this, $tenant, $m, 'Visitor Did It');
    $takenOver = flowAssignedVisit($this, $tenant, $m, 'Owner Steps In');

    $this->signIntoPanel($m['visitor']->user);
    flowConfirm($this, $reviewed)->assertOk();
    flowStep($this, $reviewed, 'start')->assertOk();
    flowStep($this, $reviewed, 'reach')->assertOk();
    flowStep($this, $reviewed, 'submit')->assertOk();
    flowConfirm($this, $takenOver)->assertOk();

    $this->signIntoPanel($m['owner']->user);
    flowStep($this, $reviewed, 'review', ['decision' => 'approved'])->assertOk();
    expect(flowVisit($reviewed)->visit_review_state)->toBe('approved');

    // The visitor could not go, so the Owner starts the visit and it becomes theirs.
    flowStep($this, $takenOver, 'start')->assertOk();
    expect((int) flowVisit($takenOver)->assignee_id)->toBe($m['owner']->id);
    flowStep($this, $takenOver, 'reach')->assertOk();
    flowStep($this, $takenOver, 'submit')->assertOk();
    expect(flowVisit($takenOver)->state)->toBe('complete');
});

test('a Site Visitor Lead assigns, confirms and reviews but does not go on site', function () {
    [, $tenant, $m] = flowStudio($this, ['sales' => 'sales', 'visitor' => 'site_visitor', 'visitLead' => 'site_visitor_lead']);
    $lead = flowLead($tenant, $m['owner'], 'Lead Stays In Office', $m['sales']);
    $this->signIntoPanel($m['sales']->user);
    flowBook($this, $lead)->assertCreated();

    $this->signIntoPanel($m['visitLead']->user);
    flowGive($this, $lead, $m['visitLead'])->assertStatus(422);
    flowGive($this, $lead, $m['sales'])->assertStatus(422);
    flowGive($this, $lead, $m['visitor'])->assertOk();
    flowConfirm($this, $lead)->assertOk();
    flowStep($this, $lead, 'start')->assertForbidden();
    expect(flowVisit($lead)->visit_started_at)->toBeNull();

    $this->signIntoPanel($m['visitor']->user);
    flowStep($this, $lead, 'start')->assertOk();

    $this->signIntoPanel($m['visitLead']->user);
    flowStep($this, $lead, 'reach')->assertForbidden();
    flowStep($this, $lead, 'checkin')->assertForbidden();
    flowStep($this, $lead, 'submit')->assertForbidden();
    $this->get(flowVisitUrl($lead))->assertOk()->assertDontSee('data-visit-reach', false)->assertDontSee('data-visit-stop', false);

    $this->signIntoPanel($m['visitor']->user);
    $this->get(flowVisitUrl($lead))->assertOk()->assertSee('data-visit-reach', false);
    flowStep($this, $lead, 'reach')->assertOk();
    flowStep($this, $lead, 'submit')->assertOk();
    flowStep($this, $lead, 'review', ['decision' => 'approved'])->assertForbidden();

    $this->signIntoPanel($m['visitLead']->user);
    flowStep($this, $lead, 'review', ['decision' => 'approved'])->assertOk();
    expect(flowVisit($lead)->visit_review_state)->toBe('approved');
});

// ---------------------------------------------------------------------------------------------
// What each step of a visit needs
// ---------------------------------------------------------------------------------------------

test('a visit starts only after the client confirmed and is submitted only after Reached', function () {
    [, $tenant, $m] = flowStudio($this, ['sales' => 'sales', 'visitor' => 'site_visitor']);
    $lead = flowAssignedVisit($this, $tenant, $m, 'Step Order');
    $this->signIntoPanel($m['visitor']->user);

    flowStep($this, $lead, 'start')->assertStatus(422)->assertJsonPath('errors.visit.0', 'Confirm the visit with the client by call or WhatsApp before starting.');
    flowConfirm($this, $lead, 'reconfirm')->assertOk();
    flowStep($this, $lead, 'start')->assertStatus(422);
    expect(flowVisit($lead)->visit_started_at)->toBeNull();

    flowConfirm($this, $lead)->assertOk();
    flowStep($this, $lead, 'start')->assertOk();
    flowStep($this, $lead, 'submit')->assertStatus(422)->assertJsonPath('errors.visit.0', 'Mark Reached Site before Final Submit.');
    expect(flowVisit($lead)->visit_submitted_at)->toBeNull()->and(flowStage($lead))->toBe('site_visit_scheduled');

    flowStep($this, $lead, 'reach')->assertOk();
    flowStep($this, $lead, 'submit')->assertOk();
    expect(flowVisit($lead)->state)->toBe('complete')->and(flowStage($lead))->toBe('site_visit_completed');
});

test('a lead has one open visit at a time and a visit is never booked for a past day', function () {
    [, $tenant, $m] = flowStudio($this, ['sales' => 'sales', 'visitLead' => 'site_visitor_lead']);
    $lead = flowLead($tenant, $m['owner'], 'One Visit', $m['sales']);
    $past = flowLead($tenant, $m['owner'], 'Past Day', $m['sales']);
    $this->signIntoPanel($m['sales']->user);

    flowBook($this, $past, '-1 day')->assertStatus(422)->assertJsonValidationErrors('starts_at');
    expect(DB::table('lead_tasks')->where('lead_id', $past->id)->count())->toBe(0);

    flowBook($this, $lead)->assertCreated();
    flowBook($this, $lead, '+2 days')->assertStatus(422)->assertJsonValidationErrors('visit');
    expect(DB::table('lead_tasks')->where('lead_id', $lead->id)->where('kind', 'site_visit')->count())->toBe(1);

    // The call drawer refuses a second visit too, and says so on its own field; the call is not half-saved.
    $visitFields = ['schedule_site_visit' => 1, 'visit_starts_at' => now('Asia/Kolkata')->addDays(3)->format('Y-m-d\TH:i'), 'visit_location' => 'Site A'];
    flowCall($this, $lead, $visitFields)->assertStatus(422)->assertJsonValidationErrors('schedule_site_visit');
    expect(flowCalls($lead))->toBe(0);
    flowCall($this, $lead, [])->assertSuccessful();
    expect(flowCalls($lead))->toBe(1);

    // The Site Visitor Lead cannot move the open visit to a past day either.
    $this->signIntoPanel($m['visitLead']->user);
    $this->patchJson(flowVisitUrl($lead), ['starts_at' => now('Asia/Kolkata')->subDays(2)->format('Y-m-d\TH:i'), 'location' => 'Plot 12, Civil Lines', 'state' => 'open'])
        ->assertStatus(422)->assertJsonValidationErrors('starts_at');
    flowConfirm($this, $lead, 'reschedule', ['starts_at' => now('Asia/Kolkata')->subDays(2)->format('Y-m-d\TH:i')])->assertStatus(422);

    // Once that visit is closed the next one can be booked.
    flowConfirm($this, $lead, 'cancelled', ['confirm_reason' => 'Client not available'])->assertOk();
    $this->signIntoPanel($m['sales']->user);
    flowBook($this, $lead, '+2 days')->assertCreated();
});

test('the visitor can record that the client cancelled, with a reason, and the lead goes back to Contacted', function () {
    [, $tenant, $m] = flowStudio($this, ['sales' => 'sales', 'visitor' => 'site_visitor', 'visitor2' => 'site_visitor']);
    $lead = flowLead($tenant, $m['owner'], 'Client Cancels', $m['sales']);
    $this->signIntoPanel($m['sales']->user);
    flowCall($this, $lead, ['schedule_site_visit' => 1, 'visit_starts_at' => now('Asia/Kolkata')->addDay()->format('Y-m-d\TH:i'), 'visit_location' => 'Site A'])->assertSuccessful();
    expect(flowStage($lead))->toBe('site_visit_scheduled');
    $this->signIntoPanel($m['owner']->user);
    flowGive($this, $lead, $m['visitor'])->assertOk();

    // Another visitor has nothing to do with this visit.
    $this->signIntoPanel($m['visitor2']->user);
    flowConfirm($this, $lead, 'cancelled', ['confirm_reason' => 'Client not available'])->assertForbidden();

    $this->signIntoPanel($m['visitor']->user);
    flowConfirm($this, $lead, 'cancelled')->assertStatus(422)->assertJsonValidationErrors('confirm_reason');
    expect(flowVisit($lead)->state)->toBe('open');

    flowConfirm($this, $lead, 'cancelled', ['confirm_reason' => 'Client not available'])->assertOk();
    expect(flowVisit($lead)->state)->toBe('cancelled')->and(flowStage($lead))->toBe('contacted');
    $undo = DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.pipeline')->orderByDesc('id')->value('details');
    expect(json_decode((string) $undo, true))->toMatchArray(['automatic' => true, 'reason' => 'visit_cancelled']);
});

test('a cancelled visit does not pull back a lead that has moved further', function () {
    [, $tenant, $m] = flowStudio($this, ['sales' => 'sales', 'visitor' => 'site_visitor']);
    $lead = flowAssignedVisit($this, $tenant, $m, 'Already Qualified');
    $qualified = DB::table('lead_statuses')->where('tenant_id', $tenant)->where('code', 'qualified')->value('id');
    DB::table('leads')->where('id', $lead->id)->update(['status_id' => $qualified]);
    $this->signIntoPanel($m['visitor']->user);

    flowConfirm($this, $lead, 'cancelled', ['confirm_reason' => 'Client not available'])->assertOk();
    expect(flowVisit($lead)->state)->toBe('cancelled')->and(flowStage($lead))->toBe('qualified');
});

// ---------------------------------------------------------------------------------------------
// When something changes in between
// ---------------------------------------------------------------------------------------------

test('open visits of a suspended visitor return to the unassigned list', function () {
    [, $tenant, $m] = flowStudio($this, ['sales' => 'sales', 'visitor' => 'site_visitor', 'visitor2' => 'site_visitor']);
    $suspended = flowAssignedVisit($this, $tenant, $m, 'Visitor Suspended');
    $moved = flowAssignedVisit($this, $tenant, $m, 'Visitor Moved Team', 'visitor2');
    $this->signIntoPanel($m['owner']->user);

    $this->patchJson(FLOW_APP.'/team/members/'.$m['visitor']->public_id, ['role_choice' => 'site_visitor', 'status' => 'suspended'])->assertSuccessful();
    $visit = flowVisit($suspended);
    expect($visit->assignee_id)->toBeNull()->and($visit->on_behalf_of_id)->toBeNull()->and($visit->state)->toBe('open');

    // The same when a visitor is moved to a team that does not go on site.
    $this->patchJson(FLOW_APP.'/team/members/'.$m['visitor2']->public_id, ['role_choice' => 'estimator', 'status' => 'active'])->assertSuccessful();
    expect(flowVisit($moved)->assignee_id)->toBeNull();

    $this->get(FLOW_APP.'/site-visits?state=unassigned')->assertOk()->assertSee('Visitor Suspended')->assertSee('Visitor Moved Team');
});

test('a visit the Owner goes on stays with the Owner when the lead is given to Sales', function () {
    [, $tenant, $m] = flowStudio($this, ['sales' => 'sales']);
    $lead = flowLead($tenant, $m['owner'], 'Owner Holds Both', $m['owner']);
    app(TenantContext::class)->set($tenant);
    $work = app(LeadWork::class);
    $book = fn (array $fields): object => $work->schedule($lead->public_id, $fields + [
        'starts_at' => now('UTC')->addDay()->toDateTimeString(), 'assignee' => $m['owner']->public_id, 'request_key' => (string) Str::uuid(),
    ], $m['owner']->user->id);
    $visit = $book(['kind' => 'site_visit', 'location' => 'Plot 12, Civil Lines']);
    $followUp = $book(['kind' => 'follow_up']);
    app(TenantContext::class)->clear();
    $this->signIntoPanel($m['owner']->user);

    $this->patchJson(FLOW_APP.'/leads/'.$lead->public_id.'/assign', ['assignee' => $m['sales']->public_id])->assertOk();

    $task = fn (object $row): object => DB::table('lead_tasks')->where('id', $row->id)->firstOrFail();
    expect((int) $task($visit)->assignee_id)->toBe($m['owner']->id)
        ->and((int) $task($visit)->on_behalf_of_id)->toBe($m['sales']->id)
        // The follow-up is lead work, so it moves to the new owner of the lead.
        ->and((int) $task($followUp)->assignee_id)->toBe($m['sales']->id);
});

test('a lead marked lost while the visitor is on site keeps that visit', function () {
    [, $tenant, $m] = flowStudio($this, ['sales' => 'sales', 'visitor' => 'site_visitor']);
    $onSite = flowAssignedVisit($this, $tenant, $m, 'Lost While On Site');
    $notStarted = flowAssignedVisit($this, $tenant, $m, 'Lost Before Visit');
    $this->signIntoPanel($m['visitor']->user);
    flowConfirm($this, $onSite)->assertOk();
    flowStep($this, $onSite, 'start')->assertOk();

    $this->signIntoPanel($m['sales']->user);
    flowCall($this, $onSite, ['disposition' => 'Not Interested'])->assertSuccessful();
    flowCall($this, $notStarted, ['disposition' => 'Not Interested'])->assertSuccessful();
    expect(flowVisit($onSite)->state)->toBe('open')->and(flowVisit($notStarted)->state)->toBe('cancelled');

    $this->signIntoPanel($m['visitor']->user);
    flowStep($this, $onSite, 'reach')->assertOk();
    flowStep($this, $onSite, 'submit')->assertOk();
    expect(flowVisit($onSite)->state)->toBe('complete');
});

test('the visit of an archived lead cannot be started', function () {
    [, $tenant, $m] = flowStudio($this, ['sales' => 'sales', 'visitor' => 'site_visitor']);
    $lead = flowAssignedVisit($this, $tenant, $m, 'Archived Lead');
    $this->signIntoPanel($m['visitor']->user);
    flowConfirm($this, $lead)->assertOk();

    DB::table('leads')->where('id', $lead->id)->update(['archived_at' => now()]);
    flowStep($this, $lead, 'start')->assertStatus(422)->assertJsonPath('errors.visit.0', 'This lead is archived. Restore it before starting the visit.');
    expect(flowVisit($lead)->visit_started_at)->toBeNull();

    DB::table('leads')->where('id', $lead->id)->update(['archived_at' => null]);
    flowStep($this, $lead, 'start')->assertOk();
});

test('on a plan without site visits the call drawer offers no visit and the call is still saved', function () {
    [$fixture, $tenant, $m] = flowStudio($this, ['sales' => 'sales']);
    $lead = flowLead($tenant, $m['owner'], 'No Visit Plan', $m['sales']);
    $this->signIntoPanel($m['sales']->user);
    $drawer = FLOW_APP.'/leads/'.$lead->public_id.'/call-outcome';
    $this->get($drawer)->assertOk()->assertSee('name="schedule_site_visit"', false);

    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['site_visit' => false]);
    $this->get($drawer)->assertOk()->assertDontSee('name="schedule_site_visit"', false)->assertSee('data-call-visit-blocked', false);

    // A stale page still sends the visit: it is refused on the drawer's field and nothing is saved.
    flowCall($this, $lead, ['schedule_site_visit' => 1, 'visit_starts_at' => now('Asia/Kolkata')->addDay()->format('Y-m-d\TH:i'), 'visit_location' => 'Site A'])
        ->assertStatus(422)->assertJsonValidationErrors('schedule_site_visit');
    expect(flowCalls($lead))->toBe(0);

    flowCall($this, $lead, [])->assertSuccessful();
    expect(flowCalls($lead))->toBe(1)->and(DB::table('lead_tasks')->where('lead_id', $lead->id)->where('kind', 'site_visit')->count())->toBe(0);
});

// ---------------------------------------------------------------------------------------------
// "Schedule site visit" in the leads list: /leads/{lead}/schedule-visit
// ---------------------------------------------------------------------------------------------

function flowScheduleLink(object $lead): string
{
    return FLOW_APP.'/leads/'.(DB::table('leads')->where('id', $lead->id)->value('url_reference') ?? $lead->public_id).'/schedule-visit';
}

function flowLeadPage(object $lead, string $suffix = ''): string
{
    return FLOW_APP.'/leads/'.(DB::table('leads')->where('id', $lead->id)->value('url_reference') ?? $lead->public_id).$suffix;
}

const FLOW_VISIT_DRAWER_OPEN = '/<dialog[^>]*id="schedule-site-visit"[^>]*\sopen[\s>]/';

test('the Schedule site visit link opens the lead page with the visit drawer for whoever handles the lead but does not assign visits', function (string $role) {
    [, $tenant, $m] = flowStudio($this, ['sales' => 'sales', 'manager' => 'manager', 'visitLead' => 'site_visitor_lead']);
    $lead = flowLead($tenant, $m['owner'], 'Link For '.ucfirst($role), $m['sales']);
    $this->signIntoPanel($m[$role]->user);

    $this->get(flowScheduleLink($lead))->assertRedirect(flowLeadPage($lead, '?schedule_visit=1'));
    $page = $this->get(flowLeadPage($lead, '?schedule_visit=1'))->assertOk()->assertSee('Visit will be scheduled as', false);
    expect($page->getContent())->toMatch(FLOW_VISIT_DRAWER_OPEN);
    // Without the link the drawer stays closed until its button is pressed.
    expect($this->get(flowLeadPage($lead))->assertOk()->getContent())->not->toMatch(FLOW_VISIT_DRAWER_OPEN);

    // The drawer books the visit Unassigned; the Site Visitor Lead assigns it later.
    flowBook($this, $lead)->assertCreated();
    expect(flowVisit($lead)->assignee_id)->toBeNull()->and(flowVisit($lead)->state)->toBe('open');
})->with(['sales', 'manager']);

test('the Schedule site visit link takes the Owner to the Site Visit table with that lead picked', function () {
    [, $tenant, $m] = flowStudio($this, ['sales' => 'sales']);
    $lead = flowLead($tenant, $m['owner'], 'Owner Picks Lead', $m['sales']);
    $reference = DB::table('leads')->where('id', $lead->id)->value('url_reference') ?? $lead->public_id;
    $this->signIntoPanel($m['owner']->user);

    $this->get(flowScheduleLink($lead))->assertRedirect(FLOW_APP.'/site-visits?lead='.$reference);
    $this->get(FLOW_APP.'/site-visits?lead='.$reference)->assertOk()->assertSee('visit-lead-picker', false);
});

test('the Schedule site visit link says why when the lead cannot take a new visit', function (string $case) {
    [$fixture, $tenant, $m] = flowStudio($this, ['sales' => 'sales']);
    $lead = flowLead($tenant, $m['owner'], 'Blocked '.$case, $m['sales']);
    $this->signIntoPanel($m['sales']->user);
    if ($case === 'open visit') {
        flowBook($this, $lead)->assertCreated();
        $notice = 'This lead already has an open site visit. Reschedule or finish that visit first.';
    } else {
        DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['site_visit' => false]);
        $notice = 'Site Visits are available on Interior Pro and Studio Enterprise plans. Upgrade in Plan & Billing.';
    }
    $before = DB::table('lead_tasks')->where('lead_id', $lead->id)->count();

    $this->get(flowScheduleLink($lead))->assertRedirect(flowLeadPage($lead, '/site-visit'));
    // The reason is shown once, on the page the link lands on.
    $page = $this->get(flowLeadPage($lead, '/site-visit'))->assertOk()->assertSee($notice);
    expect($page->getContent())->not->toMatch(FLOW_VISIT_DRAWER_OPEN)
        ->and(DB::table('lead_tasks')->where('lead_id', $lead->id)->count())->toBe($before);
})->with(['open visit', 'plan without site visits']);

test('the Schedule site visit link is refused to anyone who does not handle the lead', function (string $role) {
    [, $tenant, $m] = flowStudio($this, [
        'sales' => 'sales', 'otherSales' => 'sales', 'visitLead' => 'site_visitor_lead', 'visitor' => 'site_visitor',
        'boqLead' => 'boq_lead', 'maker' => 'estimator', 'viewer' => 'viewer',
    ]);
    $lead = flowLead($tenant, $m['owner'], 'Not Yours '.$role, $m['sales']);
    $this->signIntoPanel($m[$role]->user);

    $this->get(flowScheduleLink($lead))->assertForbidden();
    expect(DB::table('lead_tasks')->where('lead_id', $lead->id)->count())->toBe(0);
})->with(['otherSales', 'visitLead', 'visitor', 'boqLead', 'maker', 'viewer']);

test('the Schedule site visit link never opens a lead of another studio or a signed-out visitor', function () {
    [, $tenant, $m] = flowStudio($this, ['sales' => 'sales']);
    [, $otherTenant, $other] = flowStudio($this, ['sales' => 'sales']);
    $lead = flowLead($tenant, $m['owner'], 'Home Studio Lead', $m['sales']);
    $foreign = flowLead($otherTenant, $other['owner'], 'Other Studio Lead', $other['sales']);

    $this->get(flowScheduleLink($lead))->assertRedirect();
    expect(DB::table('lead_tasks')->where('lead_id', $lead->id)->count())->toBe(0);

    $this->signIntoPanel($m['sales']->user);
    $this->get(FLOW_APP.'/leads/'.$foreign->public_id.'/schedule-visit')->assertNotFound();
    $this->get(flowScheduleLink($foreign))->assertNotFound();
    $this->get(FLOW_APP.'/leads/'.$foreign->public_id.'?schedule_visit=1')->assertNotFound();
});

test('the Schedule site visit link moves an old id address to the lead\'s own address first', function () {
    [, $tenant, $m] = flowStudio($this, ['sales' => 'sales']);
    $lead = flowLead($tenant, $m['owner'], 'Old Address Lead', $m['sales']);
    $reference = DB::table('leads')->where('id', $lead->id)->value('url_reference');
    $this->signIntoPanel($m['sales']->user);

    if ($reference !== null) {
        $this->get(FLOW_APP.'/leads/'.$lead->public_id.'/schedule-visit')->assertRedirect(FLOW_APP.'/leads/'.$reference.'/schedule-visit');
    }
    $this->get(flowScheduleLink($lead))->assertRedirect(flowLeadPage($lead, '?schedule_visit=1'));
});
