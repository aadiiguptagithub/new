<?php

/*
 * The one BOQ card of the lead page, and the only way BOQ is turned on.
 *
 * On one side whoever handles the lead marks that the client said yes; on the other side BOQ is turned on, which
 * gives the lead to the BOQ team. The old "Show in BOQ Builder" switch is gone: nobody, the Owner included, turns
 * BOQ on any other way, and no BOQ is made for a lead whose BOQ is off.
 */

use App\Domain\Boq\BoqTemplateService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/**
 * Every situation a lead's BOQ card can be in:
 * [data-boq-request, BOQ on?, what the "Client said yes" side holds, what the "BOQ" side holds].
 */
const CARD_SITUATIONS = [
    'no visit' => ['ready', false, 'ask how', 'turn on'],
    'no visit required' => ['ready', false, 'ask how', 'turn on'],
    'visit scheduled' => ['waiting', false, 'A site visit is open for this lead. BOQ can be turned on once the visit is submitted and approved.', 'blocked'],
    'visit started' => ['waiting', false, 'A site visit is open for this lead. BOQ can be turned on once the visit is submitted and approved.', 'blocked'],
    'visit waiting for review' => ['waiting', false, 'The site visit is waiting for review. BOQ can be turned on once it is approved.', 'blocked'],
    'follow-up visit asked' => ['waiting', false, 'The reviewer asked for a follow-up visit. BOQ can be turned on once a visit is approved.', 'blocked'],
    'visit cancelled' => ['ready', false, 'ask how', 'turn on'],
    'visit approved, client said yes' => ['ready', false, 'yes on site', 'turn on'],
    'visit approved, client will tell later' => ['ready', false, 'ask how', 'turn on'],
    'visit approved, client said no' => ['ready', false, 'ask how', 'turn on'],
    'lead closed as lost' => ['waiting', false, 'Reopen this closed lead before turning BOQ on.', 'blocked'],
    'BOQ on' => ['open', true, 'marked', 'turn off'],
    'BOQ on, a BOQ made' => ['open', true, 'marked', 'stays on'],
    'listed the old way' => ['waiting', true, 'listed earlier', 'switch off'],
    'listed the old way, a BOQ made' => ['waiting', true, 'listed earlier', 'stays on'],
];

/** A lead of Sara put into the named situation. */
function cardLead(TestCase $test, array $studio, string $situation): object
{
    $lead = Desk::lead($studio, 'Card Lead', 'sara', 'none');
    $turnOn = function () use ($test, $studio, $lead): void {
        Desk::as($test, $studio, 'sara');
        $test->postJson($lead->url.'/boq-request', ['confirmed_via' => 'call', 'remark' => 'Client said: go ahead with the BOQ'])->assertOk();
    };
    $makeBoq = fn () => Desk::inStudio($studio, fn () => app(BoqTemplateService::class)->mutate('create', ['name' => 'Lead BOQ', 'kind' => 'scope',
        'type' => 'project', 'lead' => $lead->public_id, 'request_key' => (string) Str::uuid()]));
    $list = fn () => DB::table('leads')->where('id', $lead->id)->update(['boq_transferred_at' => now()]);
    match ($situation) {
        'no visit' => null,
        'no visit required' => Desk::noVisit($studio, $lead),
        'visit scheduled' => Desk::visitAt($test, $studio, $lead, 'scheduled'),
        'visit started' => Desk::visitAt($test, $studio, $lead, 'started'),
        'visit waiting for review' => Desk::visitAt($test, $studio, $lead, 'submitted'),
        'follow-up visit asked' => Desk::visitAt($test, $studio, $lead, 'needs_follow_up'),
        'visit cancelled' => Desk::visitAt($test, $studio, $lead, 'cancelled'),
        'visit approved, client said yes' => Desk::visitAt($test, $studio, $lead, 'approved'),
        'visit approved, client will tell later' => Desk::visitAt($test, $studio, $lead, 'approved',
            ['boq_answer' => 'later', 'boq_follow_up_at' => now('Asia/Kolkata')->addDays(2)->format('Y-m-d').'T11:30']),
        'visit approved, client said no' => Desk::visitAt($test, $studio, $lead, 'approved', ['boq_answer' => 'no', 'boq_reason' => 'Budget is not ready']),
        'lead closed as lost' => DB::table('leads')->where('id', $lead->id)->update([
            'status_id' => DB::table('lead_statuses')->where('tenant_id', $studio['tenant'])->where('stage', 'closed')->orderBy('id')->value('id')]),
        'BOQ on' => $turnOn(),
        'BOQ on, a BOQ made' => [$turnOn(), $makeBoq()],
        'listed the old way' => $list(),
        'listed the old way, a BOQ made' => [$list(), $makeBoq()],
    };

    return $lead;
}

/** The BOQ cards of a page, each as HTML. */
function cardsOf(TestResponse $page): array
{
    preg_match_all('/<section class="card lead-detail-card ld-pro-card lead-boq-request".*?<\/section>/s', (string) $page->getContent(), $found);

    return $found[0];
}

/** One side of the card ('client' or 'switch') as HTML. */
function cardSide(string $card, string $side): string
{
    $start = strpos($card, 'data-boq-side="'.$side.'"');
    expect($start)->not->toBeFalse();
    $next = $side === 'client' ? strpos($card, 'data-boq-side="switch"') : (strpos($card, 'lead-boq-request-history') ?: strpos($card, 'data-boq-links') ?: strlen($card));

    return substr($card, $start, $next - $start);
}

function cardListed(object $lead): bool
{
    return DB::table('leads')->where('id', $lead->id)->value('boq_transferred_at') !== null;
}

function cardBoqs(object $lead): int
{
    return DB::table('boq_templates')->where('lead_id', $lead->id)->count();
}

dataset('card situations', array_keys(CARD_SITUATIONS));

// ---------------------------------------------------------------------------------------------------------------
// 1. One card, two sides
// ---------------------------------------------------------------------------------------------------------------

test('the lead page has exactly one BOQ card with the two sides, on the overview and on the BOQ tab', function (string $situation, string $tab, string $reader) {
    $studio = Desk::studio($this);
    $lead = cardLead($this, $studio, $situation);
    [$request, $on, $clientSide, $switchSide] = CARD_SITUATIONS[$situation];

    Desk::as($this, $studio, $reader);
    $page = $this->get($lead->url.($tab === 'overview' ? '' : '/commercial'))->assertOk();
    $cards = cardsOf($page);

    expect($cards)->toHaveCount(1);
    $card = $cards[0];
    // The two old cards are gone, and so is the switch.
    $page->assertDontSee('Show in BOQ Builder')->assertDontSee('Send BOQ request')->assertDontSee('Cancel BOQ request')->assertDontSee('role="switch"', false);
    expect($card)->toContain('data-boq-request="'.$request.'"')->toContain('data-boq-on="'.($on ? 'true' : 'false').'"')
        ->toContain($on ? 'BOQ on' : ($request === 'ready' ? 'Ready to turn on' : 'BOQ off'));
    expect(substr_count($card, 'data-boq-side="'))->toBe(2);

    $client = cardSide($card, 'client');
    expect($client)->toContain('Client said yes');
    match ($clientSide) {
        'ask how' => expect($client)->toContain('How did the client confirm?')->toContain('name="confirmed_via" value="call"')->toContain('name="confirmed_via" value="whatsapp"')
            ->toContain('What did the client say?')->toContain('form="lead-boq-on-form"')->not->toContain('data-boq-request-blocker'),
        'yes on site' => expect($client)->toContain('The visit is approved and the client said yes on site')->toContain('Note for the BOQ team')
            ->not->toContain('name="confirmed_via"')->not->toContain('data-boq-request-blocker'),
        'marked' => expect($client)->toContain('Marked by')->toContain('Sara Sales')->toContain('Client said: go ahead with the BOQ')->not->toContain('name="confirmed_via"'),
        'listed earlier' => expect($client)->toContain('put in the BOQ Builder list earlier')->not->toContain('name="confirmed_via"'),
        default => expect($client)->toContain('data-boq-request-blocker')->toContain(e($clientSide))->not->toContain('name="confirmed_via"')->not->toContain('<textarea'),
    };

    $switch = cardSide($card, 'switch');
    expect($switch)->toContain('data-boq-state="'.($on ? 'on' : 'off').'"')->toContain($on ? 'BOQ is on' : 'BOQ is off');
    $mayRemove = $reader !== 'sara';
    match ($switchSide) {
        'turn on' => expect($switch)->toContain('id="lead-boq-on-form"')->toContain('Turn BOQ on')->toContain('/boq-request"')->not->toContain('Turn BOQ off'),
        'blocked' => expect($switch)->toContain('BOQ can be turned on once the step on the left is clear.')->not->toContain('<form')->not->toContain('Turn BOQ on'),
        'turn off' => expect($switch)->toContain('Turn BOQ off')->toContain('/boq-request/cancel"')->toContain('Why is BOQ turned off?')->not->toContain('Turn BOQ on'),
        'stays on' => expect($switch)->toContain('data-boq-stays-on')->toContain('BOQ can no longer be turned off')->not->toContain('<form'),
        'switch off' => $mayRemove
            ? expect($switch)->toContain('Turn BOQ off')->toContain('/boq-transfer"')->toContain('name="transferred" value="0"')->not->toContain('value="1"')
            : expect($switch)->not->toContain('<form')->not->toContain('Turn BOQ off'),
    };
    // The BOQ links and quotations ride on the same card, on the BOQ tab only.
    expect(str_contains($card, 'data-boq-links'))->toBe($tab === 'BOQ tab');
})->with('card situations')->with([
    'the salesperson, overview' => ['overview', 'sara'],
    'Owner, overview' => ['overview', 'owner'],
    'Owner, BOQ tab' => ['BOQ tab', 'owner'],
    'Manager, BOQ tab' => ['BOQ tab', 'mona'],
]);

test('a salesperson has no BOQ tab: their one card is on the overview', function (string $situation) {
    $studio = Desk::studio($this);
    $lead = cardLead($this, $studio, $situation);

    Desk::as($this, $studio, 'sara');
    $this->get($lead->url.'/commercial')->assertForbidden();
    expect(cardsOf($this->get($lead->url)->assertOk()))->toHaveCount(1);
})->with(['no visit', 'visit approved, client said yes', 'BOQ on', 'BOQ on, a BOQ made', 'listed the old way']);

test('the BOQ tab card carries the BOQ links once there is something to open', function (string $situation, bool $boqLink, bool $working) {
    $studio = Desk::studio($this);
    $lead = cardLead($this, $studio, $situation);

    Desk::as($this, $studio, 'owner');
    $card = cardsOf($this->get($lead->url.'/commercial')->assertOk())[0];

    expect(str_contains($card, 'BOQs &amp; versions'))->toBe($boqLink)
        ->and(str_contains($card, 'href="'.$lead->boqUrl.'"'))->toBe($boqLink)
        ->and(str_contains($card, 'Open working BOQ'))->toBe($working)
        ->and($card)->toContain('Schedule quotation')->toContain('Convert to Client unlocks after a sent quotation is marked final.');
})->with([
    'BOQ off' => ['no visit', false, false],
    'BOQ on, nothing made yet' => ['BOQ on', true, false],
    'BOQ on, a BOQ made' => ['BOQ on, a BOQ made', true, true],
    'listed the old way' => ['listed the old way', true, false],
]);

// ---------------------------------------------------------------------------------------------------------------
// 2. Turning BOQ on: one rule for everyone, the Owner included
// ---------------------------------------------------------------------------------------------------------------

test('BOQ is turned on from the card only when the client\'s yes can be marked, for the Owner too', function (string $situation, string $who) {
    $studio = Desk::studio($this);
    $lead = cardLead($this, $studio, $situation);
    [$request, $on] = CARD_SITUATIONS[$situation];

    Desk::as($this, $studio, $who);
    $sent = $this->postJson($lead->url.'/boq-request', ['confirmed_via' => 'whatsapp', 'remark' => 'Client wrote: start the BOQ']);

    if ($request === 'ready') {
        $sent->assertOk();
        expect(cardListed($lead))->toBeTrue()
            ->and(DB::table('lead_boq_requests')->where('lead_id', $lead->id)->where('state', 'open')->count())->toBe(1);
    } else {
        // Blocked, or already on: nothing changes.
        $sent->assertStatus(422)->assertJsonValidationErrors(['boq_request']);
        expect(cardListed($lead))->toBe($on)
            ->and(DB::table('lead_boq_requests')->where('lead_id', $lead->id)->where('state', 'open')->count())->toBe($request === 'open' ? 1 : 0);
    }
})->with('card situations')->with(['sara', 'mona', 'owner']);

test('without a visit the client\'s yes needs how and what; after a yes on site neither is needed', function (string $situation, array $sent, ?string $error) {
    $studio = Desk::studio($this);
    $lead = cardLead($this, $studio, $situation);

    Desk::as($this, $studio, 'owner');
    $response = $this->postJson($lead->url.'/boq-request', $sent);

    $error === null ? $response->assertOk() : $response->assertStatus(422)->assertJsonValidationErrors([$error]);
    expect(cardListed($lead))->toBe($error === null);
})->with([
    'no visit, nothing filled' => ['no visit', [], 'confirmed_via'],
    'no visit, how but not what' => ['no visit', ['confirmed_via' => 'call'], 'remark'],
    'no visit, what but not how' => ['no visit', ['remark' => 'Client said yes'], 'confirmed_via'],
    'no visit, a way that does not exist' => ['no visit', ['confirmed_via' => 'email', 'remark' => 'Client said yes'], 'confirmed_via'],
    'no visit, only spaces as the remark' => ['no visit', ['confirmed_via' => 'call', 'remark' => '    '], 'remark'],
    'no visit, both filled' => ['no visit', ['confirmed_via' => 'call', 'remark' => 'Client said yes'], null],
    'no visit required, nothing filled' => ['no visit required', [], 'confirmed_via'],
    'no visit required, both filled' => ['no visit required', ['confirmed_via' => 'whatsapp', 'remark' => 'Client wrote yes'], null],
    'visit approved with a yes, nothing filled' => ['visit approved, client said yes', [], null],
    'visit approved with a yes, a note only' => ['visit approved, client said yes', ['remark' => 'Wants it by Friday'], null],
    'visit approved, client will tell later: nothing filled' => ['visit approved, client will tell later', [], 'confirmed_via'],
    'visit approved, client will tell later: both filled' => ['visit approved, client will tell later', ['confirmed_via' => 'call', 'remark' => 'Called back: yes'], null],
    'visit approved, client said no: nothing filled' => ['visit approved, client said no', [], 'confirmed_via'],
    'visit approved, client said no: changed their mind' => ['visit approved, client said no', ['confirmed_via' => 'whatsapp', 'remark' => 'Changed their mind'], null],
]);

test('only whoever works the lead turns BOQ on or off', function (string $who, int $status) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Card Lead', 'sara', 'none');

    Desk::as($this, $studio, $who);
    $this->postJson($lead->url.'/boq-request', ['confirmed_via' => 'call', 'remark' => 'Client said yes'])->assertStatus($status);
    expect(cardListed($lead))->toBe($status === 200);

    // The same holds for turning it off.
    DB::table('leads')->where('id', $lead->id)->update(['boq_transferred_at' => null]);
    DB::table('lead_boq_requests')->where('lead_id', $lead->id)->delete();
    Desk::as($this, $studio, 'sara');
    $this->postJson($lead->url.'/boq-request', ['confirmed_via' => 'call', 'remark' => 'Client said yes'])->assertOk();
    Desk::as($this, $studio, $who);
    $this->postJson($lead->url.'/boq-request/cancel', ['reason' => 'Client put it on hold'])->assertStatus($status);
    expect(cardListed($lead))->toBe($status !== 200);
})->with([
    'the lead\'s salesperson' => ['sara', 200],
    'Manager' => ['mona', 200],
    'Owner' => ['owner', 200],
    'another salesperson' => ['sohan', 403],
    'the BOQ Lead, who receives the lead' => ['bela', 403],
    'a BOQ Maker' => ['esha', 403],
    'a read-only viewer' => ['vera', 403],
    'a Site Visitor' => ['vik', 403],
    'a Site Visitor Lead' => ['lila', 403],
]);

// ---------------------------------------------------------------------------------------------------------------
// 3. The old switch address
// ---------------------------------------------------------------------------------------------------------------

test('the old switch address never turns BOQ on, for any role, in any situation, however it is asked', function (string $who, string $situation, mixed $value) {
    $studio = Desk::studio($this);
    $lead = cardLead($this, $studio, $situation);

    Desk::as($this, $studio, $who);
    $response = $this->postJson($lead->url.'/boq-transfer', ['transferred' => $value]);

    expect($response->status())->toBe(in_array($who, ['owner', 'mona'], true) ? 422 : 403)
        ->and(cardListed($lead))->toBeFalse()
        ->and(DB::table('lead_boq_requests')->where('lead_id', $lead->id)->count())->toBe(0);
    if ($response->status() === 422) {
        // A word is not a switch value at all; a real "on" is told where BOQ is turned on now.
        $response->assertJsonValidationErrors(['transferred'])->assertJsonPath('errors.transferred.0', is_string($value) && ! is_numeric($value)
            ? 'The transferred field must be true or false.'
            : 'Turn BOQ on from the BOQ card on the lead page: first mark that the client said yes.');
    }
})->with(['owner', 'mona', 'bela', 'esha', 'sara', 'vera'])
    ->with(['no visit', 'visit scheduled', 'visit waiting for review', 'visit approved, client said yes'])
    ->with(['the number 1' => [1], 'true' => [true], 'the word on' => ['on'], 'the word yes' => ['yes'], 'the text 1' => ['1']]);

test('the old switch address still turns BOQ off for a lead listed the old way, until a BOQ is made', function (string $who, string $situation, int $status, bool $staysOn) {
    $studio = Desk::studio($this);
    $lead = cardLead($this, $studio, $situation);

    Desk::as($this, $studio, $who);
    $this->postJson($lead->url.'/boq-transfer', ['transferred' => 0])->assertStatus($status);

    expect(cardListed($lead))->toBe($staysOn);
})->with([
    'Owner, nothing made yet' => ['owner', 'listed the old way', 302, false],
    'Manager, nothing made yet' => ['mona', 'listed the old way', 302, false],
    'Owner, a BOQ made' => ['owner', 'listed the old way, a BOQ made', 409, true],
    'Manager, a BOQ made' => ['mona', 'listed the old way, a BOQ made', 409, true],
    'Owner, BOQ on through the card with a BOQ made' => ['owner', 'BOQ on, a BOQ made', 409, true],
    'Owner, BOQ already off' => ['owner', 'no visit', 302, false],
    'the salesperson' => ['sara', 'listed the old way', 403, true],
    'the BOQ Lead' => ['bela', 'listed the old way', 403, true],
    'a BOQ Maker' => ['esha', 'listed the old way', 403, true],
]);

// ---------------------------------------------------------------------------------------------------------------
// 4. No BOQ is made while BOQ is off
// ---------------------------------------------------------------------------------------------------------------

dataset('ways to start a BOQ', [
    'the lead\'s own address' => ['lead'],
    'the BOQ module' => ['module'],
    'the template service address' => ['templates'],
    'opening the lead on the desk' => ['open'],
]);

/** Asks for a new BOQ of the lead by one of the app's four ways. */
function cardStartBoq(TestCase $test, object $lead, string $way): TestResponse
{
    $key = ['request_key' => (string) Str::uuid()];

    return match ($way) {
        'lead' => $test->postJson(Desk::APP.'/leads/'.$lead->public_id.'/boq', ['name' => 'Early BOQ'] + $key),
        'module' => $test->postJson($lead->boqUrl, ['name' => 'Early BOQ'] + $key),
        'templates' => $test->postJson(Desk::APP.'/api/v1/boq-templates', ['name' => 'Early BOQ', 'kind' => 'scope', 'type' => 'project', 'lead' => $lead->public_id] + $key),
        'open' => $test->post(Desk::APP.'/boqs/open-lead', ['lead' => $lead->public_id, 'name' => 'Early BOQ']),
    };
}

test('nobody makes a BOQ for a lead whose BOQ is off, by any way', function (string $situation, string $who, string $way) {
    $studio = Desk::studio($this);
    $lead = cardLead($this, $studio, $situation === 'BOQ on, then off' ? 'BOQ on' : $situation);
    if ($situation === 'BOQ on, then off') {
        Desk::as($this, $studio, 'sara');
        $this->postJson($lead->url.'/boq-request/cancel', ['reason' => 'Client put it on hold'])->assertOk();
    }
    Desk::hand($studio['tenant'], (int) $lead->id, (int) $studio['esha']->user->id);

    Desk::as($this, $studio, $who);
    $response = cardStartBoq($this, $lead, $way);

    expect($response->status())->toBeIn([404, 409])
        ->and(cardBoqs($lead))->toBe(0)
        // Asking for a BOQ never turns BOQ on by itself.
        ->and(cardListed($lead))->toBeFalse();
    if ($response->status() === 409) {
        expect($response->json('message'))->toBe('BOQ is not turned on for this lead yet. Turn it on from the BOQ card on the lead page.');
    }
})->with([
    'no visit' => ['no visit'],
    'visit waiting for review' => ['visit waiting for review'],
    'visit approved, BOQ not turned on' => ['visit approved, client said yes'],
    'turned on and off again' => ['BOQ on, then off'],
])->with(['owner', 'mona', 'bela', 'esha'])->with('ways to start a BOQ');

test('once BOQ is on, the BOQ team makes the BOQ by any way', function (string $who, string $way) {
    $studio = Desk::studio($this);
    $lead = cardLead($this, $studio, 'BOQ on');
    Desk::give($studio, $lead, 'esha');

    Desk::as($this, $studio, $who);
    $response = cardStartBoq($this, $lead, $way);

    expect($response->status())->toBeIn([201, 302])
        ->and(cardBoqs($lead))->toBe(1)
        ->and(cardListed($lead))->toBeTrue();
})->with(['owner', 'mona', 'bela', 'esha'])->with('ways to start a BOQ');

test('members without the right to build still cannot start a BOQ when BOQ is on', function (string $who, string $way) {
    $studio = Desk::studio($this);
    $lead = cardLead($this, $studio, 'BOQ on');

    Desk::as($this, $studio, $who);
    $response = cardStartBoq($this, $lead, $way);

    expect($response->status())->toBeIn([403, 404])->and(cardBoqs($lead))->toBe(0);
})->with(['sara', 'vera', 'ekta', 'vik'])->with('ways to start a BOQ');
