<?php

// Where a lead stands with its quotations, as Sales reads it on the lead page and in the lead list.
//  1. The journey of a lead follows the quotation that speaks for it: the final one, else the one still in play
//     (a draft or one with the client), else the newest. A refused V2 never hides the V1 the client took after all.
//  2. What the client agreed to stays "final", whatever is changed in the working BOQ afterwards.
//  3. The "Quotation" filter of the lead list lists a lead under the same quotation the journey shows.
// Every rule is checked with several cases; the expected result of each case is written out in its dataset.

use App\Domain\Crm\LeadJourney;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** Every story of the fixture: [what the journey shows, the "Quotation" filter values that list the lead]. */
const STANDING_BY_STORY = [
    'V1 with the client' => ['sent', ['sent']],
    'V1 final' => ['final', ['accepted', 'final']],
    'V1 refused' => ['rejected', ['rejected']],
    'V1 final, BOQ changed afterwards' => ['final', ['accepted', 'final']],
    'V2 waiting for review' => ['revised', ['draft', 'revised']],
    'V2 sent back' => ['revised', ['draft', 'revised']],
    'V2 approved, not sent' => ['revised', ['draft', 'revised']],
    'V2 with the client' => ['sent', ['sent', 'revised']],
    'V2 refused' => ['rejected', ['rejected', 'revised']],
    'V2 final' => ['final', ['accepted', 'final']],
    'V2 refused, V1 open again' => ['sent', ['sent']],
    'V2 refused, V1 taken after all' => ['final', ['accepted', 'final']],
    'V1 refused, V2 being reviewed' => ['revised', ['draft', 'revised']],
];

/** One dataset row per story: the story and one of its two expectations. */
function standingCases(int $part): array
{
    return array_map(fn (string $story): array => [$story, STANDING_BY_STORY[$story][$part]], array_combine(array_keys(STANDING_BY_STORY), array_keys(STANDING_BY_STORY)));
}

/** What the journey of the lead says today. */
function standingJourney(array $studio, object $lead): object
{
    return Desk::inStudio($studio, fn () => app(LeadJourney::class)->forLeads([$lead->id])->get($lead->id));
}

/** @return list<string> the leads the list shows under one value of the "Quotation" filter, as the Owner */
function standingListed(TestCase $test, array $studio, string $filter): array
{
    Desk::as($test, $studio, 'owner');
    $names = collect($test->getJson(Desk::APP.'/api/v1/leads?quotation='.$filter)->assertOk()->json('data'))->pluck('name')->all();
    sort($names);

    return $names;
}

// ---------------------------------------------------------------- 1. the journey

it('shows on the journey the quotation that speaks for the lead', function (string $story, string $state): void {
    [$studio, $lead, $current] = Desk::story($this, $story);

    $journey = standingJourney($studio, $lead);
    $step = LeadJourney::indicators($journey)[3];

    expect($step['state'])->toBe($state)
        ->and($journey->latest_quotation_number)->toBe($current->number)
        ->and($journey->latest_quotation_status)->toBe($current->status);
    // Sales reads the same words on the lead page.
    Desk::as($this, $studio, 'sara');
    $this->get(Desk::APP.'/leads/'.$lead->url_reference)->assertOk()->assertSee($step['label']);
})->with(standingCases(0));

it('calls a BOQ edit a revision only while no quotation carries it', function (string $story, bool $edit, string $state): void {
    [$studio, $lead, $current] = Desk::story($this, $story);
    $boq = ['scope' => DB::table('boq_templates')->where('id', $current->template_id)->value('public_id')];
    if ($edit) {
        Desk::editBoq($studio, $boq);
    }

    expect(LeadJourney::indicators(standingJourney($studio, $lead))[3]['state'])->toBe($state);
})->with([
    'sent, BOQ untouched' => ['V1 with the client', false, 'sent'],
    'sent, BOQ edited after it' => ['V1 with the client', true, 'revised'],
    'refused, BOQ edited after it' => ['V1 refused', true, 'revised'],
    'final, BOQ edited after it' => ['V1 final', true, 'final'],
    'V2 final, BOQ edited after it' => ['V2 final', true, 'final'],
    'V1 open again: the edits are the ones V2 carried' => ['V2 refused, V1 open again', false, 'sent'],
    'V1 open again, BOQ edited once more' => ['V2 refused, V1 open again', true, 'revised'],
    'V1 taken after all, BOQ edited once more' => ['V2 refused, V1 taken after all', true, 'final'],
]);

it('keeps a final quotation final in the journey, whatever else is known of the lead', function (array $facts, string $state, string $project): void {
    $row = (object) ($facts + ['boqs' => 1, 'latest_quotation_status' => 'accepted', 'latest_quotation_is_final' => true]);

    expect(LeadJourney::indicators($row)[3]['state'])->toBe($state)
        ->and(LeadJourney::indicators($row)[4]['state'])->toBe($project);
})->with([
    'final' => [[], 'final', 'pending'],
    'final, BOQ edited afterwards' => [['boq_changed_since_quote' => true], 'final', 'pending'],
    'final, it was itself a revision' => [['latest_quotation_revised' => true], 'final', 'pending'],
    'final, revision and later edits' => [['latest_quotation_revised' => true, 'boq_changed_since_quote' => true], 'final', 'pending'],
    'final and the project is made' => [['converted' => 1], 'final', 'converted'],
    'final, project made, BOQ edited afterwards' => [['converted' => 1, 'boq_changed_since_quote' => true], 'final', 'converted'],
    'accepted but not marked final: an edit is a revision' => [['latest_quotation_is_final' => false, 'boq_changed_since_quote' => true], 'revised', 'pending'],
    'sent, BOQ edited afterwards' => [['latest_quotation_status' => 'sent', 'latest_quotation_is_final' => false, 'boq_changed_since_quote' => true], 'revised', 'pending'],
    'sent, project made, BOQ edited afterwards' => [['latest_quotation_status' => 'sent', 'latest_quotation_is_final' => false, 'boq_changed_since_quote' => true, 'converted' => 1], 'sent', 'converted'],
]);

// ---------------------------------------------------------------- 2. the lead list filter

it('lists a lead under the quotation that speaks for it', function (string $story, array $filters): void {
    [$studio, $lead] = Desk::story($this, $story);
    // A second lead nobody has quoted: it belongs under "No quotation" and nowhere else.
    Desk::lead($studio, 'Bare Lead');

    foreach (['none', 'draft', 'send_queued', 'sent', 'accepted', 'rejected', 'superseded', 'final', 'revised'] as $filter) {
        $expected = match (true) {
            $filter === 'none' => ['Bare Lead'],
            in_array($filter, $filters, true) => [$lead->name],
            default => [],
        };
        expect(standingListed($this, $studio, $filter))->toBe($expected, "filter [{$filter}]");
    }
})->with(standingCases(1));

it('lists a lead whose BOQ was edited after its quotation as revised, unless that quotation is final', function (string $story, bool $revised): void {
    [$studio, $lead, $current] = Desk::story($this, $story);
    Desk::editBoq($studio, ['scope' => DB::table('boq_templates')->where('id', $current->template_id)->value('public_id')]);

    expect(standingListed($this, $studio, 'revised'))->toBe($revised ? [$lead->name] : []);
})->with([
    'sent' => ['V1 with the client', true],
    'refused' => ['V1 refused', true],
    'V1 open again' => ['V2 refused, V1 open again', true],
    'final' => ['V1 final', false],
    'V2 final' => ['V2 final', false],
    'V1 taken after all' => ['V2 refused, V1 taken after all', false],
]);

it('has an expected journey and filter for every story the fixture can tell', function (): void {
    expect(array_keys(STANDING_BY_STORY))->toBe(Desk::STORIES);
});

it('shows a Sales member the same filter result for their own leads only', function (string $story, string $filter): void {
    [$studio, $lead] = Desk::story($this, $story);
    // Sohan handles another lead with a final quotation of his own; Sara must not see it.
    $other = Desk::lead($studio, 'Sohan Lead', 'sohan');
    Desk::give($studio, $other, 'ekta');
    Desk::setQuote($studio, Desk::quote($studio, Desk::boq($studio, $other, 'ekta'), 'ekta'), $filter === 'final' ? 'accepted' : 'sent');

    Desk::as($this, $studio, 'sara');
    $mine = collect($this->getJson(Desk::APP.'/api/v1/leads?quotation='.$filter)->assertOk()->json('data'))->pluck('name')->all();

    expect($mine)->toBe([$lead->name]);
})->with([
    'final after V2 was refused' => ['V2 refused, V1 taken after all', 'final'],
    'final' => ['V1 final', 'final'],
    'with the client again' => ['V2 refused, V1 open again', 'sent'],
    'with the client' => ['V1 with the client', 'sent'],
]);
