<?php

// The outcome of the last call (Interested, RNR, Cancelled …) is shown on the lead itself:
//
//   Lead page ..... a "Last call · {outcome}" badge beside the lead's name.
//   Leads list .... an outcome chip beside the "N calls · …" chip, when the outcome says more than that chip does
//                   ("1 call · Not Picked" needs no second "Not Picked").
//
// Colour: green = client picked up and is positive, amber = call back later, grey = not picked, red = closed as Lost.
// The expected word and colour of each outcome are written out here on purpose, apart from the code they check.

use App\Domain\Crm\LeadJourney;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** The 16 outcomes of the call drawer: tab, what the call chip of the leads list says, badge colour. */
const LEAD_OUTCOMES = [
    'Interested' => ['Connected', 'Picked', 'success'],
    'Meeting Agreed' => ['Connected', 'Picked', 'success'],
    'Send More Info' => ['Connected', 'Picked', 'success'],
    'Call Back Later' => ['Connected', 'Call in 2h', 'warning'],
    'Not Interested' => ['Connected', 'Rejected', 'danger'],
    'Budget Mismatch' => ['Connected', 'Rejected', 'danger'],
    'Cancelled' => ['Connected', 'Rejected', 'danger'],
    'Rejected' => ['Connected', 'Rejected', 'danger'],
    'Not Picked' => ['Not connected', 'Not Picked', 'neutral'],
    'RNR' => ['Not connected', 'Not Picked', 'neutral'],
    'Busy' => ['Not connected', 'Not Picked', 'neutral'],
    'Cut the call' => ['Not connected', 'Not Picked', 'neutral'],
    'Not Reachable' => ['Not connected', 'Not Picked', 'neutral'],
    'Switched Off' => ['Not connected', 'Not Picked', 'neutral'],
    'Multiple RNR' => ['Not connected', 'Not Picked', 'neutral'],
    'Invalid' => ['Not connected', 'Rejected', 'danger'],
];

/** The CSS class each colour gives the badge of the lead page. */
const LEAD_OUTCOME_BADGES = ['success' => 'badge', 'warning' => 'badge badge-warning', 'neutral' => 'badge badge-neutral', 'danger' => 'badge badge-danger'];

dataset('lead outcomes', array_map(null, array_keys(LEAD_OUTCOMES)));

/**
 * A studio with one lead handled by Sara, who is signed in.
 *
 * @return array{0: array<string, mixed>, 1: object}
 */
function outcomeLead(TestCase $test, string $name = 'Outcome Client'): array
{
    $studio = Desk::studio($test);
    $lead = Desk::lead($studio, $name, 'sara', 'none');
    Desk::as($test, $studio, 'sara');

    return [$studio, $lead];
}

/** Saves a call the way the call drawer does. */
function outcomeCall(TestCase $test, object $lead, string $outcome): TestResponse
{
    return $test->postJson(Desk::APP.'/leads/'.$lead->public_id.'/call-outcome', [
        'connection' => LEAD_OUTCOMES[$outcome][0], 'disposition' => $outcome, 'notes' => 'Spoke about a 3BHK interior',
        'follow_up_preset' => '2h', 'request_key' => (string) Str::uuid(),
    ])->assertOk();
}

/** A call row exactly as given, for calls no form of today can save. */
function outcomeRow(array $studio, object $lead, ?array $details): void
{
    DB::table('lead_activity')->insert([
        'tenant_id' => $studio['tenant'], 'lead_id' => $lead->id, 'user_id' => $studio['sara']->user->id, 'kind' => 'lead.call',
        'body' => 'Old call', 'details' => $details === null ? null : json_encode($details), 'created_at' => now(),
    ]);
}

/**
 * The "Last call" badge beside the lead's name on the lead page.
 *
 * @return array{text: string, class: string}|null
 */
function outcomeOnPage(TestCase $test, object $lead): ?array
{
    $html = $test->get($lead->url)->assertOk()->getContent();
    $found = preg_match_all('/<span class="([^"]*)"[^>]*data-last-call-outcome[^>]*>([^<]*)<\/span>/', $html, $badges, PREG_SET_ORDER);
    expect($found)->toBeLessThan(2);

    return $found === 0 ? null : ['text' => html_entity_decode(trim($badges[0][2])), 'class' => $badges[0][1]];
}

/**
 * What the lead's row of the leads list says about its calls.
 *
 * @return array{chip: string, outcome: ?string, tone: ?string}
 */
function outcomeInList(TestCase $test, string $name): array
{
    $html = $test->get(Desk::APP.'/leads')->assertOk()->getContent();
    $rows = array_values(array_filter(explode('<tr class="ld-row">', $html), fn (string $row) => str_contains($row, '<strong>'.$name.'</strong>')));
    expect($rows)->toHaveCount(1);
    preg_match('/class="ld-attempt-chip[^"]*"[^>]*>([^<]*)<\/button>/', $rows[0], $chip);
    $found = preg_match_all('/<span class="ld-outcome-chip is-([a-z]+)"[^>]*data-last-call-outcome[^>]*>([^<]*)<\/span>/', $rows[0], $badges, PREG_SET_ORDER);
    expect($found)->toBeLessThan(2);

    return [
        'chip' => html_entity_decode(trim($chip[1] ?? '')),
        'outcome' => $found === 0 ? null : html_entity_decode(trim($badges[0][2])),
        'tone' => $found === 0 ? null : $badges[0][1],
    ];
}

// ---------------------------------------------------------------------------------------------
// 1. Each of the 16 outcomes, on the lead page and in the leads list
// ---------------------------------------------------------------------------------------------

test('the lead page names the outcome of the call beside the lead name', function (string $outcome) {
    [, $lead] = outcomeLead($this);
    [, , $tone] = LEAD_OUTCOMES[$outcome];

    outcomeCall($this, $lead, $outcome);

    expect(outcomeOnPage($this, $lead))->toBe(['text' => 'Last call · '.$outcome, 'class' => LEAD_OUTCOME_BADGES[$tone]]);
})->with('lead outcomes');

test('the leads list names the outcome beside the call chip', function (string $outcome) {
    [, $lead] = outcomeLead($this);
    [, $chip, $tone] = LEAD_OUTCOMES[$outcome];

    outcomeCall($this, $lead, $outcome);

    // "Not Picked" and "Rejected" are already the word of the call chip: no second chip repeats them.
    $repeatsChip = $outcome === $chip;
    expect(outcomeInList($this, 'Outcome Client'))->toBe([
        'chip' => '1 call · '.$chip,
        'outcome' => $repeatsChip ? null : $outcome,
        'tone' => $repeatsChip ? null : $tone,
    ]);
})->with('lead outcomes');

test('only Not Picked and Rejected are left without an outcome chip in the leads list', function () {
    $same = array_keys(array_filter(LEAD_OUTCOMES, fn (array $row, string $outcome) => $row[1] === $outcome, ARRAY_FILTER_USE_BOTH));

    expect($same)->toBe(['Rejected', 'Not Picked']);
});

// ---------------------------------------------------------------------------------------------
// 2. The newest call decides
// ---------------------------------------------------------------------------------------------

test('the newest call decides the outcome shown', function (string $first, string $second) {
    [, $lead] = outcomeLead($this);
    [, $chip, $tone] = LEAD_OUTCOMES[$second];

    outcomeCall($this, $lead, $first);
    outcomeCall($this, $lead, $second);

    expect(outcomeOnPage($this, $lead))->toBe(['text' => 'Last call · '.$second, 'class' => LEAD_OUTCOME_BADGES[$tone]]);
    $row = outcomeInList($this, 'Outcome Client');
    expect($row['chip'])->toBe('2 calls · '.$chip)
        ->and($row['outcome'])->toBe($second === $chip ? null : $second)
        ->and($row['tone'])->toBe($second === $chip ? null : $tone);
})->with([
    'not picked, then interested' => ['RNR', 'Interested'],
    'interested, then not picked' => ['Interested', 'RNR'],
    'busy, then call back later' => ['Busy', 'Call Back Later'],
    'call back later, then meeting agreed' => ['Call Back Later', 'Meeting Agreed'],
    'interested, then cancelled' => ['Interested', 'Cancelled'],
    'send more info, then budget mismatch' => ['Send More Info', 'Budget Mismatch'],
    'switched off, then invalid' => ['Switched Off', 'Invalid'],
    'not interested, then interested again' => ['Not Interested', 'Interested'],
    'the same outcome twice' => ['Multiple RNR', 'Multiple RNR'],
    'not picked twice' => ['Not Picked', 'Not Picked'],
]);

test('a third and a fourth call move the outcome each time', function () {
    [, $lead] = outcomeLead($this);

    foreach (['Not Reachable' => 'badge badge-neutral', 'Call Back Later' => 'badge badge-warning', 'Send More Info' => 'badge', 'Not Interested' => 'badge badge-danger'] as $outcome => $class) {
        outcomeCall($this, $lead, $outcome);

        expect(outcomeOnPage($this, $lead))->toBe(['text' => 'Last call · '.$outcome, 'class' => $class])
            ->and(outcomeInList($this, 'Outcome Client')['outcome'])->toBe($outcome);
    }
    expect(outcomeInList($this, 'Outcome Client')['chip'])->toBe('4 calls · Rejected');
});

// ---------------------------------------------------------------------------------------------
// 3. No call, no outcome
// ---------------------------------------------------------------------------------------------

test('a lead that was never called shows no outcome', function (string $work) {
    [$studio, $lead] = outcomeLead($this);

    if ($work === 'a remark') {
        $this->postJson(Desk::APP.'/leads/'.$lead->public_id.'/conversations', ['channel' => 'whatsapp', 'notes' => 'Sent the brochure', 'request_key' => (string) Str::uuid()])->assertOk();
    } elseif ($work === 'a follow-up') {
        $this->postJson(Desk::APP.'/leads/'.$lead->public_id.'/tasks', [
            'kind' => 'follow_up', 'task_type' => 'call', 'starts_at' => now('Asia/Kolkata')->addDay()->format('Y-m-d\TH:i'), 'tz' => 'Asia/Kolkata',
            'assignee' => $studio['sara']->public_id, 'request_key' => (string) Str::uuid(),
        ])->assertSuccessful();
    }

    expect(outcomeOnPage($this, $lead))->toBeNull()
        ->and(outcomeInList($this, 'Outcome Client'))->toBe(['chip' => '0 calls', 'outcome' => null, 'tone' => null]);
    $this->get($lead->url)->assertSee('Not called yet');
})->with(['nothing done yet' => 'nothing', 'only a remark' => 'a remark', 'only a follow-up of type Call' => 'a follow-up']);

// ---------------------------------------------------------------------------------------------
// 4. Every lead its own outcome, for every reader
// ---------------------------------------------------------------------------------------------

test('each lead of the list carries its own outcome', function () {
    [$studio, $first] = outcomeLead($this, 'First Client');
    $second = Desk::lead($studio, 'Second Client', 'sara', 'none');
    $third = Desk::lead($studio, 'Third Client', 'sara', 'none');
    Desk::lead($studio, 'Fourth Client', 'sara', 'none');

    outcomeCall($this, $first, 'Interested');
    outcomeCall($this, $second, 'Switched Off');
    outcomeCall($this, $third, 'Cancelled');

    expect(outcomeInList($this, 'First Client'))->toBe(['chip' => '1 call · Picked', 'outcome' => 'Interested', 'tone' => 'success'])
        ->and(outcomeInList($this, 'Second Client'))->toBe(['chip' => '1 call · Not Picked', 'outcome' => 'Switched Off', 'tone' => 'neutral'])
        ->and(outcomeInList($this, 'Third Client'))->toBe(['chip' => '1 call · Rejected', 'outcome' => 'Cancelled', 'tone' => 'danger'])
        ->and(outcomeInList($this, 'Fourth Client'))->toBe(['chip' => '0 calls', 'outcome' => null, 'tone' => null])
        ->and(outcomeOnPage($this, $first)['text'])->toBe('Last call · Interested')
        ->and(outcomeOnPage($this, $second)['text'])->toBe('Last call · Switched Off')
        ->and(outcomeOnPage($this, $third)['text'])->toBe('Last call · Cancelled');
});

test('everyone who opens the lead reads the same outcome', function (string $reader, string $outcome) {
    [$studio, $lead] = outcomeLead($this);
    outcomeCall($this, $lead, $outcome);

    Desk::as($this, $studio, $reader);

    expect(outcomeOnPage($this, $lead)['text'])->toBe('Last call · '.$outcome)
        ->and(outcomeInList($this, 'Outcome Client')['outcome'])->toBe($outcome);
})->with(['owner', 'mona', 'sara'])->with(['Meeting Agreed', 'Cut the call', 'Budget Mismatch']);

test('another salesperson does not see the lead or its outcome', function () {
    [$studio, $lead] = outcomeLead($this);
    outcomeCall($this, $lead, 'Interested');

    Desk::as($this, $studio, 'sohan');

    $this->get(Desk::APP.'/leads')->assertOk()->assertDontSee('Outcome Client')->assertDontSee('data-last-call-outcome', false);
    expect($this->get($lead->url)->status())->toBeIn([403, 404]);
});

// ---------------------------------------------------------------------------------------------
// 5. Calls saved before the 16 outcomes existed
// ---------------------------------------------------------------------------------------------

test('a call saved by the old call form shows its outcome too', function (string $saved, string $outcome, string $chip, string $tone) {
    [, $lead] = outcomeLead($this);

    $this->postJson(Desk::APP.'/leads/'.$lead->public_id.'/call-outcome', ['outcome' => $saved, 'notes' => 'Old style call', 'request_key' => (string) Str::uuid()])->assertOk();

    expect(outcomeOnPage($this, $lead))->toBe(['text' => 'Last call · '.$outcome, 'class' => LEAD_OUTCOME_BADGES[$tone]])
        ->and(outcomeInList($this, 'Outcome Client'))->toBe([
            'chip' => '1 call · '.$chip, 'outcome' => $outcome === $chip ? null : $outcome, 'tone' => $outcome === $chip ? null : $tone,
        ]);
})->with([
    'connected' => ['connected', 'Connected', 'Picked', 'success'],
    'no answer' => ['no_answer', 'Not Picked', 'Not Picked', 'neutral'],
    'callback requested' => ['callback_requested', 'Call Back Later', 'Follow-up', 'warning'],
    'wrong number' => ['wrong_number', 'Invalid Number', 'Rejected', 'danger'],
]);

test('a call row without a saved result is read from what it does hold', function (?array $details, string $outcome, string $tone) {
    [$studio, $lead] = outcomeLead($this);

    outcomeRow($studio, $lead, $details);

    expect(outcomeOnPage($this, $lead))->toBe(['text' => 'Last call · '.$outcome, 'class' => LEAD_OUTCOME_BADGES[$tone]]);
})->with([
    'empty details' => [[], 'Connected', 'success'],
    'only the outcome word' => [['disposition' => 'Interested'], 'Interested', 'success'],
    'a not connected call without its result' => [['connection' => 'Not connected', 'disposition' => 'RNR'], 'RNR', 'neutral'],
    'a negative call without its result' => [['connection' => 'Connected', 'disposition' => 'Budget Mismatch', 'disposition_kind' => 'negative'], 'Budget Mismatch', 'danger'],
    'cancelled, by its word alone' => [['disposition' => 'Cancelled'], 'Cancelled', 'danger'],
    'call back later, by its word alone' => [['disposition' => 'Call Back Later'], 'Call Back Later', 'warning'],
    'a result word the app does not know' => [['attempt_status' => 'something_else', 'disposition' => 'Interested'], 'Interested', 'success'],
]);

test('a call row holding no details at all still shows a badge and breaks no page', function () {
    [$studio, $lead] = outcomeLead($this);

    outcomeRow($studio, $lead, null);

    expect(outcomeOnPage($this, $lead))->toBe(['text' => 'Last call · Connected', 'class' => 'badge'])
        ->and(outcomeInList($this, 'Outcome Client'))->toBe(['chip' => '1 call · Picked', 'outcome' => 'Connected', 'tone' => 'success']);
});

test('an outcome word holding markup is shown as plain text', function () {
    [$studio, $lead] = outcomeLead($this);

    outcomeRow($studio, $lead, ['attempt_status' => 'picked', 'disposition' => '<img src=x onerror=alert(1)>']);

    $this->get($lead->url)->assertOk()->assertDontSee('<img src=x onerror=alert(1)>', false)->assertSee('Last call · <img src=x onerror=alert(1)>');
    $this->get(Desk::APP.'/leads')->assertOk()->assertDontSee('<img src=x onerror=alert(1)>', false);
});

// ---------------------------------------------------------------------------------------------
// 6. The word and the colour, straight from the journey
// ---------------------------------------------------------------------------------------------

test('every call attempt carries its outcome and colour', function (string $outcome) {
    [$connection, , $tone] = LEAD_OUTCOMES[$outcome];
    $kind = ['success' => 'high', 'warning' => 'retry', 'neutral' => 'retry', 'danger' => 'negative'][$tone];
    $status = ['success' => 'picked', 'warning' => 'follow_up', 'neutral' => 'not_picked', 'danger' => 'rejected'][$tone];

    $attempts = LeadJourney::formatCallAttempts([(object) [
        'details' => json_encode(['connection' => $connection, 'disposition' => $outcome, 'disposition_kind' => $kind, 'attempt_status' => $status]),
        'created_at' => '2026-12-27 06:00:00', 'body' => null,
    ]]);

    expect($attempts)->toHaveCount(1)
        ->and($attempts[0]->outcome)->toBe($outcome)
        ->and($attempts[0]->outcome_tone)->toBe($tone);
})->with('lead outcomes');

test('the four colours cover every way a call can end', function () {
    expect(LeadJourney::OUTCOME_TONES)->toBe(['picked' => 'success', 'follow_up' => 'warning', 'not_picked' => 'neutral', 'rejected' => 'danger'])
        ->and(array_values(array_unique(array_column(LEAD_OUTCOMES, 2))))->toEqualCanonicalizing(array_values(LeadJourney::OUTCOME_TONES));
});

// ---------------------------------------------------------------------------------------------
// 7. What was there before stays
// ---------------------------------------------------------------------------------------------

test('the Last call box and the call history of the lead page keep reading as before', function (string $outcome, string $box) {
    [, $lead] = outcomeLead($this);

    outcomeCall($this, $lead, $outcome);

    $this->get($lead->url)->assertOk()->assertSee($box)->assertSee('Last call · '.$outcome);
})->with([
    ['Interested', 'Picked · Interested'],
    ['Call Back Later', 'Follow-up · Call after 2 hours'],
    ['Busy', 'Not Picked · Busy'],
    ['Cancelled', 'Rejected · Cancelled'],
]);
