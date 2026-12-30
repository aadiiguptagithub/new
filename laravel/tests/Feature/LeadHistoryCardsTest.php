<?php

// The hover cards of the leads list.
//
//   Calls ..... the newest five calls, newest first, then "View more" to the call history of the lead page.
//   Remarks ... the newest five remarks (notes and call remarks together), newest first, then "View more" to the
//               remarks of the lead page. "Add remark" stays in the cell, with or without a card.
//
// "View more (+N)" says how many are not in the card. Each rule is checked with several cases.

use App\Domain\Crm\LeadJourney;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const CARDS_URL = 'http://app.atelier.test/leads';

/** Saves one call or remark on the lead; entries are written one minute apart, in the order of the calls to this function. */
function cardEntry(object $lead, string $kind, ?string $body, array $details = []): void
{
    static $minute = 0;
    DB::table('lead_activity')->insert(['tenant_id' => $lead->tenant_id, 'lead_id' => $lead->id, 'kind' => $kind, 'body' => $body,
        'details' => json_encode($details), 'created_at' => now()->subDays(3)->addMinutes(++$minute)]);
}

function cardCall(object $lead, ?string $remark = null): void
{
    cardEntry($lead, 'lead.call', $remark, ['connection' => 'Not connected', 'disposition' => 'RNR', 'attempt_status' => 'not_picked']);
}

function cardNote(object $lead, string $text, string $channel = 'whatsapp'): void
{
    cardEntry($lead, 'lead.conversation', $text, ['channel' => $channel]);
}

/** The HTML of one card of the list ("Call attempts for …" / "Remarks for …"), or null when the lead has none. */
function historyCard(string $html, string $label): ?string
{
    $from = strpos($html, 'aria-label="'.e($label).'"');
    if ($from === false) {
        return null;
    }

    return substr($html, $from, strpos($html, '</a>', $from) - $from + 4);
}

/** @return array{0: array<string, mixed>, 1: object} */
function historyLead(TestCase $test, string $name = 'Card Client'): array
{
    $studio = Desk::studio($test);
    $lead = Desk::lead($studio, $name, 'sara', 'none');
    $lead = DB::table('leads')->where('id', $lead->id)->first();
    Desk::as($test, $studio, 'sara');

    return [$studio, $lead];
}

function cardsPage(TestCase $test): string
{
    return $test->get(CARDS_URL)->assertOk()->getContent();
}

it('shows at most the newest five calls, newest first, and how many more there are', function (int $calls, array $shown, string $more): void {
    [, $lead] = historyLead($this);
    for ($i = 0; $i < $calls; $i++) {
        cardCall($lead);
    }

    $card = historyCard(cardsPage($this), 'Call attempts for Card Client');

    expect($card)->toContain('Call Attempts ('.$calls.')')
        ->and(substr_count($card, 'class="ld-vtip-item"'))->toBe(count($shown))
        ->and(preg_match_all('/<strong>(\d+\w\w) Call/', $card, $found))->toBe(count($shown))
        ->and($found[1])->toBe($shown)
        ->and($card)->toContain('tab=conversation#lead-call-history">'.$more.'</a>');
})->with([
    'one call' => [1, ['1st'], 'View more'],
    'two calls' => [2, ['2nd', '1st'], 'View more'],
    'four calls' => [4, ['4th', '3rd', '2nd', '1st'], 'View more'],
    'five calls' => [5, ['5th', '4th', '3rd', '2nd', '1st'], 'View more'],
    'six calls' => [6, ['6th', '5th', '4th', '3rd', '2nd'], 'View more (+1)'],
    'twelve calls' => [12, ['12th', '11th', '10th', '9th', '8th'], 'View more (+7)'],
]);

it('shows at most the newest five remarks, newest first, and how many more there are', function (int $notes, int $shown, string $more): void {
    [, $lead] = historyLead($this);
    for ($i = 1; $i <= $notes; $i++) {
        cardNote($lead, 'Note number '.$i.'.');
    }

    $html = cardsPage($this);
    $card = historyCard($html, 'Remarks for Card Client');

    expect($card)->toContain('Remarks ('.$notes.')')
        ->and(preg_match_all('/Note number (\d+)\./', $card, $found))->toBe($shown)
        ->and(array_map(intval(...), $found[1]))->toBe(range($notes, $notes - $shown + 1))
        ->and($card)->toContain('tab=conversation#lead-remarks">'.$more.'</a>')
        ->and($html)->toContain('<p class="ld-remark-snippet">Note number '.$notes.'.</p>')
        ->and($html)->toContain('<span>Add remark</span>');
})->with([
    'one' => [1, 1, 'View more'],
    'two' => [2, 2, 'View more'],
    'four' => [4, 4, 'View more'],
    'five' => [5, 5, 'View more'],
    'six' => [6, 5, 'View more (+1)'],
    'nine' => [9, 5, 'View more (+4)'],
]);

it('has no remark card but keeps the add button when nothing was written', function (string $work): void {
    [, $lead] = historyLead($this);
    match ($work) {
        'nothing' => null,
        'calls without a remark' => [cardCall($lead), cardCall($lead, '')],
        'a blank call remark' => cardCall($lead, '   '),
        'another kind of entry' => cardEntry($lead, 'lead.pipeline', 'Not a remark.'),
    };

    $html = cardsPage($this);

    expect(historyCard($html, 'Remarks for Card Client'))->toBeNull()
        ->and($html)->toContain('<span>+ Add remark</span>')->toContain('data-remark-lead="Card Client"')
        ->and($html)->not->toContain('Not a remark.');
})->with(['nothing', 'calls without a remark', 'a blank call remark', 'another kind of entry']);

it('puts notes and call remarks into one list by time', function (array $entries, array $expected, int $total): void {
    [, $lead] = historyLead($this);
    foreach ($entries as [$type, $text]) {
        $type === 'call' ? cardCall($lead, $text) : cardNote($lead, (string) $text);
    }

    $card = historyCard(cardsPage($this), 'Remarks for Card Client');
    preg_match_all('/<span class="ld-vtip-text">([^<]+)<.*?<span class="ld-vtip-badge is-pending">([^<]+)</s', $card, $found, PREG_SET_ORDER);

    expect(array_map(fn (array $row): string => $row[2].': '.$row[1], $found))->toBe($expected)
        ->and($card)->toContain('Remarks ('.$total.')');
})->with([
    'a call remark after a note' => [[['note', 'A'], ['call', 'B']], ['Call: B', 'WhatsApp: A'], 2],
    'a silent call is left out' => [[['note', 'A'], ['call', null], ['note', 'C']], ['WhatsApp: C', 'WhatsApp: A'], 2],
    // Every call of the lead is loaded for the call card; the old ones must not push a newer note out.
    'old call remarks never replace newer notes' => [
        [['call', 'old 1'], ['call', 'old 2'], ['call', 'old 3'], ['note', 'n1'], ['note', 'n2'], ['note', 'n3'], ['note', 'n4'], ['note', 'n5']],
        ['WhatsApp: n5', 'WhatsApp: n4', 'WhatsApp: n3', 'WhatsApp: n2', 'WhatsApp: n1'], 8],
    'the newest five of a mix' => [
        [['note', 'n1'], ['call', 'c1'], ['note', 'n2'], ['call', 'c2'], ['note', 'n3'], ['call', 'c3'], ['call', 'c4']],
        ['Call: c4', 'Call: c3', 'WhatsApp: n3', 'Call: c2', 'WhatsApp: n2'], 7],
]);

it('names the channel of a remark the same way in the card and on the lead page', function (string $channel, string $label): void {
    [, $lead] = historyLead($this);
    cardNote($lead, 'Channel check.', $channel);

    expect(historyCard(cardsPage($this), 'Remarks for Card Client'))->toContain('<span class="ld-vtip-badge is-pending">'.$label.'</span>');
    $this->followingRedirects()->get(CARDS_URL.'/'.$lead->public_id.'?tab=conversation')->assertOk()->assertSee('<span class="ld-channel-pill">'.$label.'</span>', false);
})->with([['phone', 'Call'], ['whatsapp', 'WhatsApp'], ['email', 'Email'], ['meeting', 'Site visit'], ['other', 'Internal note'], ['sms', 'Sms']]);

it('shows typed text as text and shortens a long remark', function (string $text, string $shown, string $absent): void {
    [, $lead] = historyLead($this);
    cardNote($lead, $text);

    expect(historyCard(cardsPage($this), 'Remarks for Card Client'))->toContain($shown)->not->toContain($absent);
})->with([
    'script tag' => ['<script>alert(1)</script>', '&lt;script&gt;alert(1)&lt;/script&gt;', '<script>'],
    'Hindi and emoji' => ['कल कॉल करना 📞', 'कल कॉल करना 📞', '&#'],
    'long text' => [str_repeat('a', 159).'bcd', str_repeat('a', 159).'b...', 'bcd'],
]);

it('never mixes the history of two leads', function (): void {
    [$studio, $first] = historyLead($this, 'First Client');
    $second = DB::table('leads')->where('id', Desk::lead($studio, 'Second Client', 'sara', 'none')->id)->first();
    foreach (range(1, 6) as $i) {
        cardNote($first, 'First says '.$i);
        cardNote($second, 'Second says '.$i);
        cardCall($first);
    }
    cardCall($second);

    $html = cardsPage($this);

    expect(historyCard($html, 'Remarks for First Client'))->toContain('First says 6', 'First says 2', 'View more (+1)')->not->toContain('Second says')
        ->and(historyCard($html, 'Remarks for Second Client'))->toContain('Second says 6', 'Second says 2', 'View more (+1)')->not->toContain('First says')
        ->and(historyCard($html, 'Call attempts for First Client'))->toContain('Call Attempts (6)')
        ->and(historyCard($html, 'Call attempts for Second Client'))->toContain('Call Attempts (1)');
});

it('opens the full history from "View more"', function (string $card, string $anchor): void {
    [, $lead] = historyLead($this);
    foreach (range(1, 7) as $i) {
        cardCall($lead);
        cardNote($lead, 'Kept note '.$i.'.');
    }

    preg_match('/<a class="ld-vtip-more" href="([^"]+)"/', (string) historyCard(cardsPage($this), $card), $link);
    $url = html_entity_decode($link[1]);
    expect($url)->toEndWith('#'.$anchor);

    $page = $this->get(Str::before($url, '#'))->assertOk()->assertSee('id="'.$anchor.'"', false)->assertSee('7 calls logged');
    foreach (range(1, 7) as $i) {
        $page->assertSee('Kept note '.$i.'.');
    }
})->with([['Call attempts for Card Client', 'lead-call-history'], ['Remarks for Card Client', 'lead-remarks']]);

it('adds a remark from the list and shows it on top of the card', function (string $channel): void {
    [, $lead] = historyLead($this);
    foreach (range(1, 5) as $i) {
        cardNote($lead, 'Earlier '.$i.'.');
    }

    $this->post(CARDS_URL.'/'.$lead->public_id.'/conversations', ['channel' => $channel, 'notes' => 'Just added.', 'from_list' => 1,
        'request_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();

    $card = historyCard(cardsPage($this), 'Remarks for Card Client');
    preg_match_all('/<span class="ld-vtip-text">([^<]+)</', $card, $found);
    expect($found[1])->toBe(['Just added.', 'Earlier 5.', 'Earlier 4.', 'Earlier 3.', 'Earlier 2.'])
        ->and($card)->toContain('Remarks (6)')->toContain('View more (+1)');
})->with(['phone', 'whatsapp', 'other']);

it('reads the history of many leads with the same number of queries as of one', function (): void {
    [$studio, $lead] = historyLead($this);
    $ids = [$lead->id];
    foreach (range(1, 6) as $i) {
        $ids[] = Desk::lead($studio, 'Many '.$i, 'sara', 'none')->id;
    }
    foreach ($ids as $id) {
        foreach (range(1, 8) as $i) {
            cardNote((object) ['tenant_id' => $lead->tenant_id, 'id' => $id], 'Note '.$i);
        }
    }
    $count = fn (array $of): int => Desk::inStudio($studio, function () use ($of): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $rows = app(LeadJourney::class)->forLeads($of);
        DB::disableQueryLog();
        expect($rows)->toHaveCount(count($of))->each(fn ($row) => $row->recent_remarks->toHaveCount(5)->and($row->value->remarks_count)->toBe(8));

        return count(DB::getQueryLog());
    });

    expect($count($ids))->toBe($count([$lead->id]));
});
