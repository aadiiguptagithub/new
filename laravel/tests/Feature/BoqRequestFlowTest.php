<?php

// Phase 2 · from the site visit to the BOQ request.
//  1. At Final Submit the visitor records the client's answer about the BOQ: yes, later (with a date) or no (with a reason).
//  2. "Later" becomes a follow-up for whoever handles the lead, or for the Owner when nobody does.
//  3. The lead's handler sends the BOQ request: after an approved visit, or without a visit on their word that the
//     client confirmed by call or WhatsApp. The call drawer sends it too. It can be cancelled, with a reason, until a BOQ exists.
//  4. The BOQ team reads the request and the visit report on the lead's BOQ page.
// Every rule is checked with several cases; the expected result of each case is written out in its dataset.

use App\Domain\Boq\BoqTemplateService;
use App\Domain\Crm\BoqRequests;
use App\Domain\Crm\BoqRequestState;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadJourney;
use App\Domain\Crm\LeadWork;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\ConversionFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\VisitSteps;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class, VisitSteps::class);

const BOQ_FLOW_APP = 'http://app.atelier.test';
const BOQ_FLOW_GPS = ['gps_lat' => 25.4359, 'gps_lng' => 81.8464];

/**
 * A studio with site visits in its plan and one member of every role.
 * owner, sara + sohan (Sales), mona (Manager), vik (Site Visitor), lila (Site Visitor Lead), esha (Estimator), vera (Viewer).
 *
 * @return array<string, mixed>
 */
function boqFlowStudio(TestCase $test): array
{
    $fixture = (fn () => $this->entitlementFixture())->call($test);
    $tenant = (int) $fixture['tenant']->id;
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['site_visit' => true, 'storage_limit_bytes' => 10485760]);
    $member = function (string $role, string $name) use ($tenant): object {
        $user = User::factory()->create(['name' => $name, 'password' => 'acceptance-test-passphrase']);
        $publicId = (string) Str::ulid();
        $id = DB::table('memberships')->insertGetId([
            'public_id' => $publicId, 'tenant_id' => $tenant, 'user_id' => $user->id, 'role' => $role,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return (object) ['id' => $id, 'public_id' => $publicId, 'user' => $user];
    };
    $ownerMember = DB::table('memberships')->where('tenant_id', $tenant)->where('user_id', $fixture['user']->id)->first(['id', 'public_id']);
    $test->withCredentials();
    $test->withoutMiddleware(ThrottleRequests::class);

    return [
        'tenant' => $tenant, 'fixture' => $fixture,
        'owner' => (object) ['id' => $ownerMember->id, 'public_id' => $ownerMember->public_id, 'user' => $fixture['user']],
        'sara' => $member('sales', 'Sara Sales'), 'sohan' => $member('sales', 'Sohan Sales'), 'mona' => $member('manager', 'Mona Manager'),
        'vik' => $member('site_visitor', 'Vik Visitor'), 'lila' => $member('site_visitor_lead', 'Lila Lead'),
        'esha' => $member('estimator', 'Esha Estimator'), 'vera' => $member('viewer', 'Vera Viewer'),
    ];
}

/** A lead handled by Sara, unless another handler is named ('nobody' leaves it without one). */
function boqFlowLead(array $studio, string $name, string $handler = 'sara'): object
{
    app(TenantContext::class)->set($studio['tenant']);
    $lead = app(LeadDirectory::class)->record(
        ['name' => $name, 'source' => 'manual', 'phone' => '+9198'.random_int(10000000, 99999999)] + ($handler === 'nobody' ? [] : ['assignee_id' => $studio[$handler]->id]),
        'manual:'.Str::uuid(), $studio['owner']->user->id,
    );
    app(TenantContext::class)->clear();
    if ($handler === 'nobody') {
        DB::table('leads')->where('id', $lead->id)->update(['assignee_id' => null]);
    }
    $lead->url_reference = DB::table('leads')->where('id', $lead->id)->value('url_reference');
    $lead->url = BOQ_FLOW_APP.'/leads/'.$lead->url_reference;

    return $lead;
}

/** Books a visit for Vik. */
function boqFlowVisit(array $studio, object $lead, array $fields = []): object
{
    app(TenantContext::class)->set($studio['tenant']);
    $visit = app(LeadWork::class)->schedule($lead->public_id, $fields + [
        'kind' => 'site_visit', 'starts_at' => now()->addDay()->toDateTimeString(), 'assignee' => $studio['vik']->public_id,
        'location' => 'Flat 4B, Civil Lines', 'notes' => 'Measure the kitchen', 'request_key' => (string) Str::uuid(),
    ], $studio['owner']->user->id);
    app(TenantContext::class)->clear();
    $visit->url = BOQ_FLOW_APP.'/site-visits/'.$lead->public_id.'/'.$visit->public_id;

    return $visit;
}

function boqFlowAs(TestCase $test, array $studio, string $who): void
{
    (fn () => $this->signIntoPanel($studio[$who]->user))->call($test);
}

/** Gives the lead's BOQ to a BOQ Maker: a Maker opens only the leads given to them. */
function boqFlowGive(array $studio, object $lead, string $maker = 'esha'): void
{
    Desk::hand($studio['tenant'], (int) $lead->id, (int) $studio[$maker]->user->id);
}

/** Vik confirms with the client, starts the visit and marks Reached: everything Final Submit needs. */
function boqFlowReach(TestCase $test, array $studio, object $visit): void
{
    boqFlowAs($test, $studio, 'vik');
    (fn () => $this->confirmVisit($visit->url))->call($test);
    $test->postJson($visit->url.'/workflow/start', BOQ_FLOW_GPS)->assertOk();
    (fn () => $this->reachSite($visit->url))->call($test);
}

/** Vik's Final Submit with the given BOQ answer (still signed in as Vik). */
function boqFlowSubmit(TestCase $test, object $visit, array $answer, string $remarks = 'Client wants a parallel kitchen'): TestResponse
{
    return $test->postJson($visit->url.'/workflow/submit', BOQ_FLOW_GPS + ['remarks' => $remarks] + $answer);
}

function boqFlowReview(TestCase $test, array $studio, object $visit, string $decision): void
{
    boqFlowAs($test, $studio, 'owner');
    $test->postJson($visit->url.'/workflow/review', ['decision' => $decision])->assertOk();
}

/** A visit done by Vik with the given answer and, unless $review is null, reviewed by the Owner. */
function boqFlowDoneVisit(TestCase $test, array $studio, object $lead, array $answer = ['boq_answer' => 'yes'], ?string $review = 'approved'): object
{
    $visit = boqFlowVisit($studio, $lead);
    boqFlowReach($test, $studio, $visit);
    boqFlowSubmit($test, $visit, $answer)->assertOk();
    if ($review !== null) {
        boqFlowReview($test, $studio, $visit, $review);
    }

    return $visit;
}

function boqFlowLater(int $days = 2, string $time = '11:30'): string
{
    return CarbonImmutable::now('Asia/Kolkata')->addDays($days)->format('Y-m-d').'T'.$time;
}

function boqFlowDecision(object $visit): ?array
{
    $report = json_decode((string) DB::table('lead_tasks')->where('public_id', $visit->public_id)->value('visit_report'), true);

    return $report['boq_decision'] ?? null;
}

function boqFlowState(array $studio, object $lead): BoqRequestState
{
    app(TenantContext::class)->set($studio['tenant']);
    $state = app(BoqRequests::class)->stateOf(app(LeadDirectory::class)->find($lead->public_id));
    app(TenantContext::class)->clear();

    return $state;
}

function boqFlowRequests(object $lead): Collection
{
    return DB::table('lead_boq_requests')->where('lead_id', $lead->id)->orderBy('id')->get();
}

function boqFlowListed(object $lead): bool
{
    return DB::table('leads')->where('id', $lead->id)->value('boq_transferred_at') !== null;
}

/** The lead's page inside the BOQ module. */
function boqFlowBoqUrl(object $lead): string
{
    return BOQ_FLOW_APP.'/boqs/leads/'.basename($lead->url);
}

/** The BOQ card of the lead page, as text without tags; empty when the page has none. */
function boqFlowCard(TestResponse $page): string
{
    return preg_match('/<section class="card lead-detail-card ld-pro-card lead-boq-request".*?<\/section>/s', (string) $page->getContent(), $found) === 1
        ? trim((string) preg_replace('/\s+/', ' ', html_entity_decode((string) preg_replace('/<[^>]+>/', ' ', $found[0])))) : '';
}

/** Puts the lead into the situation named by the case. Returns the last visit booked, if any. */
function boqFlowSituation(TestCase $test, array $studio, object $lead, string $case): ?object
{
    $lost = fn () => DB::table('leads')->where('id', $lead->id)->update([
        'status_id' => DB::table('lead_statuses')->where('tenant_id', $studio['tenant'])->where('stage', 'closed')->orderBy('id')->value('id'),
    ]);

    return match ($case) {
        'no visit' => null,
        'no visit required' => (function () use ($test, $studio, $lead) {
            boqFlowAs($test, $studio, 'sara');
            $test->post(BOQ_FLOW_APP.'/leads/'.$lead->public_id.'/no-site-visit')->assertRedirect();

            return null;
        })(),
        'visit scheduled' => boqFlowVisit($studio, $lead),
        'visit started' => (function () use ($test, $studio, $lead) {
            $visit = boqFlowVisit($studio, $lead);
            boqFlowReach($test, $studio, $visit);

            return $visit;
        })(),
        'waiting for review' => boqFlowDoneVisit($test, $studio, $lead, ['boq_answer' => 'yes'], null),
        'follow-up visit asked' => boqFlowDoneVisit($test, $studio, $lead, ['boq_answer' => 'yes'], 'needs_follow_up'),
        'approved, client said yes' => boqFlowDoneVisit($test, $studio, $lead),
        'approved, client will tell later' => boqFlowDoneVisit($test, $studio, $lead, ['boq_answer' => 'later', 'boq_follow_up_at' => boqFlowLater()]),
        'approved, client said no' => boqFlowDoneVisit($test, $studio, $lead, ['boq_answer' => 'no', 'boq_reason' => 'Budget not ready']),
        'visit cancelled' => (function () use ($test, $studio, $lead) {
            $visit = boqFlowVisit($studio, $lead);
            boqFlowAs($test, $studio, 'vik');
            $test->postJson($visit->url.'/workflow/confirm', ['confirm_status' => 'cancelled', 'confirm_method' => 'call', 'confirm_reason' => 'Client cancelled / not interested'])->assertOk();

            return $visit;
        })(),
        'approved, then a new visit booked' => (function () use ($test, $studio, $lead) {
            boqFlowDoneVisit($test, $studio, $lead);

            return boqFlowVisit($studio, $lead);
        })(),
        'approved, then a new visit cancelled' => (function () use ($test, $studio, $lead) {
            boqFlowDoneVisit($test, $studio, $lead);
            $visit = boqFlowVisit($studio, $lead);
            boqFlowAs($test, $studio, 'owner');
            $test->postJson($visit->url.'/workflow/confirm', ['confirm_status' => 'cancelled', 'confirm_method' => 'call', 'confirm_reason' => 'Other', 'custom_reason' => 'Not needed'])->assertOk();

            return $visit;
        })(),
        'archived lead' => (function () use ($lead) {
            DB::table('leads')->where('id', $lead->id)->update(['archived_at' => now()]);

            return null;
        })(),
        'lost lead' => (function () use ($lost) {
            $lost();

            return null;
        })(),
        'already in the BOQ Builder list' => (function () use ($lead) {
            DB::table('leads')->where('id', $lead->id)->update(['boq_transferred_at' => now()]);

            return null;
        })(),
    };
}

afterEach(function () {
    foreach (DB::table('lead_task_attachments')->where('original_name', 'like', 'boq-flow%')->pluck('stored_path') as $path) {
        @unlink(storage_path('app/private/'.$path));
    }
});

// ---------------------------------------------------------------------------------------------------------------
// 1. The visitor's answer at Final Submit
// ---------------------------------------------------------------------------------------------------------------

test('Final Submit is refused until the client\'s BOQ answer is complete', function (array $answer, string $field) {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Answer needed');
    $visit = boqFlowVisit($studio, $lead);
    boqFlowReach($this, $studio, $visit);

    boqFlowSubmit($this, $visit, $answer)->assertStatus(422)->assertJsonValidationErrors([$field]);

    expect(DB::table('lead_tasks')->where('public_id', $visit->public_id)->value('visit_submitted_at'))->toBeNull()
        ->and(DB::table('lead_tasks')->where('lead_id', $lead->id)->where('kind', 'follow_up')->count())->toBe(0)
        ->and(boqFlowDecision($visit))->toBeNull();
    // The same visit goes through once the answer is given properly.
    boqFlowSubmit($this, $visit, ['boq_answer' => 'yes'])->assertOk();
})->with([
    'nothing chosen' => [[], 'boq_answer'],
    'empty answer' => [['boq_answer' => ''], 'boq_answer'],
    'an answer that is not offered' => [['boq_answer' => 'maybe'], 'boq_answer'],
    'later without a date' => [['boq_answer' => 'later'], 'boq_follow_up_at'],
    'later with an empty date' => [['boq_answer' => 'later', 'boq_follow_up_at' => ''], 'boq_follow_up_at'],
    'later with a date that has passed' => [['boq_answer' => 'later', 'boq_follow_up_at' => '2026-01-05T11:00'], 'boq_follow_up_at'],
    'later with a date in the wrong shape' => [['boq_answer' => 'later', 'boq_follow_up_at' => '30-12-2026 11:00'], 'boq_follow_up_at'],
    'no without a reason' => [['boq_answer' => 'no'], 'boq_reason'],
    'no with a blank reason' => [['boq_answer' => 'no', 'boq_reason' => '   '], 'boq_reason'],
    'no with a reason that is too long' => [['boq_answer' => 'no', 'boq_reason' => str_repeat('x', 501)], 'boq_reason'],
]);

test('each BOQ answer is saved on the visit report with who recorded it', function (array $answer, string $expected, ?string $reason, bool $hasDate) {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Answer saved');
    $visit = boqFlowVisit($studio, $lead);
    boqFlowReach($this, $studio, $visit);

    boqFlowSubmit($this, $visit, $answer)->assertOk();

    $decision = boqFlowDecision($visit);
    expect($decision['answer'])->toBe($expected)
        ->and($decision['reason'])->toBe($reason)
        ->and($decision['follow_up_at'] !== null)->toBe($hasDate)
        ->and($decision['recorded_by'])->toBe('Vik Visitor')
        ->and($decision['recorded_by_id'])->toBe($studio['vik']->user->id);
    $submitted = json_decode((string) DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'visit.submitted')->value('details'), true);
    expect($submitted['boq_answer'])->toBe($expected);
})->with([
    'yes' => [['boq_answer' => 'yes'], 'yes', null, false],
    'yes, with fields of the other answers sent along' => [['boq_answer' => 'yes', 'boq_reason' => 'ignored', 'boq_follow_up_at' => '2030-01-01T10:00'], 'yes', null, false],
    'no with a reason' => [['boq_answer' => 'no', 'boq_reason' => 'Only wanted measurements'], 'no', 'Only wanted measurements', false],
    'later with a date' => [['boq_answer' => 'later', 'boq_follow_up_at' => '2030-01-01T10:00'], 'later', null, true],
    'later with a reason sent along' => [['boq_answer' => 'later', 'boq_follow_up_at' => '2030-01-01T10:00', 'boq_reason' => 'ignored'], 'later', null, true],
]);

test('"Will tell later" makes one follow-up on the chosen date for whoever handles the lead, with the visit remark', function (string $handler, string $expected) {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Later follow-up', in_array($handler, ['suspended'], true) ? 'sara' : $handler);
    if ($handler === 'suspended') {
        DB::table('memberships')->where('id', $studio['sara']->id)->update(['status' => 'suspended']);
    }
    $visit = boqFlowVisit($studio, $lead);
    boqFlowReach($this, $studio, $visit);
    $when = boqFlowLater(3, '16:15');

    boqFlowSubmit($this, $visit, ['boq_answer' => 'later', 'boq_follow_up_at' => $when], 'Wants to ask the family first')->assertOk();
    // A second Final Submit changes nothing.
    boqFlowSubmit($this, $visit, ['boq_answer' => 'later', 'boq_follow_up_at' => boqFlowLater(9)])->assertOk();

    $followUps = DB::table('lead_tasks')->where('lead_id', $lead->id)->where('kind', 'follow_up')->get();
    expect($followUps)->toHaveCount(1);
    $followUp = $followUps->first();
    expect((int) $followUp->assignee_id)->toBe((int) $studio[$expected]->id)
        ->and($followUp->state)->toBe('open')
        ->and($followUp->title)->toBe('BOQ decision · after site visit')
        ->and(CarbonImmutable::parse($followUp->starts_at, 'UTC')->setTimezone('Asia/Kolkata')->format('Y-m-d\TH:i'))->toBe($when)
        ->and($followUp->notes)->toContain('decide on the BOQ later')->toContain('Wants to ask the family first')
        ->and(DB::table('leads')->where('id', $lead->id)->value('callback_at'))->toBe($followUp->starts_at)
        ->and(boqFlowDecision($visit)['follow_up_for'])->toBe($studio[$expected]->user->name);
})->with([
    'a Sales member handles the lead' => ['sara', 'sara'],
    'a Manager handles the lead' => ['mona', 'mona'],
    'the Owner handles the lead' => ['owner', 'owner'],
    'nobody handles the lead: the Owner gets it' => ['nobody', 'owner'],
    'the handler is suspended: the Owner gets it' => ['suspended', 'owner'],
]);

test('"Yes" and "No" make no follow-up', function (array $answer) {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'No follow-up');
    $visit = boqFlowVisit($studio, $lead);
    boqFlowReach($this, $studio, $visit);

    boqFlowSubmit($this, $visit, $answer)->assertOk();

    expect(DB::table('lead_tasks')->where('lead_id', $lead->id)->where('kind', 'follow_up')->count())->toBe(0)
        ->and(boqFlowDecision($visit))->not->toHaveKey('follow_up_for');
})->with([
    'yes' => [['boq_answer' => 'yes']],
    'no' => [['boq_answer' => 'no', 'boq_reason' => 'Shifting to another city']],
]);

test('a lead that takes no new work still lets the visit be submitted; "later" is saved without a follow-up', function (string $case) {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Closed meanwhile');
    $visit = boqFlowVisit($studio, $lead);
    boqFlowReach($this, $studio, $visit);
    boqFlowSituation($this, $studio, $lead, $case);
    boqFlowAs($this, $studio, 'vik');

    boqFlowSubmit($this, $visit, ['boq_answer' => 'later', 'boq_follow_up_at' => boqFlowLater()])->assertOk();

    expect(DB::table('lead_tasks')->where('public_id', $visit->public_id)->value('visit_submitted_at'))->not->toBeNull()
        ->and(DB::table('lead_tasks')->where('lead_id', $lead->id)->where('kind', 'follow_up')->count())->toBe(0)
        ->and(boqFlowDecision($visit))->toMatchArray(['answer' => 'later', 'follow_up_for' => null]);
})->with(['archived lead', 'lost lead']);

test('the visit page asks the question; the submitted report shows the answer to the visitor, the reviewer and the lead\'s handler', function (array $answer, array $shown) {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Answer shown');
    $visit = boqFlowVisit($studio, $lead);
    boqFlowReach($this, $studio, $visit);
    $this->get($visit->url)->assertOk()->assertSee('Does the client want the BOQ?')
        ->assertSee('name="boq_answer" value="yes"', false)->assertSee('name="boq_answer" value="later"', false)->assertSee('name="boq_answer" value="no"', false)
        ->assertSee('name="boq_follow_up_at"', false)->assertSee('name="boq_reason"', false);

    boqFlowSubmit($this, $visit, $answer)->assertOk();

    // The lead's handler reads the report, and the answer in it, only once the visit is approved.
    boqFlowAs($this, $studio, 'sara');
    $this->get($lead->url.'/site-visit')->assertOk()->assertSee('Site visit report not ready')->assertDontSee('data-visit-boq-answer', false);
    boqFlowReview($this, $studio, $visit, 'approved');

    foreach (['vik' => $visit->url, 'owner' => $visit->url, 'sara' => $lead->url.'/site-visit'] as $who => $address) {
        boqFlowAs($this, $studio, $who);
        $page = $this->get($address)->assertOk()->assertSee('data-visit-boq-answer="'.$answer['boq_answer'].'"', false)->assertDontSee('name="boq_answer"', false);
        foreach ($shown as $text) {
            $page->assertSee($text);
        }
    }
})->with([
    'yes' => [['boq_answer' => 'yes'], ['Yes, make the BOQ']],
    'later' => [['boq_answer' => 'later', 'boq_follow_up_at' => '2030-03-04T15:30'], ['Will tell later', 'answer expected 04 Mar 2030, 3:30 pm IST', 'follow-up with Sara Sales']],
    'no' => [['boq_answer' => 'no', 'boq_reason' => 'Budget not ready'], ['No BOQ needed', 'Budget not ready']],
]);

test('a visit submitted before the question existed shows "Not recorded"', function () {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Older visit');
    $visit = boqFlowDoneVisit($this, $studio, $lead);
    $report = json_decode((string) DB::table('lead_tasks')->where('public_id', $visit->public_id)->value('visit_report'), true);
    unset($report['boq_decision']);
    DB::table('lead_tasks')->where('public_id', $visit->public_id)->update(['visit_report' => json_encode($report)]);

    boqFlowAs($this, $studio, 'sara');
    $this->get($lead->url.'/site-visit')->assertOk()->assertSee('data-visit-boq-answer="none"', false)->assertSee('Not recorded');
    // With no "yes" on record the handler has to say how the client confirmed.
    expect(boqFlowState($studio, $lead))->blocker->toBeNull()->needsConfirmation->toBeTrue()->visitAnswer->toBeNull();
});

// ---------------------------------------------------------------------------------------------------------------
// 2. When the BOQ request can be sent
// ---------------------------------------------------------------------------------------------------------------

test('the BOQ request opens only when no visit is pending', function (string $case, ?string $blocker, bool $needsConfirmation) {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Gate '.$case);
    boqFlowSituation($this, $studio, $lead, $case);

    $state = boqFlowState($studio, $lead);
    expect($state->needsConfirmation)->toBe($needsConfirmation);
    $blocker === null ? expect($state->blocker)->toBeNull() : expect($state->blocker)->toContain($blocker);

    // The lead page says the same thing: the form, or the reason there is none.
    boqFlowAs($this, $studio, 'owner');
    $page = $this->get($lead->url)->assertOk();
    $card = boqFlowCard($page);
    if ($blocker === null) {
        expect($card)->toContain('Turn BOQ on')->toContain('BOQ is off')->toContain($needsConfirmation ? 'How did the client confirm?' : 'The visit is approved and the client said yes on site');
        $page->assertSee('data-boq-request="ready"', false)->assertSee('data-boq-on="false"', false);
    } elseif ($case === 'already in the BOQ Builder list') {
        // Listed earlier without a note of the client's yes: the card shows BOQ as on, with nothing left to turn on.
        expect($card)->toContain('BOQ is on')->toContain('put in the BOQ Builder list earlier')->not->toContain('Turn BOQ on');
        $page->assertSee('data-boq-on="true"', false);
    } else {
        expect($card)->toContain($blocker)->toContain('BOQ is off')->not->toContain('Turn BOQ on');
        $page->assertSee('data-boq-request="waiting"', false)->assertSee('data-boq-on="false"', false);
    }

    // And the request itself is accepted or refused accordingly, even when sent straight to the address.
    $sent = $this->postJson($lead->url.'/boq-request', ['confirmed_via' => 'call', 'remark' => 'Confirmed on call']);
    if ($blocker === null) {
        $sent->assertOk();
        expect(boqFlowRequests($lead))->toHaveCount(1)->and(boqFlowListed($lead))->toBeTrue();
    } else {
        $sent->assertStatus(422)->assertJsonValidationErrors(['boq_request']);
        expect(boqFlowRequests($lead))->toHaveCount(0)->and(boqFlowListed($lead))->toBe($case === 'already in the BOQ Builder list');
    }
})->with([
    'no visit' => ['no visit', null, true],
    'no visit required' => ['no visit required', null, true],
    'visit scheduled' => ['visit scheduled', 'A site visit is open for this lead', true],
    'visit started' => ['visit started', 'A site visit is open for this lead', true],
    'waiting for review' => ['waiting for review', 'waiting for review', true],
    'follow-up visit asked' => ['follow-up visit asked', 'The reviewer asked for a follow-up visit', true],
    'approved, client said yes' => ['approved, client said yes', null, false],
    'approved, client will tell later' => ['approved, client will tell later', null, true],
    'approved, client said no' => ['approved, client said no', null, true],
    'visit cancelled' => ['visit cancelled', null, true],
    'approved, then a new visit booked' => ['approved, then a new visit booked', 'A site visit is open for this lead', true],
    'approved, then a new visit cancelled' => ['approved, then a new visit cancelled', null, false],
    'archived lead' => ['archived lead', 'Restore this archived lead', true],
    'lost lead' => ['lost lead', 'Reopen this closed lead', true],
    'already in the BOQ Builder list' => ['already in the BOQ Builder list', 'already in the BOQ Builder list', true],
]);

test('a converted lead takes no BOQ request', function () {
    $studio = boqFlowStudio($this);
    $state = ConversionFixture::make($studio['fixture']);
    boqFlowAs($this, $studio, 'owner');
    $this->postJson(BOQ_FLOW_APP.'/api/v1/quotations/'.$state['quote'].'/conversion', $state['input'])->assertCreated();
    DB::table('leads')->where('id', $state['lead']->id)->update(['boq_transferred_at' => null]);

    expect(boqFlowState($studio, $state['lead'])->blocker)->toContain('already converted');
});

// ---------------------------------------------------------------------------------------------------------------
// 3. Sending the request
// ---------------------------------------------------------------------------------------------------------------

test('without a "yes" on an approved visit the sender must say how the client confirmed and what they said', function (string $case, array $input, ?string $field) {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Confirmation '.$case);
    boqFlowSituation($this, $studio, $lead, $case);
    boqFlowAs($this, $studio, 'sara');

    $sent = $this->postJson($lead->url.'/boq-request', $input);

    if ($field !== null) {
        $sent->assertStatus(422)->assertJsonValidationErrors([$field]);
        expect(boqFlowRequests($lead))->toHaveCount(0)->and(boqFlowListed($lead))->toBeFalse();

        return;
    }
    $sent->assertOk();
    $request = boqFlowRequests($lead)->sole();
    expect($request->confirmed_via)->toBe($input['confirmed_via'])->and($request->remark)->toBe(trim($input['remark']))
        ->and($request->source)->toBe('lead_page')->and($request->state)->toBe('open')
        ->and((int) $request->requested_by)->toBe($studio['sara']->user->id);
})->with(function () {
    $inputs = [
        'nothing filled' => [[], 'confirmed_via'],
        'only a remark' => [['remark' => 'Client said go ahead'], 'confirmed_via'],
        'only the way' => [['confirmed_via' => 'call'], 'remark'],
        'a blank remark' => [['confirmed_via' => 'whatsapp', 'remark' => '   '], 'remark'],
        'a way that is not offered' => [['confirmed_via' => 'email', 'remark' => 'Client said go ahead'], 'confirmed_via'],
        'the visit as the way, which only an approved yes gives' => [['confirmed_via' => 'site_visit', 'remark' => 'Client said go ahead'], 'confirmed_via'],
        'call with a remark' => [['confirmed_via' => 'call', 'remark' => 'Confirmed on call: make the BOQ'], null],
        'WhatsApp with a remark' => [['confirmed_via' => 'whatsapp', 'remark' => ' Sent a thumbs up on WhatsApp '], null],
    ];
    foreach (['no visit', 'no visit required', 'approved, client said no', 'approved, client will tell later', 'visit cancelled'] as $case) {
        foreach ($inputs as $name => [$input, $field]) {
            yield $case.' · '.$name => [$case, $input, $field];
        }
    }
});

test('after an approved visit where the client said yes, the request goes without further proof', function (array $input, string $via, ?string $remark) {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Approved yes');
    $visit = boqFlowDoneVisit($this, $studio, $lead);
    boqFlowAs($this, $studio, 'sara');

    $this->postJson($lead->url.'/boq-request', $input)->assertOk();

    $request = boqFlowRequests($lead)->sole();
    expect($request->confirmed_via)->toBe($via)->and($request->remark)->toBe($remark)
        ->and((int) $request->task_id)->toBe((int) DB::table('lead_tasks')->where('public_id', $visit->public_id)->value('id'))
        ->and(boqFlowListed($lead))->toBeTrue();
})->with([
    'nothing filled' => [[], 'site_visit', null],
    'a note only' => [['remark' => 'Wants it by Friday'], 'site_visit', 'Wants it by Friday'],
    'confirmed again on call' => [['confirmed_via' => 'call', 'remark' => 'Repeated it on call'], 'call', 'Repeated it on call'],
    'confirmed again on WhatsApp' => [['confirmed_via' => 'whatsapp'], 'whatsapp', null],
]);

test('a sent request lists the lead for the BOQ team, shows on the lead page and cannot be sent twice', function () {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Sent Once');
    boqFlowAs($this, $studio, 'esha');
    $this->get(BOQ_FLOW_APP.'/boqs')->assertOk()->assertDontSee('Sent Once');

    boqFlowAs($this, $studio, 'sara');
    $this->post($lead->url.'/boq-request', ['confirmed_via' => 'whatsapp', 'remark' => 'Client wrote: please start the BOQ', 'tab' => 'overview'])
        ->assertRedirect($lead->url);
    $page = $this->get($lead->url)->assertOk()->assertSee('data-boq-request="open"', false)
        ->assertSee('data-boq-on="true"', false)->assertSee('BOQ is on. The BOQ team has this lead now.');
    expect(boqFlowCard($page))->toContain('Marked by Sara Sales')->toContain('Client confirmed WhatsApp')->toContain('Client wrote: please start the BOQ')
        ->toContain('BOQ is on')->toContain('Turn BOQ off')->not->toContain('Turn BOQ on');
    $page->assertSee('BOQ turned on');

    // Sending again changes nothing: one request, and the answer says why.
    $this->postJson($lead->url.'/boq-request', ['confirmed_via' => 'call', 'remark' => 'Again'])->assertStatus(422)->assertJsonValidationErrors(['boq_request']);
    expect(boqFlowRequests($lead))->toHaveCount(1)
        ->and(DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.boq_requested')->count())->toBe(1);

    // The request reaches whoever runs the BOQ desk; a BOQ Maker sees the lead once it is given to them.
    foreach (['mona' => true, 'owner' => true, 'vera' => true, 'esha' => false] as $who => $listed) {
        boqFlowAs($this, $studio, $who);
        $list = $this->get(BOQ_FLOW_APP.'/boqs')->assertOk();
        $listed ? $list->assertSee('Sent Once') : $list->assertDontSee('Sent Once');
    }
    boqFlowGive($studio, $lead);
    $this->get(BOQ_FLOW_APP.'/boqs')->assertOk()->assertSee('Sent Once');
    boqFlowAs($this, $studio, 'owner');
    expect(boqFlowCard($this->get($lead->url.'/commercial')->assertOk()))->toContain('Marked by Sara Sales');
    $this->get(BOQ_FLOW_APP.'/activity-log?category=lead')->assertOk()->assertSee('BOQ turned on');
});

test('only a member who works the lead can send or cancel its BOQ request', function (string $who, int $status) {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Who may send');
    boqFlowAs($this, $studio, $who);

    $this->postJson($lead->url.'/boq-request', ['confirmed_via' => 'call', 'remark' => 'Confirmed on call'])->assertStatus($status);
    expect(boqFlowRequests($lead))->toHaveCount($status === 200 ? 1 : 0);

    // Cancelling follows the same rule, on a request the Owner sent.
    $other = boqFlowLead($studio, 'Who may cancel');
    boqFlowAs($this, $studio, 'owner');
    $this->postJson($other->url.'/boq-request', ['confirmed_via' => 'call', 'remark' => 'Confirmed on call'])->assertOk();
    boqFlowAs($this, $studio, $who);
    $this->postJson($other->url.'/boq-request/cancel', ['reason' => 'Client changed their mind'])->assertStatus($status);
    expect(boqFlowRequests($other)->sole()->state)->toBe($status === 200 ? 'cancelled' : 'open');
})->with([
    'the Owner' => ['owner', 200],
    'a Manager' => ['mona', 200],
    'the Sales member who handles the lead' => ['sara', 200],
    'another Sales member' => ['sohan', 403],
    'an Estimator' => ['esha', 403],
    'a Site Visitor' => ['vik', 403],
    'a Site Visitor Lead' => ['lila', 403],
    'a Viewer' => ['vera', 403],
]);

test('a member of another studio cannot reach the request at all', function () {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Other studio');
    $stranger = boqFlowStudio($this);
    boqFlowAs($this, $stranger, 'owner');

    $this->postJson($lead->url.'/boq-request', ['confirmed_via' => 'call', 'remark' => 'Confirmed on call'])->assertNotFound();
    $this->postJson($lead->url.'/boq-request/cancel', ['reason' => 'x'])->assertNotFound();
    $this->postJson($lead->url.'/boq-request', ['confirmed_via' => 'call', 'remark' => 'x', 'tenant_id' => $studio['tenant']])->assertStatus(422);
    expect(boqFlowRequests($lead))->toHaveCount(0);
});

// ---------------------------------------------------------------------------------------------------------------
// 4. Cancelling the request
// ---------------------------------------------------------------------------------------------------------------

test('cancelling needs a reason', function (array $input) {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Reason needed');
    boqFlowAs($this, $studio, 'sara');
    $this->postJson($lead->url.'/boq-request', ['confirmed_via' => 'call', 'remark' => 'Confirmed on call'])->assertOk();

    $this->postJson($lead->url.'/boq-request/cancel', $input)->assertStatus(422)->assertJsonValidationErrors(['reason']);

    expect(boqFlowRequests($lead)->sole()->state)->toBe('open')->and(boqFlowListed($lead))->toBeTrue();
})->with([
    'nothing sent' => [[]],
    'an empty reason' => [['reason' => '']],
    'only spaces' => [['reason' => '    ']],
    'a reason that is too long' => [['reason' => str_repeat('x', 501)]],
]);

test('a cancelled request keeps its reason, takes the lead off the BOQ list and lets a new request be sent', function () {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Cancel And Resend');
    boqFlowAs($this, $studio, 'sara');
    $this->postJson($lead->url.'/boq-request', ['confirmed_via' => 'call', 'remark' => 'First yes'])->assertOk();

    $this->post($lead->url.'/boq-request/cancel', ['reason' => 'Client put the project on hold', 'tab' => 'overview'])->assertRedirect($lead->url);
    $this->get($lead->url)->assertOk()->assertSee('BOQ is off. The lead is out of the BOQ Builder list.');

    $first = boqFlowRequests($lead)->sole();
    expect($first->state)->toBe('cancelled')->and($first->cancel_reason)->toBe('Client put the project on hold')
        ->and((int) $first->cancelled_by)->toBe($studio['sara']->user->id)->and($first->cancelled_at)->not->toBeNull()
        ->and(boqFlowListed($lead))->toBeFalse()
        ->and(DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.boq_cancelled')->count())->toBe(1);
    $page = $this->get($lead->url)->assertOk()->assertSee('data-boq-request="ready"', false);
    expect(boqFlowCard($page))->toContain('BOQ was last turned off by Sara Sales')->toContain('Client put the project on hold')->toContain('Turn BOQ on');
    boqFlowAs($this, $studio, 'esha');
    $this->get(BOQ_FLOW_APP.'/boqs')->assertOk()->assertDontSee('Cancel And Resend');

    // Nothing is open now, so a second cancel is refused; a new request starts a new entry.
    boqFlowAs($this, $studio, 'sara');
    $this->postJson($lead->url.'/boq-request/cancel', ['reason' => 'Again'])->assertStatus(422)->assertJsonValidationErrors(['boq_request']);
    $this->postJson($lead->url.'/boq-request', ['confirmed_via' => 'whatsapp', 'remark' => 'Back on'])->assertOk();
    expect(boqFlowRequests($lead)->pluck('state')->all())->toBe(['cancelled', 'open'])->and(boqFlowListed($lead))->toBeTrue();
    expect(boqFlowCard($this->get($lead->url)->assertOk()))->toContain('Back on')->not->toContain('BOQ was last turned off');
});

test('once a BOQ has been made, BOQ can no longer be turned off', function () {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'BOQ made');
    boqFlowAs($this, $studio, 'sara');
    $this->postJson($lead->url.'/boq-request', ['confirmed_via' => 'call', 'remark' => 'Confirmed on call'])->assertOk();
    app(TenantContext::class)->set($studio['tenant']);
    app(BoqTemplateService::class)->mutate('create', ['name' => 'Lead BOQ', 'kind' => 'scope', 'type' => 'project', 'lead' => $lead->public_id, 'request_key' => (string) Str::uuid()]);
    app(TenantContext::class)->clear();

    $this->postJson($lead->url.'/boq-request/cancel', ['reason' => 'Too late'])->assertStatus(422)->assertJsonValidationErrors(['boq_request']);

    expect(boqFlowRequests($lead)->sole()->state)->toBe('open')->and(boqFlowListed($lead))->toBeTrue();
    expect(boqFlowCard($this->get($lead->url)->assertOk()))->toContain('BOQ can no longer be turned off')->not->toContain('Turn BOQ off');
});

test('the old switch is gone: its address only turns BOQ off, and stays in step with the card', function () {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Switch');
    boqFlowAs($this, $studio, 'owner');
    // The switch is not on the page, and its address refuses to turn BOQ on, for the Owner too.
    $this->get($lead->url.'/commercial')->assertOk()->assertDontSee('Show in BOQ Builder');
    $this->postJson($lead->url.'/boq-transfer', ['transferred' => 1])->assertStatus(422)->assertJsonValidationErrors(['transferred']);
    expect(boqFlowRequests($lead))->toHaveCount(0)->and(boqFlowListed($lead))->toBeFalse();

    // A lead listed in the old way (no note of the client's yes) shows as BOQ on, and is turned off while it has no BOQ.
    DB::table('leads')->where('id', $lead->id)->update(['boq_transferred_at' => now()]);
    expect(boqFlowCard($this->get($lead->url)->assertOk()))->toContain('BOQ is on')->toContain('put in the BOQ Builder list earlier')->toContain('Turn BOQ off');
    $this->post($lead->url.'/boq-transfer', ['transferred' => 0])->assertRedirect();
    expect(boqFlowListed($lead))->toBeFalse();

    // BOQ turned on through the card: taking the lead off the list by the old address closes the open request too.
    $this->postJson($lead->url.'/boq-request', ['confirmed_via' => 'call', 'remark' => 'Confirmed on call'])->assertOk();
    $this->post($lead->url.'/boq-transfer', ['transferred' => 0])->assertRedirect();
    $request = boqFlowRequests($lead)->sole();
    expect($request->state)->toBe('cancelled')->and($request->cancel_reason)->toBe('Removed from the BOQ Builder list.')->and(boqFlowListed($lead))->toBeFalse();

    // Sales has no use of that address at all.
    boqFlowAs($this, $studio, 'sara');
    $this->post($lead->url.'/boq-transfer', ['transferred' => 1])->assertForbidden();
    $this->post($lead->url.'/boq-transfer', ['transferred' => 0])->assertForbidden();
});

// ---------------------------------------------------------------------------------------------------------------
// 5. The call drawer: "Client confirmed the BOQ"
// ---------------------------------------------------------------------------------------------------------------

/** Saves a call from the drawer for the lead, as whoever is signed in. */
function boqFlowCall(TestCase $test, object $lead, array $fields): TestResponse
{
    return $test->postJson(BOQ_FLOW_APP.'/leads/'.$lead->public_id.'/call-outcome', $fields + [
        'form' => 'call-outcome', 'connection' => 'Connected', 'disposition' => 'Interested', 'notes' => 'Client said: make my BOQ and quotation',
        'follow_up_preset' => 'none', 'request_key' => (string) Str::uuid(),
    ]);
}

test('a call saved with "Client confirmed the BOQ" sends the request with the call remark', function (string $disposition, array $extra) {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Call confirms');
    boqFlowAs($this, $studio, 'sara');

    boqFlowCall($this, $lead, ['disposition' => $disposition, 'boq_confirmed' => '1'] + $extra)->assertOk();

    $request = boqFlowRequests($lead)->sole();
    expect($request->confirmed_via)->toBe('call')->and($request->source)->toBe('call')->and($request->state)->toBe('open')
        ->and($request->remark)->toBe('Client said: make my BOQ and quotation')
        ->and((int) $request->requested_by)->toBe($studio['sara']->user->id)->and(boqFlowListed($lead))->toBeTrue();
    $call = json_decode((string) DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.call')->value('details'), true);
    expect($call['boq_confirmed'])->toBeTrue();
    expect(boqFlowCard($this->get($lead->url)->assertOk()))->toContain('Client confirmed Call')->toContain('saved with a call log');
})->with([
    'Interested' => ['Interested', []],
    'Meeting Agreed' => ['Meeting Agreed', []],
    'Send More Info' => ['Send More Info', []],
    'Call Back Later' => ['Call Back Later', []],
    'together with "Site visit not required"' => ['Interested', ['no_site_visit' => '1']],
    'together with a follow-up' => ['Interested', ['follow_up_preset' => 'tomorrow']],
]);

test('the BOQ confirmation is refused on a call it does not belong to, and that call is not saved', function (array $fields, string $field) {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Call refuses');
    boqFlowAs($this, $studio, 'sara');

    boqFlowCall($this, $lead, ['boq_confirmed' => '1'] + $fields)->assertStatus(422)->assertJsonValidationErrors([$field]);

    expect(boqFlowRequests($lead))->toHaveCount(0)->and(boqFlowListed($lead))->toBeFalse()
        ->and(DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.call')->count())->toBe(0)
        ->and(DB::table('lead_tasks')->where('lead_id', $lead->id)->count())->toBe(0);
})->with([
    'client not interested' => [['disposition' => 'Not Interested'], 'boq_confirmed'],
    'budget mismatch' => [['disposition' => 'Budget Mismatch'], 'boq_confirmed'],
    'call not picked' => [['connection' => 'Not connected', 'disposition' => 'Not Picked'], 'boq_confirmed'],
    'phone switched off' => [['connection' => 'Not connected', 'disposition' => 'Switched Off'], 'boq_confirmed'],
    'invalid number' => [['connection' => 'Not connected', 'disposition' => 'Invalid'], 'boq_confirmed'],
    'a site visit booked in the same call' => [['schedule_site_visit' => '1', 'visit_starts_at' => '2030-01-01T11:00', 'visit_location' => 'Flat 4B'], 'boq_confirmed'],
    'no call remark' => [['disposition' => 'Call Back Later', 'notes' => ''], 'notes'],
    'a call remark of spaces' => [['disposition' => 'Call Back Later', 'notes' => '   '], 'notes'],
]);

test('the call drawer follows the same gate as the lead page', function (string $case, ?string $blocker) {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Drawer '.$case);
    boqFlowSituation($this, $studio, $lead, $case);
    boqFlowAs($this, $studio, 'sara');

    $drawer = $this->get(BOQ_FLOW_APP.'/leads/'.$lead->url_reference.'/call-outcome')->assertOk();
    $saved = boqFlowCall($this, $lead, ['boq_confirmed' => '1']);

    if ($blocker === null) {
        $drawer->assertSee('name="boq_confirmed"', false)->assertSee('Client confirmed the BOQ')->assertDontSee('data-call-boq-blocked', false);
        $saved->assertOk();
        expect(boqFlowRequests($lead))->toHaveCount(1);

        return;
    }
    $drawer->assertDontSee('name="boq_confirmed"', false)->assertSee('data-call-boq-blocked', false)->assertSee($blocker);
    $saved->assertStatus(422)->assertJsonValidationErrors(['boq_confirmed']);
    // The refused call left nothing behind, so it can be saved again without the BOQ confirmation.
    expect(boqFlowRequests($lead))->toHaveCount(0)
        ->and(DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.call')->count())->toBe(0);
    boqFlowCall($this, $lead, [])->assertOk();
    expect(DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.call')->count())->toBe(1);
})->with([
    'no visit' => ['no visit', null],
    'no visit required' => ['no visit required', null],
    'approved, client said yes' => ['approved, client said yes', null],
    'approved, client will tell later' => ['approved, client will tell later', null],
    'approved, client said no' => ['approved, client said no', null],
    'visit cancelled' => ['visit cancelled', null],
    'visit scheduled' => ['visit scheduled', 'A site visit is open for this lead'],
    'visit started' => ['visit started', 'A site visit is open for this lead'],
    'waiting for review' => ['waiting for review', 'waiting for review'],
    'follow-up visit asked' => ['follow-up visit asked', 'The reviewer asked for a follow-up visit'],
    'already in the BOQ Builder list' => ['already in the BOQ Builder list', 'already in the BOQ Builder list'],
]);

test('saving the same call twice sends one request, and the drawer then says it is sent', function () {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Call twice');
    boqFlowAs($this, $studio, 'sara');
    $key = (string) Str::uuid();

    boqFlowCall($this, $lead, ['boq_confirmed' => '1', 'request_key' => $key])->assertOk();
    boqFlowCall($this, $lead, ['boq_confirmed' => '1', 'request_key' => $key])->assertOk();

    expect(boqFlowRequests($lead))->toHaveCount(1)
        ->and(DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.call')->count())->toBe(1);
    $this->get(BOQ_FLOW_APP.'/leads/'.$lead->url_reference.'/call-outcome')->assertOk()
        ->assertSee('BOQ is already on (turned on by Sara Sales)')->assertDontSee('name="boq_confirmed"', false);
    // A new call with the box ticked again is refused, and that call is not saved.
    boqFlowCall($this, $lead, ['boq_confirmed' => '1'])->assertStatus(422)->assertJsonValidationErrors(['boq_confirmed']);
    expect(DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.call')->count())->toBe(1);
});

test('a call without the box ticked sends nothing', function (array $fields) {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Call plain');
    boqFlowAs($this, $studio, 'sara');

    boqFlowCall($this, $lead, $fields)->assertOk();

    expect(boqFlowRequests($lead))->toHaveCount(0)->and(boqFlowListed($lead))->toBeFalse();
})->with([
    'box left out' => [[]],
    'box sent as 0' => [['boq_confirmed' => '0']],
    'box sent empty' => [['boq_confirmed' => '']],
]);

// ---------------------------------------------------------------------------------------------------------------
// 6. The BOQ team reads the request and the visit report
// ---------------------------------------------------------------------------------------------------------------

/** Vik uploads a photo and records a remark and a measurement, then the visit is submitted and approved. */
function boqFlowReportedVisit(TestCase $test, array $studio, object $lead): object
{
    $visit = boqFlowVisit($studio, $lead);
    boqFlowAs($test, $studio, 'vik');
    $test->postJson($visit->url.'/notes/remark', ['body' => 'Seepage on the north wall', 'request_key' => (string) Str::uuid()])->assertOk();
    $test->postJson($visit->url.'/measurements', [
        'room_title' => 'Modular Kitchen', 'request_key' => (string) Str::uuid(),
        'items' => [['label' => 'Counter wall', 'formula' => 'area_lh', 'unit' => 'ft', 'length' => 12, 'height' => 10, 'qty' => 1]],
    ])->assertSuccessful();
    $visit->photo = $visit->url.'/files/'.$test->postJson($visit->url.'/attachments', ['files' => [UploadedFile::fake()->image('boq-flow-wall.jpg', 32, 32)]])->assertCreated()->json('attachments.0.id');
    boqFlowReach($test, $studio, $visit);
    boqFlowSubmit($test, $visit, ['boq_answer' => 'yes'])->assertOk();
    boqFlowReview($test, $studio, $visit, 'approved');

    return $visit;
}

test('the BOQ team reads who turned BOQ on and the approved visit report inside the BOQ module, without being able to change it', function (string $who) {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Handover Lead');
    $visit = boqFlowReportedVisit($this, $studio, $lead);
    boqFlowAs($this, $studio, 'sara');
    $this->postJson($lead->url.'/boq-request', ['remark' => 'Wants it by Friday'])->assertOk();
    $boqPage = boqFlowBoqUrl($lead);

    boqFlowAs($this, $studio, $who);
    if ($who === 'esha') {
        // A BOQ Maker reads the hand-over once the BOQ is given to them, not before.
        $this->get($boqPage)->assertNotFound();
        $this->get($boqPage.'/hand-over')->assertNotFound();
        $this->get($boqPage.'/site-report')->assertNotFound();
        boqFlowGive($studio, $lead);
    }
    $this->get($boqPage)->assertOk()->assertSee('href="'.$boqPage.'/hand-over"', false)->assertSee('href="'.$boqPage.'/site-report"', false);
    $this->get($boqPage.'/hand-over')->assertOk()->assertSee('Hand-over from the lead')->assertSee('Sara Sales')
        ->assertSee('On site, during the visit')->assertSee('Wants it by Friday');
    $report = $this->get($boqPage.'/site-report')->assertOk()
        ->assertSee('Site visit report')->assertSee('Flat 4B, Civil Lines')->assertSee('Vik Visitor')
        ->assertSee('Approved by')->assertSee($studio['owner']->user->name)
        ->assertSee('Seepage on the north wall')->assertSee('Modular Kitchen')->assertSee('Client wants a parallel kitchen')
        ->assertSee('Yes, make the BOQ')->assertSee('boq-flow-wall')
        // GPS proof stays in the Site Visit module.
        ->assertDontSee('GPS Location Proof')->assertDontSee('25.4359');
    foreach (['Save remark', 'Save measurements', 'Approve visit', 'Schedule future visit', 'name="boq_answer"', 'action="'.BOQ_FLOW_APP.'/site-visits/'] as $action) {
        $report->assertDontSee($action, false);
    }
    $this->get($visit->photo.'?inline=1')->assertOk()->assertHeader('Content-Type', 'image/webp');
    // Reading only: no upload, no delete.
    $this->postJson($visit->url.'/attachments', ['files' => [UploadedFile::fake()->image('boq-flow-extra.jpg', 16, 16)]])->assertForbidden();
    $this->deleteJson($visit->url.'/attachments/'.basename($visit->photo))->assertForbidden();
})->with([
    'an Estimator' => ['esha'],
    'a Viewer' => ['vera'],
    'a Manager' => ['mona'],
]);

test('the visit report on the BOQ page is closed to everyone the lead was not handed to', function (string $who, bool $handedOver, int $pageStatus, int $photoStatus, ?string $givenTo = null) {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Report access');
    $visit = boqFlowReportedVisit($this, $studio, $lead);
    if ($handedOver) {
        boqFlowAs($this, $studio, 'sara');
        $this->postJson($lead->url.'/boq-request', [])->assertOk();
    }
    if ($givenTo !== null) {
        boqFlowGive($studio, $lead, $givenTo);
    }
    $viewer = $who === 'stranger' ? boqFlowStudio($this) : $studio;
    boqFlowAs($this, $viewer, $who === 'stranger' ? 'esha' : $who);

    $this->get(boqFlowBoqUrl($lead).'/site-report')->assertStatus($pageStatus);
    $this->get($visit->photo)->assertStatus($photoStatus);
})->with([
    'an Estimator, lead handed over and given to them' => ['esha', true, 200, 200, 'esha'],
    'an Estimator, lead handed over but not given to anyone' => ['esha', true, 404, 403],
    'an Estimator, lead handed over and given to someone else' => ['esha', true, 404, 403, 'mona'],
    'an Estimator, lead not handed over' => ['esha', false, 404, 403],
    'an Estimator given a lead that was never handed over' => ['esha', false, 404, 403, 'esha'],
    'a Manager, lead handed over' => ['mona', true, 200, 200],
    'a Manager, lead given to an Estimator' => ['mona', true, 200, 200, 'esha'],
    'the Owner, lead handed over' => ['owner', true, 200, 200],
    'a Viewer, lead handed over' => ['vera', true, 200, 200],
    'a Viewer, lead not handed over' => ['vera', false, 404, 403],
    'the lead\'s own Sales member (no BOQ access)' => ['sara', true, 403, 200],
    'another Sales member' => ['sohan', true, 403, 403],
    'a Site Visitor Lead, who reviews visits' => ['lila', true, 403, 200],
    'the Site Visitor who did the visit' => ['vik', true, 403, 200],
    'an Estimator of another studio' => ['stranger', true, 404, 404],
]);

test('the BOQ module handles leads with several visits, no visit and "not required"', function () {
    $studio = boqFlowStudio($this);
    boqFlowAs($this, $studio, 'sara');

    $plain = boqFlowLead($studio, 'No visit lead');
    $this->postJson($plain->url.'/boq-request', ['confirmed_via' => 'call', 'remark' => 'Confirmed on call'])->assertOk();
    $skipped = boqFlowLead($studio, 'Skipped visit lead');
    $this->post(BOQ_FLOW_APP.'/leads/'.$skipped->public_id.'/no-site-visit')->assertRedirect();
    $this->postJson($skipped->url.'/boq-request', ['confirmed_via' => 'whatsapp', 'remark' => 'Confirmed on WhatsApp'])->assertOk();
    $twice = boqFlowLead($studio, 'Two visit lead');
    $first = boqFlowDoneVisit($this, $studio, $twice, ['boq_answer' => 'no', 'boq_reason' => 'First visit reason']);
    $second = boqFlowDoneVisit($this, $studio, $twice);

    foreach ([$plain, $skipped, $twice] as $given) {
        boqFlowGive($studio, $given);
    }
    boqFlowAs($this, $studio, 'esha');
    $this->get(boqFlowBoqUrl($plain).'/hand-over')->assertOk()->assertSee('Hand-over from the lead')->assertSee('Confirmed on call');
    $this->get(boqFlowBoqUrl($plain).'/site-report')->assertOk()->assertSee('No site visit for this enquiry');
    $this->get(boqFlowBoqUrl($skipped).'/site-report')->assertOk()->assertSee('Site visit not required')->assertSee('Sara Sales');

    // Two visits: the latest is shown, the older one can be picked, a visit of another lead cannot.
    DB::table('leads')->where('id', $twice->id)->update(['boq_transferred_at' => now()]);
    $report = boqFlowBoqUrl($twice).'/site-report';
    $this->get(boqFlowBoqUrl($twice).'/hand-over')->assertOk()->assertSee('added to the BOQ Builder list without a BOQ request');
    $this->get($report)->assertOk()->assertSee('Yes, make the BOQ')->assertDontSee('First visit reason')
        ->assertSee('href="'.$report.'?visit='.$first->public_id.'"', false);
    $this->get($report.'?visit='.$first->public_id)->assertOk()->assertSee('First visit reason');
    $foreign = boqFlowVisit($studio, boqFlowLead($studio, 'Another lead'));
    $this->get($report.'?visit='.$foreign->public_id)->assertNotFound();
    $this->get($report.'?visit=not-a-visit')->assertStatus(302);
    expect($second->public_id)->not->toBe($first->public_id);
});

// ---------------------------------------------------------------------------------------------------------------
// 7. The lead journey
// ---------------------------------------------------------------------------------------------------------------

test('the journey step "BOQ & Quotation" says "BOQ requested" only while a request is open and no BOQ exists yet', function (array $journey, string $state, int $stage) {
    $row = (object) ($journey + ['boqs' => 0, 'converted' => 0, 'called_at' => now(), 'next_site_visit' => null, 'completed_site_visits' => 0, 'no_visit_decisions' => 0]);

    expect(LeadJourney::indicators($row)[3]['state'])->toBe($state)->and(LeadJourney::current($row))->toBe($stage);
})->with([
    'no request' => [[], 'pending', 2],
    'request cancelled' => [['boq_requested' => false], 'pending', 2],
    'request open' => [['boq_requested' => true], 'requested', 3],
    'request open and a BOQ made' => [['boq_requested' => true, 'boqs' => 1], 'boq', 3],
    'request open and a quotation drafted' => [['boq_requested' => true, 'boqs' => 1, 'latest_quotation_status' => 'draft'], 'draft', 3],
    'request open and a quotation sent' => [['boq_requested' => true, 'boqs' => 1, 'latest_quotation_status' => 'sent'], 'sent', 3],
    'request open and a quotation rejected' => [['boq_requested' => true, 'boqs' => 1, 'latest_quotation_status' => 'rejected'], 'rejected', 3],
    'request open and the lead converted' => [['boq_requested' => true, 'boqs' => 1, 'converted' => 1], 'boq', 4],
]);

test('the journey of a real lead follows its request: sent, cancelled, sent again', function () {
    $studio = boqFlowStudio($this);
    $lead = boqFlowLead($studio, 'Journey lead');
    $other = boqFlowLead($studio, 'Journey other');
    $requested = function () use ($studio, $lead, $other): array {
        app(TenantContext::class)->set($studio['tenant']);
        $rows = app(LeadJourney::class)->forLeads([$lead->id, $other->id]);
        app(TenantContext::class)->clear();

        return [$rows[$lead->id]->boq_requested, $rows[$other->id]->boq_requested];
    };
    boqFlowAs($this, $studio, 'sara');
    expect($requested())->toBe([false, false]);
    $this->get($lead->url)->assertOk()->assertDontSee('data-step="requested"', false);

    $this->postJson($lead->url.'/boq-request', ['confirmed_via' => 'call', 'remark' => 'Confirmed on call'])->assertOk();
    expect($requested())->toBe([true, false]);
    $this->get($lead->url)->assertOk()->assertSee('data-step="requested"', false)->assertSee('BOQ requested');
    $this->get(BOQ_FLOW_APP.'/leads')->assertOk()->assertSee('journey-yellow" data-step="requested"', false);

    $this->postJson($lead->url.'/boq-request/cancel', ['reason' => 'On hold'])->assertOk();
    expect($requested())->toBe([false, false]);
    $this->get($lead->url)->assertOk()->assertDontSee('data-step="requested"', false);

    $this->postJson($lead->url.'/boq-request', ['confirmed_via' => 'whatsapp', 'remark' => 'Back on'])->assertOk();
    expect($requested())->toBe([true, false]);
});
