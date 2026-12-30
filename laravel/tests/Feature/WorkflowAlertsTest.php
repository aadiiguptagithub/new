<?php

// Phase 3 · the bell for the road from a new lead to the BOQ request.
// Every step is read from the seat of every member of the studio: who is told, and who must not be.
//   Visit desk (Site Visitor Lead; the Owner while nobody else runs it): visit to assign, visit to review,
//       visitor asked to hand over or moved the visit, visit cancelled.
//   Visitor: visit assigned, time changed, review result, cancelled by somebody else.
//   Lead handler: lead received, visit assigned / submitted (with the client's BOQ answer) / reviewed / cancelled.
//   Owner and Manager: lead without an owner.      BOQ team: new BOQ request.
// Nobody is told about a step they took themselves.

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadWork;
use App\Domain\Identity\Panel;
use App\Domain\Tenancy\Actions\AvailableMemberships;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\PanelNotifications;
use App\Support\WorkflowAlerts;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const ALERT_APP = 'http://app.atelier.test';
const ALERT_GPS = ['gps_lat' => 25.4359, 'gps_lng' => 81.8464];
const ALERT_PEOPLE = ['owner', 'mona', 'sara', 'sohan', 'lila', 'vik', 'vani', 'esha', 'vera'];

/**
 * A studio with one member of every role: owner, mona (Manager), sara + sohan (Sales), lila (Site Visitor Lead),
 * vik + vani (Site Visitor), esha (Estimator), vera (Viewer). Members named in $without are left out.
 *
 * @param  list<string>  $without
 * @return array<string, mixed>
 */
function alertStudio(TestCase $test, array $without = []): array
{
    $fixture = (fn () => $this->entitlementFixture())->call($test);
    $tenant = (int) $fixture['tenant']->id;
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['site_visit' => true, 'automation_level' => 'standard']);
    $ownerMember = DB::table('memberships')->where('tenant_id', $tenant)->where('user_id', $fixture['user']->id)->first(['id', 'public_id']);
    $studio = ['tenant' => $tenant, 'fixture' => $fixture,
        'owner' => (object) ['id' => $ownerMember->id, 'public_id' => $ownerMember->public_id, 'user' => $fixture['user']]];
    $roles = ['mona' => ['manager', 'Mona Manager'], 'sara' => ['sales', 'Sara Sales'], 'sohan' => ['sales', 'Sohan Sales'],
        'lila' => ['site_visitor_lead', 'Lila Lead'], 'vik' => ['site_visitor', 'Vik Visitor'], 'vani' => ['site_visitor', 'Vani Visitor'],
        'esha' => ['estimator', 'Esha Estimator'], 'vera' => ['viewer', 'Vera Viewer']];
    foreach (array_diff_key($roles, array_flip($without)) as $key => [$role, $name]) {
        $user = User::factory()->create(['name' => $name, 'password' => 'acceptance-test-passphrase']);
        $publicId = (string) Str::ulid();
        $id = DB::table('memberships')->insertGetId([
            'public_id' => $publicId, 'tenant_id' => $tenant, 'user_id' => $user->id, 'role' => $role,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $studio[$key] = (object) ['id' => $id, 'public_id' => $publicId, 'user' => $user];
    }
    $test->withCredentials();
    $test->withoutMiddleware(ThrottleRequests::class);

    return $studio;
}

/**
 * A lead for $handler ('nobody' leaves it without an owner). Unless $by names somebody else, the handler
 * typed it in themselves, so the lead itself is no news to anybody.
 */
function alertLead(array $studio, string $name, string $handler = 'sara', ?string $by = null, string $source = 'manual'): object
{
    app(TenantContext::class)->set($studio['tenant']);
    // 'website': nobody typed it in, it came through a form.
    $actor = $by === 'website' ? null : $studio[$by ?? ($handler === 'nobody' ? 'owner' : $handler)]->user->id;
    $lead = app(LeadDirectory::class)->record(
        ['name' => $name, 'source' => $by === 'website' && $source === 'manual' ? 'organic_website' : $source, 'phone' => '+9197'.random_int(10000000, 99999999)]
            + ($handler === 'nobody' ? [] : ['assignee_id' => $studio[$handler]->id]),
        'manual:'.Str::uuid(), $actor,
    );
    app(TenantContext::class)->clear();
    $lead->url = ALERT_APP.'/leads/'.DB::table('leads')->where('id', $lead->id)->value('url_reference');

    return $lead;
}

function alertAs(TestCase $test, array $studio, string $who): void
{
    (fn () => $this->signIntoPanel($studio[$who]->user))->call($test);
}

/** $as books a site visit for the lead from the lead page; it has no visitor yet. */
function alertBook(TestCase $test, array $studio, object $lead, string $as = 'sara', ?string $visitor = null): object
{
    if ($visitor === null) {
        alertAs($test, $studio, $as);
        $test->postJson(ALERT_APP.'/leads/'.$lead->public_id.'/tasks', [
            'kind' => 'site_visit', 'starts_at' => now('Asia/Kolkata')->addDay()->setTime(11, 0)->format('Y-m-d\TH:i'),
            'location' => 'Plot 12, Civil Lines', 'tz' => 'Asia/Kolkata', 'request_key' => (string) Str::uuid(),
        ])->assertSuccessful();
    } else {
        // Booked with its visitor in one go.
        app(TenantContext::class)->set($studio['tenant']);
        app(LeadWork::class)->schedule($lead->public_id, [
            'kind' => 'site_visit', 'starts_at' => now('Asia/Kolkata')->addDay()->setTime(11, 0)->utc()->toDateTimeString(), 'assignee' => $studio[$visitor]->public_id,
            'location' => 'Plot 12, Civil Lines', 'request_key' => (string) Str::uuid(),
        ], $studio[$as]->user->id);
        app(TenantContext::class)->clear();
    }
    $visit = DB::table('lead_tasks')->where('lead_id', $lead->id)->where('kind', 'site_visit')->orderByDesc('id')->firstOrFail();
    $visit->url = ALERT_APP.'/site-visits/'.$lead->public_id.'/'.$visit->public_id;

    return $visit;
}

function alertGive(TestCase $test, array $studio, object $visit, string $visitor, string $as = 'lila'): void
{
    alertAs($test, $studio, $as);
    $test->patchJson($visit->url, ['quick_assign' => 1, 'assignee' => $studio[$visitor]->public_id])->assertSuccessful();
}

function alertStep(TestCase $test, array $studio, object $visit, string $step, array $data, string $as): TestResponse
{
    alertAs($test, $studio, $as);

    return $test->postJson($visit->url.'/workflow/'.$step, $data);
}

/** A visit booked by Sara, given to Vik by Lila and taken up to Reached by Vik. */
function alertVisitOnSite(TestCase $test, array $studio, object $lead, string $giver = 'lila'): object
{
    $visit = alertBook($test, $studio, $lead);
    alertGive($test, $studio, $visit, 'vik', $giver);
    alertStep($test, $studio, $visit, 'confirm', ['confirm_status' => 'confirmed', 'confirm_method' => 'call'], 'vik')->assertOk();
    alertStep($test, $studio, $visit, 'start', ALERT_GPS, 'vik')->assertOk();
    alertStep($test, $studio, $visit, 'reach', ALERT_GPS, 'vik')->assertOk();

    return $visit;
}

/** A link without its host, so that it reads the same inside and outside a request. */
function alertPath(string $url): string
{
    return (string) preg_replace('#^https?://[^/]+#', '', $url);
}

/** @return array<string, array<string, mixed>> what the bell holds for this member, by title; links without host */
function alertsOf(array $studio, string $who, int $limit = 30): array
{
    $user = $studio[$who]->user;
    app(TenantContext::class)->set($studio['tenant']);
    $membership = app(AvailableMemberships::class)->query($user)->where('memberships.tenant_id', $studio['tenant'])->first();
    $items = $membership === null ? [] : app(WorkflowAlerts::class)->for($membership, $user->id, $limit);
    app(TenantContext::class)->clear();

    return array_column(array_map(fn (array $item): array => ['href' => alertPath($item['href'])] + $item, $items), null, 'title');
}

/**
 * Who reads what about one lead: member => titles. Members who read nothing are left out, so the
 * result names both the people who are told and, by their absence, everybody who is not.
 *
 * @return array<string, list<string>>
 */
function alertTitles(array $studio, object $lead): array
{
    $heard = [];
    foreach (ALERT_PEOPLE as $who) {
        $titles = isset($studio[$who]) ? array_values(array_filter(array_keys(alertsOf($studio, $who)), fn (string $title): bool => str_ends_with($title, ': '.$lead->name))) : [];
        sort($titles);
        if ($titles !== []) {
            $heard[$who] = $titles;
        }
    }

    return $heard;
}

// ---------------------------------------------------------------------------------------------------------------
// 1. A new visit waits at the visit desk
// ---------------------------------------------------------------------------------------------------------------

test('a visit booked without a visitor rings at the visit desk until it has a visitor', function (array $without, ?string $suspended, string $desk) {
    $studio = alertStudio($this, $without);
    if ($suspended !== null) {
        DB::table('memberships')->where('id', $studio[$suspended]->id)->update(['status' => 'suspended']);
        unset($studio[$suspended]);
    }
    $lead = alertLead($studio, 'Asha Desk');

    $visit = alertBook($this, $studio, $lead);

    expect(alertTitles($studio, $lead))->toEqual([$desk => ['New site visit to assign: Asha Desk']]);
    $line = alertsOf($studio, $desk)['New site visit to assign: Asha Desk'];
    expect($line['alert'])->toBeTrue()->and($line['tag'])->toBe('New site visit')
        ->and($line['meta'])->toContain('11:00 am')->toContain('Plot 12, Civil Lines')
        ->and($line['href'])->toBe(alertPath($visit->url));

    // Once somebody is on it, it no longer waits.
    alertGive($this, $studio, $visit, 'vik', $desk);
    expect(alertTitles($studio, $lead))->toEqual(['sara' => ['Site visit assigned to Vik Visitor: Asha Desk'], 'vik' => ['Site visit assigned to you: Asha Desk']]);
})->with([
    'a Site Visitor Lead runs the desk' => [[], null, 'lila'],
    'no Site Visitor Lead: the Owner runs it' => [['lila'], null, 'owner'],
    'the Site Visitor Lead is suspended: the Owner runs it' => [[], 'lila', 'owner'],
]);

// ---------------------------------------------------------------------------------------------------------------
// 2. A visit is assigned
// ---------------------------------------------------------------------------------------------------------------

test('assigning a visit tells its visitor and the lead handler, never whoever assigned it', function (string $handler, string $giver, array $expected) {
    $studio = alertStudio($this);
    $lead = alertLead($studio, 'Bina Assign', $handler);
    $visit = alertBook($this, $studio, $lead, $handler === 'nobody' ? 'owner' : $handler);

    alertGive($this, $studio, $visit, 'vik', $giver);

    expect(alertTitles($studio, $lead))->toEqual($expected);
    expect(alertsOf($studio, 'vik')['Site visit assigned to you: Bina Assign'])
        ->alert->toBeTrue()->tag->toBe('Site visit assigned')->href->toBe(alertPath($visit->url));
})->with([
    'Lila assigns, Sara handles the lead' => ['sara', 'lila', ['sara' => ['Site visit assigned to Vik Visitor: Bina Assign'], 'vik' => ['Site visit assigned to you: Bina Assign']]],
    'the Owner assigns, Sara handles the lead' => ['sara', 'owner', ['sara' => ['Site visit assigned to Vik Visitor: Bina Assign'], 'vik' => ['Site visit assigned to you: Bina Assign']]],
    'Lila assigns, the Manager handles the lead' => ['mona', 'lila', ['mona' => ['Site visit assigned to Vik Visitor: Bina Assign'], 'vik' => ['Site visit assigned to you: Bina Assign']]],
    'the Owner assigns on a lead the Owner handles' => ['owner', 'owner', ['vik' => ['Site visit assigned to you: Bina Assign']]],
    'Lila assigns on a lead the Owner handles' => ['owner', 'lila', ['owner' => ['Site visit assigned to Vik Visitor: Bina Assign'], 'vik' => ['Site visit assigned to you: Bina Assign']]],
]);

test('a visit booked together with its visitor, or moved to another visitor, follows whoever holds it now', function () {
    $studio = alertStudio($this);
    $lead = alertLead($studio, 'Chitra Move');

    $visit = alertBook($this, $studio, $lead, 'owner', 'vik');
    expect(alertTitles($studio, $lead))->toEqual(['sara' => ['Site visit assigned to Vik Visitor: Chitra Move'], 'vik' => ['Site visit assigned to you: Chitra Move']]);

    alertGive($this, $studio, $visit, 'vani', 'lila');
    expect(alertTitles($studio, $lead))->toEqual(['sara' => ['Site visit assigned to Vani Visitor: Chitra Move'], 'vani' => ['Site visit assigned to you: Chitra Move']]);
    // The Sales member opens the report on the lead page; the visitor opens the visit.
    expect(alertsOf($studio, 'sara')['Site visit assigned to Vani Visitor: Chitra Move']['href'])->toBe(alertPath($lead->url).'/site-visit?visit='.$visit->public_id)
        ->and(alertsOf($studio, 'vani')['Site visit assigned to you: Chitra Move']['href'])->toBe(alertPath($visit->url));
});

// ---------------------------------------------------------------------------------------------------------------
// 3. The time of a visit changes
// ---------------------------------------------------------------------------------------------------------------

test('a changed visit time tells the visitor once, with the new and the old time', function () {
    $studio = alertStudio($this);
    $lead = alertLead($studio, 'Divya Time');
    $visit = alertBook($this, $studio, $lead);
    alertGive($this, $studio, $visit, 'vik');
    $assigned = ['sara' => ['Site visit assigned to Vik Visitor: Divya Time'], 'vik' => ['Site visit assigned to you: Divya Time']];
    alertAs($this, $studio, 'lila');

    // Only the address changes: no news about the time.
    $this->patchJson($visit->url, ['starts_at' => now('Asia/Kolkata')->addDay()->setTime(11, 0)->format('Y-m-d\TH:i'), 'location' => 'Plot 14, Civil Lines', 'state' => 'open'])->assertSuccessful();
    expect(alertTitles($studio, $lead))->toEqual($assigned);

    // The time changes twice: one line, with the latest time.
    foreach ([[2, 15], [3, 16]] as [$days, $hour]) {
        $this->patchJson($visit->url, ['starts_at' => now('Asia/Kolkata')->addDays($days)->setTime($hour, 30)->format('Y-m-d\TH:i'), 'location' => 'Plot 14, Civil Lines', 'state' => 'open'])->assertSuccessful();
    }
    expect(alertTitles($studio, $lead))->toEqual(['sara' => $assigned['sara'], 'vik' => ['Site visit assigned to you: Divya Time', 'Site visit time changed: Divya Time']]);
    $line = alertsOf($studio, 'vik')['Site visit time changed: Divya Time'];
    expect($line['meta'])->toStartWith('Now '.now('Asia/Kolkata')->addDays(3)->format('d M').', 4:30 pm')
        ->toContain('(was '.now('Asia/Kolkata')->addDays(2)->format('d M').', 3:30 pm)')
        ->and($line['tag'])->toBe('Visit time changed');
});

test('the visitor moving the visit while confirming it tells the desk; the desk moving it tells the visitor', function (string $mover, bool $visitorTold, bool $deskTold) {
    $studio = alertStudio($this);
    $lead = alertLead($studio, 'Esha Shift');
    $visit = alertBook($this, $studio, $lead);
    alertGive($this, $studio, $visit, 'vik');

    alertStep($this, $studio, $visit, 'confirm', [
        'confirm_status' => 'reschedule', 'confirm_method' => 'call', 'confirm_reason' => 'Client busy / out of town',
        'starts_at' => now('Asia/Kolkata')->addDays(4)->setTime(12, 0)->format('Y-m-d\TH:i'),
    ], $mover)->assertOk();

    expect(alertTitles($studio, $lead))->toEqual([
        'sara' => ['Site visit assigned to Vik Visitor: Esha Shift'],
        'vik' => ['Site visit assigned to you: Esha Shift', ...($visitorTold ? ['Site visit time changed: Esha Shift'] : [])],
    ] + ($deskTold ? ['lila' => [$studio[$mover]->user->name.' moved the site visit: Esha Shift']] : []));
    if ($deskTold) {
        expect(alertsOf($studio, 'lila')[$studio[$mover]->user->name.' moved the site visit: Esha Shift'])
            ->tag->toBe('Visit moved')->meta->toContain('12:00 pm')->toContain('Client busy / out of town');
    }
})->with([
    'the visitor moves it: the desk is told' => ['vik', false, true],
    'the Site Visitor Lead moves it: the visitor is told' => ['lila', true, false],
    'the Owner moves it: the visitor and the desk are told' => ['owner', true, true],
]);

// ---------------------------------------------------------------------------------------------------------------
// 4. The visitor asks to hand the visit over
// ---------------------------------------------------------------------------------------------------------------

test('a hand-over request waits at the desk until it is answered', function (string $decision, array $after) {
    $studio = alertStudio($this);
    $lead = alertLead($studio, 'Farah Handover');
    $visit = alertBook($this, $studio, $lead);
    alertGive($this, $studio, $visit, 'vik');

    alertAs($this, $studio, 'vik');
    $this->postJson($visit->url.'/reassign-request', ['reason' => 'Down with fever', 'requested_assignee' => $studio['vani']->public_id])->assertSuccessful();

    $asked = alertTitles($studio, $lead);
    expect($asked['lila'])->toBe(['Vik Visitor asked to hand over the site visit: Farah Handover'])
        ->and($asked)->not->toHaveKey('owner')->not->toHaveKey('vani')
        ->and(alertsOf($studio, 'lila')['Vik Visitor asked to hand over the site visit: Farah Handover'])
        ->meta->toBe('Down with fever')->tag->toBe('Visit change asked')->alert->toBeTrue();

    alertAs($this, $studio, 'lila');
    $this->postJson($visit->url.'/reassign-review', ['decision' => $decision])->assertSuccessful();

    expect(alertTitles($studio, $lead))->toEqual($after);
})->with([
    'approved: the new visitor and the lead handler are told' => ['approve', ['sara' => ['Site visit assigned to Vani Visitor: Farah Handover'], 'vani' => ['Site visit assigned to you: Farah Handover']]],
    'declined: the visit stays as it was' => ['decline', ['sara' => ['Site visit assigned to Vik Visitor: Farah Handover'], 'vik' => ['Site visit assigned to you: Farah Handover']]],
]);

// ---------------------------------------------------------------------------------------------------------------
// 5. A visit is cancelled
// ---------------------------------------------------------------------------------------------------------------

test('a cancelled visit tells everyone on it except whoever cancelled it', function (string $by, array $expected) {
    $studio = alertStudio($this);
    $lead = alertLead($studio, 'Gauri Cancel');
    $visit = alertBook($this, $studio, $lead);
    alertGive($this, $studio, $visit, 'vik');

    alertStep($this, $studio, $visit, 'confirm', ['confirm_status' => 'cancelled', 'confirm_method' => 'call', 'confirm_reason' => 'Client cancelled / not interested'], $by)->assertOk();

    expect(alertTitles($studio, $lead))->toEqual(array_fill_keys($expected, ['Site visit cancelled: Gauri Cancel']));
    $line = alertsOf($studio, $expected[0])['Site visit cancelled: Gauri Cancel'];
    expect($line['meta'])->toBe('Client cancelled / not interested')->and($line['tag'])->toBe('Site visit cancelled')->and($line['alert'])->toBeTrue();
})->with([
    'the visitor cancels after the client said no' => ['vik', ['sara', 'lila']],
    'the Site Visitor Lead cancels' => ['lila', ['sara', 'vik']],
    'the Owner cancels' => ['owner', ['sara', 'lila', 'vik']],
]);

// ---------------------------------------------------------------------------------------------------------------
// 6. A visit is submitted
// ---------------------------------------------------------------------------------------------------------------

test('a submitted visit goes to the reviewer and the lead handler, who reads the client\'s BOQ answer once it is approved', function (array $answer, string $shown) {
    $studio = alertStudio($this);
    $lead = alertLead($studio, 'Hema Submit');
    $visit = alertVisitOnSite($this, $studio, $lead);

    alertStep($this, $studio, $visit, 'submit', ALERT_GPS + ['remarks' => 'Measured the kitchen'] + $answer, 'vik')->assertOk();

    expect(alertTitles($studio, $lead))->toEqual([
        'sara' => ['Site visit submitted: Hema Submit'],
        'lila' => ['Site visit submitted, review it: Hema Submit'],
    ]);
    expect(alertsOf($studio, 'sara')['Site visit submitted: Hema Submit'])->meta->toBe('By Vik Visitor')->tag->toBe('Site visit submitted')->alert->toBeTrue()
        ->and(alertsOf($studio, 'lila')['Site visit submitted, review it: Hema Submit'])->meta->toBe('By Vik Visitor')->tag->toBe('Visit to review');

    // After the review nothing waits at the desk any more.
    alertStep($this, $studio, $visit, 'review', ['decision' => 'approved'], 'lila')->assertOk();
    expect(alertTitles($studio, $lead))->not->toHaveKey('lila');
    expect(alertsOf($studio, 'sara')['Site visit submitted: Hema Submit'])->meta->toBe('By Vik Visitor · '.$shown);
})->with([
    'the client said yes' => [['boq_answer' => 'yes'], 'Client on the BOQ: Yes, make the BOQ'],
    'the client will tell later' => [['boq_answer' => 'later', 'boq_follow_up_at' => '2031-03-04T15:30'], 'Client on the BOQ: Will tell later · answer expected 04 Mar, 3:30 pm'],
    'the client said no' => [['boq_answer' => 'no', 'boq_reason' => 'Budget not ready'], 'Client on the BOQ: No BOQ needed · Budget not ready'],
]);

test('without a Site Visitor Lead the Owner is the reviewer who is told; an Owner who also handles the lead reads one line', function (string $handler, array $expected, string $ownerMeta) {
    $studio = alertStudio($this, ['lila']);
    $lead = alertLead($studio, 'Indu Owner', $handler);
    $visit = alertBook($this, $studio, $lead, $handler);
    alertGive($this, $studio, $visit, 'vik', 'owner');
    foreach ([['confirm', ['confirm_status' => 'confirmed', 'confirm_method' => 'call']], ['start', ALERT_GPS], ['reach', ALERT_GPS], ['submit', ALERT_GPS + ['boq_answer' => 'yes']]] as [$step, $data]) {
        alertStep($this, $studio, $visit, $step, $data, 'vik')->assertOk();
    }

    expect(alertTitles($studio, $lead))->toEqual($expected);
    expect(alertsOf($studio, 'owner')['Site visit submitted, review it: Indu Owner']['meta'])->toBe($ownerMeta);
})->with([
    'Sara handles the lead' => ['sara', ['owner' => ['Site visit submitted, review it: Indu Owner'], 'sara' => ['Site visit submitted: Indu Owner']], 'By Vik Visitor'],
    'the Owner handles the lead' => ['owner', ['owner' => ['Site visit submitted, review it: Indu Owner']], 'By Vik Visitor · Client on the BOQ: Yes, make the BOQ'],
]);

// ---------------------------------------------------------------------------------------------------------------
// 7. The review result
// ---------------------------------------------------------------------------------------------------------------

test('the review result goes to the visitor and the lead handler, not to the reviewer', function (string $decision, string $reviewer, string $forVisitor, string $forHandler) {
    $studio = alertStudio($this);
    $lead = alertLead($studio, 'Jaya Review');
    $visit = alertVisitOnSite($this, $studio, $lead);
    alertStep($this, $studio, $visit, 'submit', ALERT_GPS + ['boq_answer' => 'yes'], 'vik')->assertOk();

    alertStep($this, $studio, $visit, 'review', ['decision' => $decision, 'remarks' => 'Checked the measurements'], $reviewer)->assertOk();

    $heard = alertTitles($studio, $lead);
    expect($heard['vik'])->toContain($forVisitor.': Jaya Review')
        ->and($heard['sara'])->toContain($forHandler.': Jaya Review')
        ->and($heard)->not->toHaveKey('lila')->not->toHaveKey('owner')->not->toHaveKey('sohan')->not->toHaveKey('vani');
    expect(alertsOf($studio, 'vik')[$forVisitor.': Jaya Review'])->meta->toBe('Checked the measurements')->tag->toBe('Visit review')->alert->toBeTrue();
})->with([
    'approved by the Site Visitor Lead' => ['approved', 'lila', 'Your site visit was approved', 'Site visit approved'],
    'approved by the Owner' => ['approved', 'owner', 'Your site visit was approved', 'Site visit approved'],
    'follow-up asked by the Site Visitor Lead' => ['needs_follow_up', 'lila', 'Follow-up visit asked', 'Follow-up visit asked'],
    'follow-up asked by the Owner' => ['needs_follow_up', 'owner', 'Follow-up visit asked', 'Follow-up visit asked'],
]);

// ---------------------------------------------------------------------------------------------------------------
// 8. A lead is given to a member
// ---------------------------------------------------------------------------------------------------------------

test('a lead given to a member rings for that member only', function (string $case, array $expected, ?string $meta) {
    $studio = alertStudio($this);
    $lead = match ($case) {
        'the Owner types a lead in for Sara' => alertLead($studio, 'Kavya Lead', 'sara', 'owner'),
        'Sara types her own lead in' => alertLead($studio, 'Kavya Lead', 'sara', 'sara'),
        'a website lead is auto-distributed to Sara' => (function () use ($studio) {
            alertAs($this, $studio, 'owner');
            $this->post(ALERT_APP.'/lead-distribution/rules', ['name' => 'Everything to Sara', 'priority' => 10, 'method' => 'round_robin',
                'conditions' => [['field_key' => 'source', 'operator' => 'in', 'value' => 'facebook, instagram']],
                'targets' => [['member' => $studio['sara']->public_id, 'weight' => 100, 'is_active' => 1]]])->assertRedirect();

            return alertLead($studio, 'Kavya Lead', 'nobody', 'website', 'facebook');
        })(),
        'the Manager gives an ownerless lead to Sara', 'the Manager takes an ownerless lead herself', 'the lead moves on from Sara to Sohan' => (function () use ($studio, $case) {
            $lead = alertLead($studio, 'Kavya Lead', 'nobody');
            alertAs($this, $studio, 'mona');
            $to = $case === 'the Manager takes an ownerless lead herself' ? 'mona' : 'sara';
            $this->patchJson($lead->url.'/assign', ['assignee' => $studio[$to]->public_id])->assertSuccessful();
            if ($case === 'the lead moves on from Sara to Sohan') {
                alertAs($this, $studio, 'owner');
                $this->patchJson($lead->url.'/assign', ['assignee' => $studio['sohan']->public_id])->assertSuccessful();
            }

            return $lead;
        })(),
    };

    expect(alertTitles($studio, $lead))->toEqual($expected);
    if ($meta !== null) {
        $who = array_key_first($expected);
        expect(alertsOf($studio, $who)['New lead assigned to you: Kavya Lead'])->meta->toBe($meta)->tag->toBe('New lead')->alert->toBeTrue()->href->toBe(alertPath($lead->url));
    }
})->with([
    'the Owner types a lead in for Sara' => ['the Owner types a lead in for Sara', ['sara' => ['New lead assigned to you: Kavya Lead']], null],
    'Sara types her own lead in' => ['Sara types her own lead in', [], null],
    'a website lead is auto-distributed to Sara' => ['a website lead is auto-distributed to Sara', ['sara' => ['New lead assigned to you: Kavya Lead']], 'Assigned automatically'],
    'the Manager gives an ownerless lead to Sara' => ['the Manager gives an ownerless lead to Sara', ['sara' => ['New lead assigned to you: Kavya Lead']], 'Assigned by Mona Manager'],
    'the Manager takes an ownerless lead herself' => ['the Manager takes an ownerless lead herself', [], null],
    'the lead moves on from Sara to Sohan' => ['the lead moves on from Sara to Sohan', ['sohan' => ['New lead assigned to you: Kavya Lead']], null],
]);

test('a lead given away in "Status & assignment" on the lead page rings like the owner picker', function (string $from, string $to, string $by, int $status, array $expected, bool $oldLead = false) {
    $studio = alertStudio($this);
    $lead = alertLead($studio, 'Kavya Lead', $from);
    if ($oldLead) {
        // Typed in two months ago: only the hand-over itself is news.
        DB::table('lead_activity')->where('lead_id', $lead->id)->update(['created_at' => now()->subDays(60)]);
        DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDays(60)]);
    }
    $before = DB::table('leads')->where('id', $lead->id)->first(['revision', 'status_id', 'assignee_id']);
    alertAs($this, $studio, $by);
    $saved = $this->patchJson($lead->url, ['revision' => (int) $before->revision, 'assignee' => $to === 'nobody' ? '' : $studio[$to]->public_id,
        'status' => DB::table('lead_statuses')->where('id', $before->status_id)->value('public_id')])->assertStatus($status);

    $changes = $status === 200 && $from !== $to;
    $handler = $changes ? ($to === 'nobody' ? null : $studio[$to]->id) : $before->assignee_id;
    expect(DB::table('leads')->where('id', $lead->id)->value('assignee_id'))->toBe($handler);
    if ($status === 422) {
        $saved->assertJsonValidationErrors(['assignee' => 'Leads can only be given to the Owner, a Manager or a Sales co-worker.']);
    }
    // The timeline names the new handler once, and only when the handler really changed.
    $named = DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.assigned')->pluck('details')
        ->map(fn (string $details): string => json_decode($details, true)['assignee'])->all();
    expect($named)->toBe($changes ? [$to === 'nobody' ? 'Unassigned' : $studio[$to]->user->name] : []);

    expect(alertTitles($studio, $lead))->toEqual($expected);
    if (isset($expected[$to]) && $to !== $by) {
        expect(alertsOf($studio, $to)['New lead assigned to you: Kavya Lead'])->meta->toBe('Assigned by '.$studio[$by]->user->name)->tag->toBe('New lead')->href->toBe(alertPath($lead->url));
    }
})->with([
    'the Manager moves Sara\'s lead to Sohan' => ['sara', 'sohan', 'mona', 200, ['sohan' => ['New lead assigned to you: Kavya Lead']]],
    'the Owner moves Sara\'s lead to Sohan' => ['sara', 'sohan', 'owner', 200, ['sohan' => ['New lead assigned to you: Kavya Lead']]],
    'the Owner moves Sara\'s lead to the Manager' => ['sara', 'mona', 'owner', 200, ['mona' => ['New lead assigned to you: Kavya Lead']]],
    'the Manager moves Sara\'s lead to the Owner' => ['sara', 'owner', 'mona', 200, ['owner' => ['New lead assigned to you: Kavya Lead']]],
    'the Manager gives an ownerless lead to Sara' => ['nobody', 'sara', 'mona', 200, ['sara' => ['New lead assigned to you: Kavya Lead']]],
    'a lead typed in two months ago moves to Sohan' => ['sara', 'sohan', 'mona', 200, ['sohan' => ['New lead assigned to you: Kavya Lead']], true],
    'the Manager takes Sara\'s lead herself' => ['sara', 'mona', 'mona', 200, []],
    'the Manager saves the form without changing the handler' => ['sara', 'sara', 'mona', 200, []],
    'the Manager takes the handler away' => ['sara', 'nobody', 'mona', 200, ['owner' => ['Lead has no owner: Kavya Lead'], 'mona' => ['Lead has no owner: Kavya Lead']]],
    'not to the Site Visitor Lead' => ['sara', 'lila', 'mona', 422, []],
    'not to a Site Visitor' => ['sara', 'vik', 'owner', 422, []],
    'not to a BOQ Maker' => ['sara', 'esha', 'mona', 422, []],
    'not to a Viewer' => ['sara', 'vera', 'owner', 422, []],
    'Sales cannot give her own lead away' => ['sara', 'sohan', 'sara', 403, []],
    'Sales cannot take a colleague\'s lead' => ['sohan', 'sara', 'sara', 403, []],
]);

// ---------------------------------------------------------------------------------------------------------------
// 9. A lead has no owner
// ---------------------------------------------------------------------------------------------------------------

test('a lead without an owner rings for whoever gives out leads, until it has an owner or is closed', function (string $by, array $told, string $ending) {
    $studio = alertStudio($this);
    $lead = alertLead($studio, 'Lata Ownerless', 'nobody', $by);

    expect(alertTitles($studio, $lead))->toEqual(array_fill_keys($told, ['Lead has no owner: Lata Ownerless']));
    expect(alertsOf($studio, 'mona')['Lead has no owner: Lata Ownerless'])->tag->toBe('Lead without owner')->alert->toBeTrue()->href->toBe(alertPath($lead->url))->meta->toBe('Assign it to a team member');

    match ($ending) {
        'assigned' => (function () use ($studio, $lead) {
            alertAs($this, $studio, 'owner');
            $this->patchJson($lead->url.'/assign', ['assignee' => $studio['sohan']->public_id])->assertSuccessful();
        })(),
        'archived' => DB::table('leads')->where('id', $lead->id)->update(['archived_at' => now()]),
        'lost' => DB::table('leads')->where('id', $lead->id)->update([
            'status_id' => DB::table('lead_statuses')->where('tenant_id', $studio['tenant'])->where('stage', 'closed')->orderBy('id')->value('id'),
        ]),
    };

    expect(array_diff_key(alertTitles($studio, $lead), ['sohan' => true]))->toBe([]);
})->with([
    'a website lead, then assigned' => ['website', ['owner', 'mona'], 'assigned'],
    'a website lead, then archived' => ['website', ['owner', 'mona'], 'archived'],
    'a website lead, then marked lost' => ['website', ['owner', 'mona'], 'lost'],
    'typed in by the Owner without an owner: only the Manager is told' => ['owner', ['mona'], 'assigned'],
]);

test('the bell keeps a running count of leads without an owner for Owner and Manager only', function () {
    $studio = alertStudio($this);
    $total = function (string $who) use ($studio): ?string {
        $user = $studio[$who]->user;
        $membership = app(AvailableMemberships::class)->query($user)->where('memberships.tenant_id', $studio['tenant'])->first();
        request()->attributes->remove('workspace_ownerless_leads_count');
        request()->attributes->remove('topbar_notifications');
        $items = app(PanelNotifications::class)->items(Panel::Workspace, $user, $membership, false);

        return collect($items)->firstWhere('tag', 'Leads without owner')['title'] ?? null;
    };
    expect($total('owner'))->toBeNull();

    alertLead($studio, 'Count One', 'nobody', 'website');
    expect($total('owner'))->toBe('1 lead has no owner')->and($total('mona'))->toBe('1 lead has no owner');

    alertLead($studio, 'Count Two', 'nobody', 'owner');
    $archived = alertLead($studio, 'Count Archived', 'nobody', 'website');
    DB::table('leads')->where('id', $archived->id)->update(['archived_at' => now()]);
    alertLead($studio, 'Count Owned', 'sara');
    expect($total('owner'))->toBe('2 leads have no owner')->and($total('mona'))->toBe('2 leads have no owner');
    foreach (['sara', 'lila', 'vik', 'esha', 'vera'] as $who) {
        expect($total($who))->toBeNull();
    }
});

// ---------------------------------------------------------------------------------------------------------------
// 10. A BOQ request arrives
// ---------------------------------------------------------------------------------------------------------------

// The BOQ desk assigns the Maker, so the request rings there: the Manager here, and the Owner only while nobody
// else runs the desk. An Estimator hears nothing until the BOQ is given to them (see BoqFlowAlertsTest).
test('a BOQ request rings at the BOQ desk, not for its sender, and stops when it is cancelled', function (string $sender, string $handler, array $told) {
    $studio = alertStudio($this);
    $lead = alertLead($studio, 'Mira Request', $handler);
    alertAs($this, $studio, $sender);

    $this->postJson($lead->url.'/boq-request', ['confirmed_via' => 'call', 'remark' => 'Client said go ahead'])->assertOk();

    expect(alertTitles($studio, $lead))->toEqual(array_fill_keys($told, ['New BOQ request: Mira Request']));
    foreach ($told as $who) {
        expect(alertsOf($studio, $who)['New BOQ request: Mira Request'])
            ->meta->toBe('Sent by '.$studio[$sender]->user->name.' · client confirmed: call · give it to a BOQ Maker')
            ->tag->toBe('BOQ request')->alert->toBeTrue()->href->toBe('/boqs'.alertPath($lead->url));
    }

    $this->postJson($lead->url.'/boq-request/cancel', ['reason' => 'Client put it on hold'])->assertOk();
    expect(alertTitles($studio, $lead))->toBe([]);
})->with([
    'sent by the Sales member' => ['sara', 'sara', ['mona']],
    'sent by the Owner' => ['owner', 'sara', ['mona']],
    'sent by the Manager, who runs the desk herself' => ['mona', 'mona', []],
]);

test('a BOQ request rings for the Owner while nobody else runs the BOQ desk', function () {
    $studio = alertStudio($this);
    DB::table('memberships')->where('id', $studio['mona']->id)->update(['status' => 'suspended']);
    $lead = alertLead($studio, 'Mira Request', 'sara');
    alertAs($this, $studio, 'sara');
    $this->postJson($lead->url.'/boq-request', ['confirmed_via' => 'call', 'remark' => 'Client said go ahead'])->assertOk();

    expect(alertTitles($studio, $lead))->toEqual(['owner' => ['New BOQ request: Mira Request']]);
});

// ---------------------------------------------------------------------------------------------------------------
// 11. Limits: other studios, old events, archived leads, how long the bell rings
// ---------------------------------------------------------------------------------------------------------------

test('nothing crosses over to another studio', function () {
    $studio = alertStudio($this);
    $other = alertStudio($this);
    $lead = alertLead($studio, 'Nisha Border', 'sara', 'owner');
    $visit = alertBook($this, $studio, $lead);
    alertGive($this, $studio, $visit, 'vik');
    alertAs($this, $studio, 'sara');
    $this->postJson($lead->url.'/boq-request', ['confirmed_via' => 'call', 'remark' => 'x'])->assertStatus(422);
    alertLead($studio, 'Nisha Ownerless', 'nobody', 'website');

    expect(alertTitles($studio, $lead))->not->toBe([]);
    foreach (ALERT_PEOPLE as $who) {
        expect(alertsOf($other, $who))->toBe([]);
    }
});

test('an event rings for two hours, stays for seven days and then goes', function (int $ageMinutes, ?bool $rings) {
    $studio = alertStudio($this);
    $lead = alertLead($studio, 'Oviya Age', 'sara', 'owner');
    $visit = alertBook($this, $studio, $lead);
    alertGive($this, $studio, $visit, 'vik');
    $then = now()->subMinutes($ageMinutes);
    DB::table('lead_activity')->where('lead_id', $lead->id)->update(['created_at' => $then]);

    $forVisitor = alertsOf($studio, 'vik')['Site visit assigned to you: Oviya Age'] ?? null;
    $forHandler = alertsOf($studio, 'sara')['New lead assigned to you: Oviya Age'] ?? null;

    if ($rings === null) {
        expect($forVisitor)->toBeNull()->and($forHandler)->toBeNull();

        return;
    }
    expect($forVisitor['alert'])->toBe($rings)->and($forHandler['alert'])->toBe($rings)
        ->and($forVisitor['time'])->toBe(CarbonImmutable::parse($then)->setTimezone('Asia/Kolkata')->format('d M, g:i a'));
})->with([
    'just now' => [1, true],
    'an hour ago' => [60, true],
    'just under two hours ago' => [118, true],
    'just over two hours ago' => [122, false],
    'yesterday' => [60 * 26, false],
    'six days ago' => [60 * 24 * 6, false],
    'eight days ago' => [60 * 24 * 8, null],
]);

test('an archived lead is silent', function () {
    $studio = alertStudio($this);
    $lead = alertLead($studio, 'Priya Archive', 'sara', 'owner');
    $visit = alertBook($this, $studio, $lead);
    alertGive($this, $studio, $visit, 'vik');
    expect(alertTitles($studio, $lead))->toHaveKeys(['sara', 'vik']);

    DB::table('leads')->where('id', $lead->id)->update(['archived_at' => now()]);

    expect(alertTitles($studio, $lead))->toBe([]);
});

test('the bell holds the newest lines first and no more than asked', function () {
    $studio = alertStudio($this);
    foreach (range(1, 7) as $n) {
        $lead = alertLead($studio, 'Queue '.$n, 'nobody', 'website');
        DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subMinutes(70 - $n * 10)]);
    }
    $titles = array_keys(alertsOf($studio, 'mona', 3));

    // Leads without an owner are capped at the five newest; the bell then keeps the three newest of those.
    expect($titles)->toBe(['Lead has no owner: Queue 7', 'Lead has no owner: Queue 6', 'Lead has no owner: Queue 5'])
        ->and(alertsOf($studio, 'mona'))->toHaveCount(5);
});

// ---------------------------------------------------------------------------------------------------------------
// 12. On the screen: the bell and the notifications page
// ---------------------------------------------------------------------------------------------------------------

test('the bell and the notifications page show each member their own lines', function () {
    $studio = alertStudio($this);
    $lead = alertLead($studio, 'Rhea Screen', 'sara', 'owner');
    $visit = alertBook($this, $studio, $lead);
    alertGive($this, $studio, $visit, 'vik');
    $bell = function (string $who) use ($studio): string {
        alertAs($this, $studio, $who);

        return (string) $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])->get(ALERT_APP.'/notifications/feed')->assertOk()->json('html');
    };

    expect($bell('sara'))->toContain('New lead assigned to you: Rhea Screen')->toContain('Site visit assigned to Vik Visitor: Rhea Screen')->not->toContain('Site visit assigned to you')
        ->and($bell('vik'))->toContain('Site visit assigned to you: Rhea Screen')->toContain(e($visit->url))->not->toContain('New lead assigned')
        ->and($bell('sohan'))->not->toContain('Rhea Screen')
        ->and($bell('esha'))->not->toContain('Rhea Screen');

    alertAs($this, $studio, 'vik');
    $this->get(ALERT_APP.'/notifications')->assertOk()->assertSee('Leads, site visits & BOQ requests')
        ->assertSee('Site visit assigned to you: Rhea Screen')->assertSee('href="'.$visit->url.'"', false)->assertDontSee('New lead assigned');
    alertAs($this, $studio, 'sara');
    $this->get(ALERT_APP.'/notifications')->assertOk()->assertSee('New lead assigned to you: Rhea Screen')->assertSee('Site visit assigned to Vik Visitor: Rhea Screen');
    alertAs($this, $studio, 'vera');
    $this->get(ALERT_APP.'/notifications')->assertOk()->assertSee('Nothing new')->assertDontSee('Rhea Screen');
});

test('a Site Visitor is told when their own visit is about to start, and is sent to the visit', function (int $startsInMinutes, bool $shown) {
    $studio = alertStudio($this);
    $lead = alertLead($studio, 'Sana Soon');
    $visit = alertBook($this, $studio, $lead);
    alertGive($this, $studio, $visit, 'vik');
    DB::table('lead_tasks')->where('id', $visit->id)->update(['starts_at' => now()->addMinutes($startsInMinutes)]);
    $events = function (string $who) use ($studio): array {
        alertAs($this, $studio, $who);
        preg_match('/data-notify-items="([^"]*)"/', (string) $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])->get(ALERT_APP.'/notifications/feed')->assertOk()->json('html'), $found);

        return array_column(json_decode(html_entity_decode($found[1] ?? '[]', ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR), null, 'title');
    };

    $mine = $events('vik');
    expect(isset($mine['Site visit: Sana Soon']))->toBe($shown);
    if ($shown) {
        expect($mine['Site visit: Sana Soon']['href'])->toBe($visit->url)->and($mine['Site visit: Sana Soon']['meta'])->toBe('Plot 12, Civil Lines');
    }
    // The other visitor and the desk get no "starts soon" line for a visit that is not theirs.
    expect($events('vani'))->not->toHaveKey('Site visit: Sana Soon')->and($events('lila'))->not->toHaveKey('Site visit: Sana Soon');
})->with([
    'starts in 20 minutes' => [20, true],
    'started 10 minutes ago' => [-10, true],
    'starts in 45 minutes' => [45, false],
    'starts tomorrow' => [60 * 24, false],
]);
