<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\SiteVisitWorkflow;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\VisitSteps;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class, VisitSteps::class);

test('main list shows only untouched visits and separate workflow lists show four relevant summary cards', function () {
    $fixture = $this->entitlementFixture();
    $tenant = (int) $fixture['tenant']->id;
    $member = (int) DB::table('memberships')->where('tenant_id', $tenant)->where('user_id', $fixture['user']->id)->value('id');
    [, $upcoming] = workflowTestVisit($tenant, $member, 'Upcoming untouched');
    [, $overdue] = workflowTestVisit($tenant, $member, 'Overdue untouched');
    [, $active] = workflowTestVisit($tenant, $member, 'Started active');
    [, $pending] = workflowTestVisit($tenant, $member, 'Pending review');
    [, $reviewed] = workflowTestVisit($tenant, $member, 'Reviewed complete');
    [, $cancelled] = workflowTestVisit($tenant, $member, 'Cancelled untouched');
    DB::table('lead_tasks')->where('public_id', $cancelled)->update(['state' => 'cancelled', 'finished_at' => now()]);
    DB::table('lead_tasks')->where('public_id', $upcoming)->update(['starts_at' => now()->addDays(2), 'reschedule_count' => 1, 'reassign_request_state' => 'pending']);
    DB::table('lead_tasks')->where('public_id', $overdue)->update(['starts_at' => now()->subDay()]);
    DB::table('lead_tasks')->where('public_id', $active)->update(['starts_at' => now()->subDay(), 'visit_started_at' => now()->subMinutes(10), 'reschedule_count' => 1, 'reassign_request_state' => 'pending']);
    DB::table('lead_tasks')->whereIn('public_id', [$pending, $reviewed])->update([
        'state' => 'complete', 'finished_at' => now()->subMinutes(30), 'visit_started_at' => now()->subHour(), 'visit_submitted_at' => now()->subMinutes(30),
        'visit_duration_seconds' => 1800, 'visit_review_state' => 'pending',
    ]);
    DB::table('lead_tasks')->where('public_id', $reviewed)->update(['visit_review_state' => 'approved']);
    $this->signIntoPanel($fixture['user']);
    $base = 'http://app.atelier.test/site-visits';
    $rows = function (string $url, array $expected) {
        $response = $this->get($url)->assertOk();
        expect($response->viewData('visits')->getCollection()->pluck('public_id')->all())->toEqualCanonicalizing($expected);
        expect($response->viewData('summaryCards'))->toHaveCount(4);

        return $response;
    };
    $response = $rows($base, [$upcoming, $overdue]);
    expect(array_column($response->viewData('summaryCards'), 'value'))->toBe([2, 0, 1, 1]);
    expect($response->viewData('myVisitsCount'))->toBe(2)
        ->and($response->viewData('rescheduledCount'))->toBe(1)
        ->and($response->viewData('pendingRequestsCount'))->toBe(1);
    $rows($base.'?state=mine', [$upcoming, $overdue]);
    $rows($base.'?state=requests', [$upcoming]);
    $rows($base.'?state=rescheduled', [$upcoming]);
    $rows($base.'?state=complete', []);
    $rows($base.'?state=cancelled', []);
    expect($response->viewData('activeCount'))->toBe(1)->and($response->viewData('reviewCount'))->toBe(1)
        ->and($response->viewData('overdueCount'))->toBe(1)->and($response->viewData('upcomingCount'))->toBe(1);
    $rows($base.'?state=upcoming', [$upcoming]);
    $rows($base.'?state=overdue', [$overdue]);
    $activePage = $rows($base.'/active', [$active]);
    expect(array_column($activePage->viewData('summaryCards'), 'value'))->toBe([1, 1, 1, 1]);
    $completedPage = $rows($base.'/completed', [$pending, $reviewed]);
    expect(array_column($completedPage->viewData('summaryCards'), 'value'))->toBe([2, 2, 1, 1]);
    $reviewsPage = $rows($base.'/reviews', [$pending]);
    expect(array_column($reviewsPage->viewData('summaryCards'), 'value'))->toBe([1, 1, 0, 1]);
    $rows($base.'/completed?search=Reviewed', [$reviewed]);
    $this->get($base.'?open_visit='.$active)->assertRedirectContains('/'.$active);
    $this->get($base.'?open_visit='.$pending)->assertRedirectContains('/'.$pending);
});

test('only the assigned visitor or the Owner can start a visit', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $tenant = (int) $fixture['tenant']->id;
    $ownerMember = (int) DB::table('memberships')->where('tenant_id', $tenant)->where('user_id', $fixture['user']->id)->value('id');
    $visitor = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $visitorMember = DB::table('memberships')->insertGetId([
        'public_id' => (string) Str::ulid(), 'tenant_id' => $tenant, 'user_id' => $visitor->id,
        'role' => 'site_visitor', 'status' => 'active',
    ]);
    [$lead, $task, $url] = workflowTestVisit($tenant, $visitorMember);
    $this->signIntoPanel($fixture['user']);
    $this->get('http://app.atelier.test/site-visits')->assertOk()->assertDontSee('data-visit-start', false);
    $this->get($url)->assertOk()->assertDontSee('data-visit-start', false);
    // The Owner may step in on any visit, but nobody starts it before the client confirmed.
    $this->postJson($url.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertUnprocessable();
    expect(DB::table('lead_tasks')->where('public_id', $task)->value('visit_started_at'))->toBeNull();
    expect(DB::table('lead_activity')->where('tenant_id', $tenant)->where('lead_id', $lead->id)->where('kind', 'visit.started')->count())->toBe(0);

    $this->signIntoPanel($visitor);
    $this->get($url)->assertOk()->assertSee('data-visit-confirm', false)->assertDontSee('data-visit-start', false);
    $this->postJson($url.'/workflow/confirm', [
        'confirm_status' => 'confirmed',
        'confirm_method' => 'call',
        'confirm_reason' => 'Client confirmed visit',
    ])->assertOk();
    $this->get($url)->assertOk()->assertSee('data-visit-start', false);
    $this->postJson($url.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
    $started = DB::table('lead_tasks')->where('public_id', $task)->value('visit_started_at');
    expect($started)->not->toBeNull();
    $this->signIntoPanel($fixture['user']);
    $this->postJson($url.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
    expect(DB::table('lead_tasks')->where('public_id', $task)->value('visit_started_at'))->toBe($started);
    expect((int) DB::table('lead_tasks')->where('public_id', $task)->value('assignee_id'))->toBe($visitorMember);

    DB::table('lead_tasks')->where('public_id', $task)->update(['assignee_id' => $ownerMember, 'visit_started_at' => null]);
    $this->get('http://app.atelier.test/site-visits')->assertOk()->assertSee('data-visit-start', false);
    $this->get($url)->assertOk()->assertSee('data-visit-start', false);
    $this->signIntoPanel($visitor);
    $this->postJson($url.'/workflow/start')->assertForbidden();
    $this->signIntoPanel($fixture['user']);
    $this->postJson($url.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
});

test('only owner and site visitor lead review by default and site visitors cannot be enabled as reviewers', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $tenant = (int) $fixture['tenant']->id;
    $admin = (int) DB::table('memberships')->where('tenant_id', $tenant)->where('user_id', $fixture['user']->id)->value('id');
    [$lead, $task, $url] = workflowTestVisit($tenant, $admin, 'Lead reviewer visit');
    $workflow = app(SiteVisitWorkflow::class);
    expect($workflow->settings()['reviewer_roles'])->toBe(['owner', 'site_visitor_lead'])
        ->and(array_key_exists('site_visitor', $workflow->roleChoices()))->toBeFalse();
    foreach (['owner', 'site_visitor_lead', 'manager', 'site_visitor'] as $role) {
        expect($workflow->canReview((object) ['role' => $role]))->toBe(in_array($role, ['owner', 'site_visitor_lead'], true));
    }
    $reviewer = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    DB::table('memberships')->insert([
        'public_id' => (string) Str::ulid(), 'tenant_id' => $tenant, 'user_id' => $reviewer->id,
        'role' => 'site_visitor_lead', 'status' => 'active',
    ]);
    $this->signIntoPanel($fixture['user']);
    $this->patchJson('http://app.atelier.test/site-visits/settings', [
        'revision' => DB::table('workspace_settings')->where('tenant_id', $tenant)->value('revision') ?? 0,
        'questions' => '', 'reviewer_roles' => ['owner', 'site_visitor'],
    ])->assertUnprocessable();
    $this->confirmVisit($url);
    $this->postJson($url.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
    $this->reachSite($url);
    $this->postJson($url.'/workflow/submit', ['boq_answer' => 'yes', 'gps_lat' => 25.4359, 'gps_lng' => 81.8464])->assertOk();
    $this->signIntoPanel($reviewer);
    $this->get('http://app.atelier.test/site-visits/reviews')->assertOk()->assertSee('Lead reviewer visit');
    $this->get($url.'?section=review')->assertOk()->assertSee('Approve visit')->assertDontSee('Start visit');
    $this->postJson($url.'/workflow/start')->assertForbidden();
    $this->postJson($url.'/workflow/review', ['decision' => 'approved'])->assertOk();
});

function workflowTestVisit(int $tenant, int $member, string $name = 'Workflow site'): array
{
    app(TenantContext::class)->set($tenant);
    $lead = app(LeadDirectory::class)->record(['name' => $name, 'phone' => '+9198'.random_int(10000000, 99999999), 'source' => 'manual'], (string) Str::uuid(), null);
    $task = (string) Str::ulid();
    DB::table('lead_tasks')->insert([
        'public_id' => $task, 'tenant_id' => $tenant, 'lead_id' => $lead->id, 'assignee_id' => $member,
        'kind' => 'site_visit', 'state' => 'open', 'starts_at' => now()->addDay(), 'location' => 'Interior site',
        'request_key' => hash('sha256', (string) Str::uuid()), 'request_fingerprint' => hash('sha256', (string) Str::uuid()),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return [$lead, $task, 'http://app.atelier.test/site-visits/'.$lead->public_id.'/'.$task];
}

test('visitor starts and submits an optional report once and schedules a separate future visit', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $tenant = (int) $fixture['tenant']->id;
    $member = (int) DB::table('memberships')->where('tenant_id', $tenant)->where('user_id', $fixture['user']->id)->value('id');
    DB::table('memberships')->where('id', $member)->update(['role' => 'site_visitor']);
    [$lead, $task, $url] = workflowTestVisit($tenant, $member);
    $this->signIntoPanel($fixture['user']);
    $this->postJson($url.'/workflow/submit')->assertUnprocessable();
    $this->confirmVisit($url);
    $this->postJson($url.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
    $started = DB::table('lead_tasks')->where('public_id', $task)->value('visit_started_at');
    $this->patchJson($url, ['starts_at' => now('Asia/Kolkata')->addDays(2)->format('Y-m-d\TH:i'), 'location' => 'Changed', 'state' => 'open'])->assertForbidden();
    $this->travel(1215)->seconds();
    $this->postJson($url.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
    expect(DB::table('lead_tasks')->where('public_id', $task)->value('visit_started_at'))->toBe($started);
    $this->reachSite($url);
    $this->postJson($url.'/workflow/submit', ['boq_answer' => 'yes', 'gps_lat' => 25.4359, 'gps_lng' => 81.8464])->assertOk();
    $saved = DB::table('lead_tasks')->where('public_id', $task)->first();
    expect($saved->state)->toBe('complete')->and($saved->visit_duration_seconds)->toBeGreaterThanOrEqual(1215)
        ->and($saved->visit_duration_seconds)->toBeLessThan(1220)->and($saved->visit_review_state)->toBe('pending');
    $this->travel(5)->minutes();
    $this->postJson($url.'/workflow/submit', ['boq_answer' => 'yes', 'remarks' => 'Should not overwrite'])->assertOk();
    expect(DB::table('lead_tasks')->where('public_id', $task)->value('visit_submitted_at'))->toBe($saved->visit_submitted_at);
    $this->postJson($url.'/folders', ['name' => 'Late folder'])->assertUnprocessable();
    $this->get($url.'?section=report')->assertOk()->assertSee('Pending review')->assertDontSee('Upload files');
    $payload = ['starts_at' => now('Asia/Kolkata')->addDay()->format('Y-m-d\TH:i'), 'request_key' => (string) Str::uuid()];
    $this->postJson($url.'/workflow/schedule', $payload)->assertForbidden();
    $scheduleAdmin = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant, 'user_id' => $scheduleAdmin->id, 'role' => 'owner', 'status' => 'active']);
    $this->signIntoPanel($scheduleAdmin);
    $this->postJson($url.'/workflow/schedule', $payload)->assertOk();
    $this->postJson($url.'/workflow/schedule', $payload)->assertOk();
    $next = DB::table('lead_tasks')->where('tenant_id', $tenant)->where('lead_id', $lead->id)->where('public_id', '<>', $task)->get();
    expect($next)->toHaveCount(1)->and($next[0]->visit_started_at)->toBeNull()->and((int) $next[0]->assignee_id)->toBe($member);
    $this->postJson($url.'/workflow/schedule', ['starts_at' => now('Asia/Kolkata')->subDay()->format('Y-m-d\TH:i'), 'request_key' => (string) Str::uuid()])->assertUnprocessable();
    $this->travelBack();
});

test('multiple configured reviewer roles can read submitted visits and unauthorized members cannot review', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $tenant = (int) $fixture['tenant']->id;
    $admin = (int) DB::table('memberships')->where('tenant_id', $tenant)->where('user_id', $fixture['user']->id)->value('id');
    [$lead, $task, $url] = workflowTestVisit($tenant, $admin, 'Reviewable site');
    $customId = DB::table('workspace_roles')->insertGetId([
        'tenant_id' => $tenant, 'public_id' => $customRef = (string) Str::ulid(), 'slug' => 'visit-reviewer',
        'name' => 'Visit reviewer', 'permissions' => '["site_visits.review"]', 'is_system' => false, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $users = [];
    foreach (['estimator', 'sales', 'custom'] as $role) {
        $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
        DB::table('memberships')->insert([
            'public_id' => (string) Str::ulid(), 'tenant_id' => $tenant, 'user_id' => $user->id,
            'role' => $role === 'custom' ? 'viewer' : $role, 'custom_role_id' => $role === 'custom' ? $customId : null, 'status' => 'active',
        ]);
        $users[$role] = $user;
    }
    $this->signIntoPanel($fixture['user']);
    $settings = 'http://app.atelier.test/site-visits/settings';
    $revision = fn (): int => (int) (DB::table('workspace_settings')->where('tenant_id', $tenant)->value('revision') ?? 0);
    $this->get($settings)->assertOk()->assertSee('Visit reviewer')->assertSee('Visit Review Access')->assertDontSee('name="questions"', false);
    // Only a custom role that holds the review permission can be added; a standard role such as Estimator cannot.
    $this->patchJson($settings, ['revision' => $revision(), 'reviewer_roles' => ['estimator', 'custom:'.$customRef]])->assertUnprocessable();
    $this->patchJson($settings, ['revision' => $revision(), 'reviewer_roles' => ['sales']])->assertUnprocessable();
    $this->patchJson($settings, ['revision' => $revision(), 'reviewer_roles' => ['custom:'.$customRef]])->assertOk();
    $this->signIntoPanel($users['estimator']);
    $this->get('http://app.atelier.test/site-visits')->assertForbidden();
    $this->postJson($url.'/workflow/start')->assertForbidden();
    $this->signIntoPanel($fixture['user']);
    $this->confirmVisit($url);
    $this->postJson($url.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
    $report = json_decode(DB::table('lead_tasks')->where('public_id', $task)->value('visit_report'), true);
    expect($report['questions'])->toBe([]);
    $this->reachSite($url);
    $this->postJson($url.'/workflow/submit', ['boq_answer' => 'yes', 'remarks' => 'Measured bedroom', 'gps_lat' => 25.4359, 'gps_lng' => 81.8464])->assertOk();
    foreach (['sales', 'estimator'] as $outsider) {
        $this->signIntoPanel($users[$outsider]);
        $this->get($url.'?section=review')->assertForbidden();
        $this->postJson($url.'/workflow/review', ['decision' => 'approved'])->assertForbidden();
    }
    $this->signIntoPanel($users['custom']);
    $this->get('http://app.atelier.test/site-visits/reviews')->assertOk()->assertSee('Reviewable site');
    $this->get($url.'?section=review')->assertOk()->assertSee('Measured bedroom')->assertSee('Approve visit');
    $this->postJson($url.'/workflow/review', ['decision' => 'needs_follow_up', 'remarks' => 'Check kitchen next'])->assertOk();
    expect(DB::table('lead_tasks')->where('public_id', $task)->value('visit_review_state'))->toBe('needs_follow_up');
    $this->postJson($url.'/workflow/review', ['decision' => 'approved'])->assertConflict();
    $this->patchJson('http://app.atelier.test/site-visits/settings', ['revision' => 1, 'reviewer_roles' => ['owner']])->assertForbidden();
    $other = $this->entitlementFixture();
    $this->signIntoPanel($other['user']);
    $this->postJson($url.'/workflow/start')->assertNotFound();
    $this->postJson($url.'/workflow/review', ['decision' => 'approved'])->assertNotFound();
});

test('site visit captures gps checkin and checkout coordinates with google maps verification links', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $tenant = (int) $fixture['tenant']->id;
    $member = (int) DB::table('memberships')->where('tenant_id', $tenant)->where('user_id', $fixture['user']->id)->value('id');
    [$lead, $task, $url] = workflowTestVisit($tenant, $member, 'GPS verified site');
    $this->signIntoPanel($fixture['user']);

    $this->confirmVisit($url);
    $this->postJson($url.'/workflow/start')->assertStatus(422);
    expect(DB::table('lead_tasks')->where('public_id', $task)->value('visit_started_at'))->toBeNull();

    $this->postJson($url.'/workflow/start', [
        'gps_lat' => 25.4358012,
        'gps_lng' => 81.8463110,
        'gps_accuracy' => 14,
    ])->assertOk();

    $report = json_decode((string) DB::table('lead_tasks')->where('public_id', $task)->value('visit_report'), true);
    expect($report['checkin_location']['lat'])->toBe(25.4358012)
        ->and($report['checkin_location']['lng'])->toBe(81.846311)
        ->and($report['checkin_location']['accuracy_m'])->toBe(14)
        ->and($report['checkin_location']['source'])->toBe('start');

    $this->postJson($url.'/workflow/checkin', [
        'gps_lat' => 25.4361234,
        'gps_lng' => 81.8469876,
        'gps_accuracy' => 9,
    ])->assertOk()->assertJsonPath('saved', true)->assertJsonPath('checkin.accuracy_m', 9);

    expect(DB::table('lead_activity')->where('tenant_id', $tenant)->where('lead_id', $lead->id)->where('kind', 'visit.checkin')->count())->toBe(1);

    $this->get($url)->assertOk()
        ->assertSee('GPS Location Proof')
        ->assertSee('25.436123, 81.846988')
        ->assertSee('https://www.google.com/maps?q=25.4361234%2C81.8469876', false)
        ->assertSee('Verify on Google Maps')
        ->assertSee('Compare vs Site');

    $this->reachSite($url);
    $this->postJson($url.'/workflow/submit', [
        'boq_answer' => 'yes',
        'remarks' => 'Should fail without GPS',
    ])->assertStatus(422);
    expect(DB::table('lead_tasks')->where('public_id', $task)->value('visit_submitted_at'))->toBeNull();

    $this->postJson($url.'/workflow/submit', [
        'boq_answer' => 'yes',
        'remarks' => 'Site verified',
        'gps_lat' => 25.4362000,
        'gps_lng' => 81.8471000,
        'gps_accuracy' => 12,
    ])->assertOk();

    $submittedReport = json_decode((string) DB::table('lead_tasks')->where('public_id', $task)->value('visit_report'), true);
    expect($submittedReport['checkout_location']['lat'])->toBe(25.4362)
        ->and($submittedReport['checkout_location']['lng'])->toBe(81.8471);

    $this->postJson($url.'/workflow/checkin', [
        'gps_lat' => 25.4400,
        'gps_lng' => 81.8500,
    ])->assertStatus(422);
});

test('site visit has a 30 minute grace window before becoming overdue', function () {
    $fixture = $this->entitlementFixture();
    $tenant = (int) $fixture['tenant']->id;
    $member = (int) DB::table('memberships')->where('tenant_id', $tenant)->where('user_id', $fixture['user']->id)->value('id');
    [, $withinGrace] = workflowTestVisit($tenant, $member, 'Within 30 min grace');
    [, $pastGrace] = workflowTestVisit($tenant, $member, 'Past 30 min grace');

    DB::table('lead_tasks')->where('public_id', $withinGrace)->update(['starts_at' => now('UTC')->subMinutes(15)]);
    DB::table('lead_tasks')->where('public_id', $pastGrace)->update(['starts_at' => now('UTC')->subMinutes(35)]);

    $this->signIntoPanel($fixture['user']);
    $todayRes = $this->get('http://app.atelier.test/site-visits?state=today')->assertOk();
    expect($todayRes->viewData('visits')->getCollection()->pluck('public_id')->all())->toContain($withinGrace)
        ->not->toContain($pastGrace);

    $overdueRes = $this->get('http://app.atelier.test/site-visits?state=overdue')->assertOk();
    expect($overdueRes->viewData('visits')->getCollection()->pluck('public_id')->all())->toContain($pastGrace)
        ->not->toContain($withinGrace);
});

test('site visit confirmation modal supports confirmed, reschedule, cancel and 3-stage gps flow (start, reached, submit)', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $tenant = (int) $fixture['tenant']->id;
    $member = (int) DB::table('memberships')->where('tenant_id', $tenant)->where('user_id', $fixture['user']->id)->value('id');
    [, $task, $url] = workflowTestVisit($tenant, $member, 'Confirmation & 3-stage GPS site');
    $this->signIntoPanel($fixture['user']);

    // 1. Before confirmation: Confirmation button shown, Start hidden
    $this->get($url)->assertOk()->assertSee('data-visit-confirm', false)->assertDontSee('data-visit-start', false);

    // 2. Confirm via WhatsApp -> unlocks Start visit
    $this->postJson($url.'/workflow/confirm', [
        'confirm_status' => 'confirmed',
        'confirm_method' => 'whatsapp',
        'confirm_reason' => 'Client confirmed visit',
    ])->assertOk()->assertJsonPath('confirmation.status', 'confirmed');

    // 3. Last-minute Reschedule still allowed after Confirmed (before Start)
    $nextSlot = now('Asia/Kolkata')->addDays(2)->setTime(14, 30)->format('Y-m-d\TH:i');
    $this->postJson($url.'/workflow/confirm', [
        'confirm_status' => 'reschedule',
        'confirm_method' => 'call',
        'confirm_reason' => 'Wanted to reschedule',
        'starts_at' => $nextSlot,
        'location' => 'Updated Sector 18 Plot',
    ])->assertOk()->assertJsonPath('confirmation.status', 'reschedule');
    expect((int) DB::table('lead_tasks')->where('public_id', $task)->value('reschedule_count'))->toBe(1);

    // 4. Re-confirm -> Start (GPS #1) -> Reached Site (GPS #2) -> Final Submit (GPS #3)
    $this->postJson($url.'/workflow/confirm', [
        'confirm_status' => 'confirmed',
        'confirm_method' => 'call',
        'confirm_reason' => 'Client confirmed visit',
    ])->assertOk();
    $this->postJson($url.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463, 'gps_accuracy' => 15])->assertOk();
    $this->get($url)->assertOk()->assertSee('data-visit-reach', false);
    $this->postJson($url.'/workflow/reach')->assertStatus(422);
    $this->postJson($url.'/workflow/reach', ['gps_lat' => 25.4411, 'gps_lng' => 81.8512, 'gps_accuracy' => 8])->assertOk();
    $this->postJson($url.'/workflow/submit', ['boq_answer' => 'yes', 'gps_lat' => 25.4413, 'gps_lng' => 81.8514, 'gps_accuracy' => 10])->assertOk();

    $report = json_decode((string) DB::table('lead_tasks')->where('public_id', $task)->value('visit_report'), true);
    expect($report['checkin_location']['lat'])->toBe(25.4358)
        ->and($report['reached_location']['lat'])->toBe(25.4411)
        ->and($report['checkout_location']['lat'])->toBe(25.4413);

    $this->get($url)->assertOk()
        ->assertSee('1. Start Visit GPS')
        ->assertSee('2. Reached Site GPS')
        ->assertSee('3. Final Submit GPS');

    // 5. Cancel via Confirmation modal cancels the visit cleanly
    [, $cancelTask, $cancelUrl] = workflowTestVisit($tenant, $member, 'Cancel via confirmation');
    $this->postJson($cancelUrl.'/workflow/confirm', [
        'confirm_status' => 'cancelled',
        'confirm_method' => 'call',
        'confirm_reason' => 'Other',
        'custom_reason' => 'Client postponed renovation indefinitely',
    ])->assertOk();
    expect(DB::table('lead_tasks')->where('public_id', $cancelTask)->value('state'))->toBe('cancelled');
});
