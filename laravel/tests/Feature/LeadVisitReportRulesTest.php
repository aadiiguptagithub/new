<?php

/*
 * Who reads a site visit's report, and when.
 *
 * Sales reads it on the lead page only once the visit is reviewed and approved; the BOQ team reads it inside the
 * BOQ module, only once BOQ is on for the lead and the visit is approved. Neither is shown GPS proof or tracking:
 * that stays in the Site Visit module. The report names the visitor and whoever approved it.
 */

use App\Domain\Crm\LeadVisitReport;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** What only the visit itself holds: nothing of it may show before approval. */
const VISIT_REPORT_CONTENT = [Desk::VISIT_REMARK, Desk::VISIT_SUMMARY, Desk::VISIT_ROOM, 'Counter wall', Desk::REVIEW_REMARK];

/** Proof and tracking that stay in the Site Visit module, whatever the visit's state. */
const VISIT_REPORT_GPS = ['25.4359', '81.8464', 'GPS Location Proof', 'Visit timeline', 'Live location', 'Reached site', 'data-visit-track'];

/** The heading of the "no visit needed" notice; the same words are also an option in the call form of every lead page. */
const VISIT_REPORT_NOT_REQUIRED = 'lead-visit-notice-title">Site visit not required';

/** Where each state leaves a visit that is not approved: [what the reader is told, what they can still expect]. */
const VISIT_REPORT_STANDINGS = [
    'scheduled' => ['The visit is scheduled.', 'The report opens here once the visit is reviewed and approved.'],
    'started' => ['The visit is in progress.', 'The report opens here once the visit is reviewed and approved.'],
    'submitted' => ['The visitor has submitted the report. It is waiting for review.', 'The report opens here once the visit is reviewed and approved.'],
    'needs_follow_up' => ['The reviewer asked for a follow-up visit.', 'The report opens here once a follow-up visit is approved.'],
    'cancelled' => ['This visit was cancelled.', 'It has no report to read.'],
];

/** The report block of a page: from its opening tag to the end of the page's main content. */
function visitReportBlock(TestResponse $page): string
{
    $html = (string) $page->getContent();
    $start = strpos($html, 'data-visit-report="');
    expect($start)->not->toBeFalse();

    return substr($html, $start, (strpos($html, '</main>', $start) ?: strlen($html)) - $start);
}

function visitReportTab(object $lead, array $query = []): string
{
    return $lead->url.'/site-visit'.($query === [] ? '' : '?'.http_build_query($query));
}

function visitReportBoq(object $lead, array $query = []): string
{
    return $lead->boqUrl.'/site-report'.($query === [] ? '' : '?'.http_build_query($query));
}

/** Vik uploads a photo to the visit; returns its address. */
function visitReportPhoto(TestCase $test, array $studio, object $visit): string
{
    Desk::as($test, $studio, 'vik');

    return $visit->url.'/files/'.$test->postJson($visit->url.'/attachments', ['files' => [UploadedFile::fake()->image('report-wall.jpg', 32, 32)]])
        ->assertCreated()->json('attachments.0.id');
}

dataset('visits without an approved report', array_keys(VISIT_REPORT_STANDINGS));

// ---------------------------------------------------------------------------------------------------------------
// 1. The rule itself
// ---------------------------------------------------------------------------------------------------------------

test('a report is readable only for a finished visit whose review ended in approval', function (string $state, ?string $started, ?string $review, bool $approved, string $standing, string $outlook) {
    $visit = (object) ['state' => $state, 'visit_started_at' => $started, 'visit_review_state' => $review];

    expect(LeadVisitReport::isApproved($visit))->toBe($approved);
    if (! $approved) {
        expect(LeadVisitReport::standing($visit))->toBe($standing)
            ->and(LeadVisitReport::outlook($visit))->toBe($outlook);
    }
})->with([
    'booked' => ['open', null, null, false, 'The visit is scheduled.', 'The report opens here once the visit is reviewed and approved.'],
    'started' => ['open', '2026-12-27 05:00:00', null, false, 'The visit is in progress.', 'The report opens here once the visit is reviewed and approved.'],
    'submitted, review pending' => ['complete', '2026-12-27 05:00:00', 'pending', false, 'The visitor has submitted the report. It is waiting for review.', 'The report opens here once the visit is reviewed and approved.'],
    'reviewer asked for a follow-up' => ['complete', '2026-12-27 05:00:00', 'needs_follow_up', false, 'The reviewer asked for a follow-up visit.', 'The report opens here once a follow-up visit is approved.'],
    'approved' => ['complete', '2026-12-27 05:00:00', 'approved', true, '', ''],
    'closed by hand, never sent for review' => ['complete', null, null, false, 'This visit was closed without a report sent for review.', 'It has no report to read.'],
    'cancelled before it began' => ['cancelled', null, null, false, 'This visit was cancelled.', 'It has no report to read.'],
    'cancelled, though an approval is on record' => ['cancelled', '2026-12-27 05:00:00', 'approved', false, 'This visit was cancelled.', 'It has no report to read.'],
    'still open, though an approval is on record' => ['open', '2026-12-27 05:00:00', 'approved', false, 'The visit is in progress.', 'The report opens here once the visit is reviewed and approved.'],
]);

test('no visit at all is never an approved report', function () {
    expect(LeadVisitReport::isApproved(null))->toBeFalse();
});

// ---------------------------------------------------------------------------------------------------------------
// 2. The lead page: Sales, Manager and Owner
// ---------------------------------------------------------------------------------------------------------------

test('the lead page keeps the report back until the visit is approved', function (string $state, string $reader) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Report Lead', 'sara', 'none');
    Desk::visitAt($this, $studio, $lead, $state);

    Desk::as($this, $studio, $reader);
    $page = $this->get(visitReportTab($lead))->assertOk();
    $block = visitReportBlock($page);

    expect($block)->toStartWith('data-visit-report="waiting"')
        ->toContain('data-visit-waiting')
        ->toContain('Site visit report not ready')
        ->toContain(VISIT_REPORT_STANDINGS[$state][0].' '.VISIT_REPORT_STANDINGS[$state][1])
        ->toContain('Vik Visitor')
        ->not->toContain('data-visit-approval')
        ->not->toContain('Approved by');
    foreach ([...VISIT_REPORT_CONTENT, ...VISIT_REPORT_GPS] as $hidden) {
        $page->assertDontSee($hidden);
    }
})->with('visits without an approved report')->with(['sara', 'mona', 'owner']);

test('once approved, the lead page shows what the BOQ needs with the visitor and the approver, and no GPS', function (string $reader, bool $inVisitModule) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Report Lead', 'sara', 'none');
    $visit = Desk::visitAt($this, $studio, $lead, 'approved');

    Desk::as($this, $studio, $reader);
    $page = $this->get(visitReportTab($lead))->assertOk();
    $block = visitReportBlock($page);

    expect($block)->toStartWith('data-visit-report="approved"')
        ->not->toContain('data-visit-waiting')
        ->not->toContain('data-visit-newer-waiting')
        ->toContain('Flat 4B, Civil Lines')
        ->toContain('Measure the kitchen')
        ->toContain('data-visit-boq-answer="yes"');
    expect(preg_match('/data-visit-visitor>.*?<dd>Vik Visitor/s', $block))->toBe(1)
        ->and(preg_match('/data-visit-approval>.*?<dd>Lila Lead/s', $block))->toBe(1);
    foreach (VISIT_REPORT_CONTENT as $shown) {
        expect($block)->toContain($shown);
    }
    foreach (VISIT_REPORT_GPS as $hidden) {
        $page->assertDontSee($hidden);
    }
    // Reading only: nothing of the visit can be changed from here.
    foreach (['/workflow/', '/notes/remark', '/measurements"', 'Approve visit', 'Add remark'] as $action) {
        expect($block)->not->toContain($action);
    }
    expect(str_contains($block, 'Open in Site Visits'))->toBe($inVisitModule)
        ->and(str_contains($block, '/site-visits/'.$lead->url_reference.'/'.$visit->public_id.'"'))->toBe($inVisitModule);
})->with([
    'Sales, who has no Site Visit module' => ['sara', false],
    'Manager' => ['mona', false],
    'Owner, who can also open the visit' => ['owner', true],
]);

test('the approved report says what the client answered about the BOQ', function (array $answer, string $key, string $says) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Answer Lead', 'sara', 'none');
    if (($answer['boq_follow_up_at'] ?? null) === 'in two days') {
        $answer['boq_follow_up_at'] = now('Asia/Kolkata')->addDays(2)->format('Y-m-d').'T11:30';
    }
    Desk::visitAt($this, $studio, $lead, 'approved', $answer);

    Desk::as($this, $studio, 'sara');
    $block = visitReportBlock($this->get(visitReportTab($lead))->assertOk());

    expect($block)->toContain('data-visit-boq-answer="'.$key.'"')->toContain($says);
})->with([
    'yes' => [['boq_answer' => 'yes'], 'yes', 'Does the client want the BOQ?'],
    'will tell later' => [['boq_answer' => 'later', 'boq_follow_up_at' => 'in two days'], 'later', 'answer expected'],
    'no, with the reason' => [['boq_answer' => 'no', 'boq_reason' => 'Budget is not ready'], 'no', 'Budget is not ready'],
]);

test('a newer visit that is not approved does not hide the approved report, and is never shown itself', function (string $newer) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Two Visit Lead', 'sara', 'none');
    $first = Desk::visitAt($this, $studio, $lead, 'approved');
    DB::table('lead_tasks')->where('public_id', $first->public_id)->update(['starts_at' => now()->subDays(3)]);
    $second = Desk::visitAt($this, $studio, $lead, $newer);

    Desk::as($this, $studio, 'sara');
    // The approved visit stays the one that is read, with a note about the newer one.
    $block = visitReportBlock($this->get(visitReportTab($lead))->assertOk());
    expect($block)->toStartWith('data-visit-report="approved"')->toContain(Desk::VISIT_REMARK);
    expect(str_contains($block, 'data-visit-newer-waiting'))->toBe($newer !== 'cancelled');
    if ($newer !== 'cancelled') {
        expect($block)->toContain('A newer visit')->toContain(VISIT_REPORT_STANDINGS[$newer][0]);
    }
    // Both are listed, each with its own address.
    expect($block)->toContain('href="'.visitReportTab($lead, ['visit' => $first->public_id]).'"')
        ->toContain('href="'.visitReportTab($lead, ['visit' => $second->public_id]).'"');

    // Picking the newer visit tells where it stands and shows nothing of the approved one in its place.
    $picked = visitReportBlock($this->get(visitReportTab($lead, ['visit' => $second->public_id]))->assertOk());
    expect($picked)->toStartWith('data-visit-report="waiting"')
        ->toContain(VISIT_REPORT_STANDINGS[$newer][0].' '.VISIT_REPORT_STANDINGS[$newer][1])
        ->not->toContain(Desk::VISIT_REMARK)
        ->not->toContain(Desk::VISIT_ROOM);
    // Picking the approved one shows it without the note.
    $approved = visitReportBlock($this->get(visitReportTab($lead, ['visit' => $first->public_id]))->assertOk());
    expect($approved)->toStartWith('data-visit-report="approved"')->toContain(Desk::VISIT_REMARK)->not->toContain('data-visit-newer-waiting');
})->with('visits without an approved report');

test('a visit of another lead, or something that is no visit, cannot be read through the lead page', function () {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Report Lead', 'sara', 'none');
    Desk::visitAt($this, $studio, $lead, 'approved');
    $other = Desk::lead($studio, 'Other Lead', 'sara', 'none');
    $foreign = Desk::visitAt($this, $studio, $other, 'approved');

    Desk::as($this, $studio, 'sara');
    $this->get(visitReportTab($lead, ['visit' => $foreign->public_id]))->assertNotFound();
    $this->getJson(visitReportTab($lead, ['visit' => 'not-a-visit']))->assertUnprocessable()->assertJsonValidationErrors('visit');
});

test('a lead with no visit, or marked as needing none, says so instead of a report', function (string $case) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Bare Lead', 'sara', 'none');
    if ($case !== 'no visit yet') {
        if ($case === 'cancelled visit, then no visit required') {
            Desk::visitAt($this, $studio, $lead, 'cancelled');
        }
        Desk::noVisit($studio, $lead);
    }

    Desk::as($this, $studio, 'sara');
    $page = $this->get(visitReportTab($lead))->assertOk()->assertDontSee('data-visit-report', false);

    if ($case === 'no visit yet') {
        $page->assertSee('No site visit yet')->assertDontSee(VISIT_REPORT_NOT_REQUIRED, false);
    } else {
        $page->assertSee(VISIT_REPORT_NOT_REQUIRED, false)->assertSee('by Sara Sales')->assertDontSee('No site visit yet');
    }
})->with(['no visit yet', 'no visit required', 'cancelled visit, then no visit required']);

test('the lead page of someone else is closed, report or not', function (string $who, int $status) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Report Lead', 'sara', 'none');
    Desk::visitAt($this, $studio, $lead, 'approved');

    Desk::as($this, $studio, $who);
    $this->get(visitReportTab($lead))->assertStatus($status);
})->with([
    'another salesperson' => ['sohan', 403],
    'the Site Visitor, who works in the Site Visit module' => ['vik', 403],
    'the Site Visitor Lead' => ['lila', 403],
]);

// ---------------------------------------------------------------------------------------------------------------
// 3. Files of the visit
// ---------------------------------------------------------------------------------------------------------------

test('outside the Site Visit module a visit photo opens only once the visit is approved', function (string $state) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Photo Lead', 'sara', 'switch');
    Desk::give($studio, $lead, 'esha');
    $visit = Desk::visit($studio, $lead);
    $photo = visitReportPhoto($this, $studio, $visit);
    // Take the same visit to its state by hand, so the photo belongs to it.
    $done = ['state' => 'complete', 'finished_at' => now(), 'visit_started_at' => now(), 'visit_submitted_at' => now()];
    DB::table('lead_tasks')->where('public_id', $visit->public_id)->update(['updated_at' => now()] + match ($state) {
        'scheduled' => [],
        'started' => ['visit_started_at' => now()],
        'submitted' => $done + ['visit_review_state' => 'pending'],
        'needs_follow_up' => $done + ['visit_review_state' => 'needs_follow_up'],
        'cancelled' => ['state' => 'cancelled', 'finished_at' => now()],
        'approved' => $done + ['visit_review_state' => 'approved', 'visit_reviewed_at' => now(), 'visit_reviewed_by' => $studio['lila']->user->id],
    });
    $opens = $state === 'approved';

    foreach (['sara' => 'Sales on their own lead', 'esha' => 'the BOQ Maker given the lead', 'bela' => 'the BOQ Lead'] as $reader => $role) {
        Desk::as($this, $studio, $reader);
        $this->get($photo.'?inline=1')->assertStatus($opens ? 200 : 404);
    }
    // Those who run the visit read its files at every stage.
    foreach (['vik', 'lila', 'owner'] as $inModule) {
        Desk::as($this, $studio, $inModule);
        $this->get($photo.'?inline=1')->assertOk();
    }
    // Nobody else's lead, approved or not.
    Desk::as($this, $studio, 'sohan');
    $this->get($photo)->assertForbidden();
    Desk::as($this, $studio, 'ekta');
    $this->get($photo)->assertForbidden();
})->with([...array_keys(VISIT_REPORT_STANDINGS), 'approved']);

// ---------------------------------------------------------------------------------------------------------------
// 4. The BOQ module: the BOQ team reads the same report, only after BOQ is on
// ---------------------------------------------------------------------------------------------------------------

test('the BOQ team is told where a visit stands until it is approved, and reads nothing of it', function (string $state, string $reader) {
    $studio = Desk::studio($this);
    // A lead listed before the visit was done, as older data can be.
    $lead = Desk::lead($studio, 'Report Lead', 'sara', 'switch');
    Desk::give($studio, $lead, 'esha');
    Desk::visitAt($this, $studio, $lead, $state);

    Desk::as($this, $studio, $reader);
    $page = $this->get(visitReportBoq($lead))->assertOk();
    $block = visitReportBlock($page);

    expect($block)->toStartWith('data-visit-report="waiting"')
        ->toContain('Site visit report not ready')
        ->toContain(VISIT_REPORT_STANDINGS[$state][0].' '.VISIT_REPORT_STANDINGS[$state][1])
        ->not->toContain('Approved by');
    foreach ([...VISIT_REPORT_CONTENT, ...VISIT_REPORT_GPS] as $hidden) {
        $page->assertDontSee($hidden);
    }
})->with('visits without an approved report')->with(['esha', 'bela', 'mona', 'owner', 'vera']);

test('the BOQ team reads the approved report inside the BOQ module, with the approver and without GPS', function (string $reader, bool $inVisitModule) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Report Lead', 'sara', 'none');
    $visit = Desk::visitAt($this, $studio, $lead, 'approved');
    Desk::as($this, $studio, 'sara');
    $this->postJson($lead->url.'/boq-request', ['remark' => 'Wants it by Friday'])->assertOk();
    Desk::give($studio, $lead, 'esha');

    Desk::as($this, $studio, $reader);
    $page = $this->get(visitReportBoq($lead))->assertOk();
    $block = visitReportBlock($page);

    expect($block)->toStartWith('data-visit-report="approved"')->toContain('data-visit-boq-answer="yes"');
    expect(preg_match('/data-visit-visitor>.*?<dd>Vik Visitor/s', $block))->toBe(1)
        ->and(preg_match('/data-visit-approval>.*?<dd>Lila Lead/s', $block))->toBe(1);
    foreach (VISIT_REPORT_CONTENT as $shown) {
        expect($block)->toContain($shown);
    }
    foreach (VISIT_REPORT_GPS as $hidden) {
        $page->assertDontSee($hidden);
    }
    foreach (['/workflow/', '/notes/remark', 'Approve visit', 'Add remark'] as $action) {
        expect($block)->not->toContain($action);
    }
    expect(str_contains($block, 'Open in Site Visits'))->toBe($inVisitModule);
    // Other visits are picked inside the BOQ module too, never on the lead page.
    expect($block)->toContain('href="'.visitReportBoq($lead, ['visit' => $visit->public_id]).'"')
        ->not->toContain('/leads/'.$lead->url_reference.'/site-visit');
})->with([
    'the BOQ Maker given the lead' => ['esha', false],
    'the BOQ Lead' => ['bela', false],
    'Manager' => ['mona', false],
    'Owner' => ['owner', true],
    'a read-only viewer' => ['vera', false],
]);

test('the BOQ module says so when the lead had no visit', function (string $case, string $says) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Bare Lead', 'sara', 'none');
    if ($case === 'no visit required') {
        Desk::noVisit($studio, $lead);
    }
    Desk::as($this, $studio, 'sara');
    $this->postJson($lead->url.'/boq-request', ['confirmed_via' => 'call', 'remark' => 'Client said yes'])->assertOk();

    Desk::as($this, $studio, 'bela');
    $this->get(visitReportBoq($lead))->assertOk()->assertSee($says)->assertDontSee('data-visit-report', false);
})->with([
    'no visit booked' => ['no visit booked', 'No site visit for this enquiry'],
    'no visit required' => ['no visit required', 'Site visit not required'],
]);

test('while BOQ is off, nobody reads the lead in the BOQ module, approved report or not', function (string $reader, string $section) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Not Handed Lead', 'sara', 'none');
    Desk::visitAt($this, $studio, $lead, 'approved');
    Desk::hand($studio['tenant'], (int) $lead->id, (int) $studio['esha']->user->id);

    Desk::as($this, $studio, $reader);
    $this->get($lead->boqUrl.$section)->assertNotFound();

    // Sales turns BOQ on: the same address opens.
    Desk::as($this, $studio, 'sara');
    $this->postJson($lead->url.'/boq-request', ['remark' => 'Client agreed on site'])->assertOk();
    Desk::as($this, $studio, $reader);
    $this->get($lead->boqUrl.$section)->assertOk();
})->with(['esha', 'bela', 'mona', 'owner', 'vera'])->with(['', '/hand-over', '/requirements', '/remarks', '/site-report']);

test('when BOQ is turned off again, the BOQ team stops reading the report', function (string $reader) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Taken Back Lead', 'sara', 'none');
    Desk::visitAt($this, $studio, $lead, 'approved');
    Desk::as($this, $studio, 'sara');
    $this->postJson($lead->url.'/boq-request', ['remark' => 'Client agreed on site'])->assertOk();
    Desk::give($studio, $lead, 'esha');
    Desk::as($this, $studio, $reader);
    $this->get(visitReportBoq($lead))->assertOk()->assertSee(Desk::VISIT_REMARK);

    Desk::as($this, $studio, 'sara');
    $this->postJson($lead->url.'/boq-request/cancel', ['reason' => 'Client wants to wait'])->assertOk();

    Desk::as($this, $studio, $reader);
    $this->get(visitReportBoq($lead))->assertNotFound();
    $this->get($lead->boqUrl)->assertNotFound();
})->with(['esha', 'bela', 'owner']);

test('a BOQ Maker reads the report only of a lead given to them', function (string $section) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Given Lead', 'sara', 'none');
    Desk::visitAt($this, $studio, $lead, 'approved');
    Desk::as($this, $studio, 'sara');
    $this->postJson($lead->url.'/boq-request', ['remark' => 'Client agreed on site'])->assertOk();

    // Nobody has it yet: no Maker reads it.
    foreach (['esha', 'ekta'] as $maker) {
        Desk::as($this, $studio, $maker);
        $this->get($lead->boqUrl.$section)->assertNotFound();
    }
    Desk::give($studio, $lead, 'esha');
    Desk::as($this, $studio, 'esha');
    $this->get($lead->boqUrl.$section)->assertOk();
    Desk::as($this, $studio, 'ekta');
    $this->get($lead->boqUrl.$section)->assertNotFound();

    // Given to the other Maker: the first one loses it.
    Desk::give($studio, $lead, 'ekta');
    Desk::as($this, $studio, 'esha');
    $this->get($lead->boqUrl.$section)->assertNotFound();
    Desk::as($this, $studio, 'ekta');
    $this->get($lead->boqUrl.$section)->assertOk();
})->with(['', '/hand-over', '/requirements', '/remarks', '/site-report']);

test('members without a BOQ seat cannot open the lead in the BOQ module', function (string $who, string $section) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Handed Lead', 'sara', 'request');

    Desk::as($this, $studio, $who);
    $this->get($lead->boqUrl.$section)->assertForbidden();
})->with(['sara', 'sohan', 'vik', 'lila'])->with(['', '/hand-over', '/requirements', '/remarks', '/site-report']);

test('a section that does not exist is not a page', function (string $section) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Handed Lead', 'sara', 'request');

    Desk::as($this, $studio, 'bela');
    $this->get($lead->boqUrl.$section)->assertNotFound();
})->with(['/site-visit', '/gps', '/boqs', '/site-report/extra']);

test('another studio cannot read the lead in the BOQ module', function (string $section) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Handed Lead', 'sara', 'request');
    $other = Desk::studio($this);

    foreach (['owner', 'bela', 'esha'] as $who) {
        Desk::as($this, $other, $who);
        $this->get($lead->boqUrl.$section)->assertNotFound();
    }
})->with(['', '/hand-over', '/site-report']);

// ---------------------------------------------------------------------------------------------------------------
// 5. The old addresses under the lead, and the menu
// ---------------------------------------------------------------------------------------------------------------

test('the old addresses under the lead page move to the BOQ module and keep what was asked', function (string $old, string $new) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Moved Lead', 'sara', 'request');
    $ref = $lead->url_reference;

    foreach (['bela', 'owner', 'sara'] as $who) {
        Desk::as($this, $studio, $who);
        $this->get(Desk::APP.str_replace('{lead}', $ref, $old))->assertStatus(301)->assertRedirect(Desk::APP.str_replace('{lead}', $ref, $new));
    }
})->with([
    'the BOQs of the lead' => ['/leads/{lead}/boqs', '/boqs/leads/{lead}'],
    'the BOQs with a filter' => ['/leads/{lead}/boqs?page=2', '/boqs/leads/{lead}?page=2'],
    'the visit report' => ['/leads/{lead}/boqs/site-visit', '/boqs/leads/{lead}/site-report'],
    'the visit report of one visit' => ['/leads/{lead}/boqs/site-visit?visit=01ARZ3NDEKTSV4RRFFQ69G5FAV', '/boqs/leads/{lead}/site-report?visit=01ARZ3NDEKTSV4RRFFQ69G5FAV'],
]);

test('every section of the lead in the BOQ module keeps the BOQ Builder menu lit, not Leads', function (string $section, string $reader) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Menu Lead', 'sara', 'request');
    Desk::give($studio, $lead, 'esha');

    Desk::as($this, $studio, $reader);
    $html = (string) $this->get($lead->boqUrl.$section)->assertOk()->getContent();

    preg_match_all('/<a class="nav-link" href="([^"]+)"\s+aria-current="page"/', $html, $lit);
    expect($lit[1])->toBe([Desk::APP.'/boq-builder']);
    // The section tabs: this one is marked, and all five are offered.
    preg_match_all('/<a class="boq-desk-tab[^"]*"[^>]*href="([^"]+)"/', $html, $tabs);
    expect($tabs[1])->toBe(array_map(fn (string $part): string => $lead->boqUrl.$part, ['', '/hand-over', '/requirements', '/remarks', '/site-report']));
    expect(preg_match('/<a class="boq-desk-tab is-current"[^>]*href="'.preg_quote($lead->boqUrl.$section, '/').'"[^>]*aria-current="page"/', $html))->toBe(1);
    expect($html)->toMatch('/<nav class="boq-desk-tabs[^>]*data-page-tabs/');
})->with(['', '/hand-over', '/requirements', '/remarks', '/site-report'])->with(['esha', 'bela', 'owner']);
