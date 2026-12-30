<?php

use App\Domain\Crm\TeamCalls;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, PanelSession::class, EntitlementFixture::class);

/*
 * "Log call" of the BOQ team and the site visit team: picked or not, their own answers and a remark, only for the clients
 * they work for right now. Nothing of the lead of Sales changes by it. Sales, Manager and Owner keep the full panel.
 */
beforeEach(function (): void {
    Queue::fake();
    $this->studio = Desk::studio($this);
});

/** A lead of Sara at a point of its way through the studio. */
function callClient(object $test, string $point): object
{
    $boq = str_starts_with($point, 'boq');
    $lead = Desk::lead($test->studio, 'Asha Verma', 'sara', $boq ? 'request' : 'none');
    DB::table('leads')->where('id', $lead->id)->update(['phone' => '9812345678']);
    if ($boq && $point !== 'boq asked') {
        Desk::give($test->studio, $lead, 'esha');
        $point === 'boq moved to Ekta' && Desk::give($test->studio, $lead, 'ekta');
    }
    str_starts_with($point, 'visit ') && Desk::visitAt($test, $test->studio, $lead, Str::after($point, 'visit '));
    str_ends_with($point, 'archived') && DB::table('leads')->where('id', $lead->id)->update(['archived_at' => now()]);

    return DB::table('leads')->where('id', $lead->id)->first();
}

function teamCall(object $test, object $lead, array $change = [])
{
    return $test->from(Desk::APP.'/clients')->post(Desk::APP.'/team-calls/'.$lead->public_id, $change + [
        'from' => 'boq', 'answer' => 'not_picked', 'not_picked_status' => 'No answer', 'remark' => 'Rang twice', 'request_key' => (string) Str::uuid(),
    ]);
}

function teamCallsOf(object $lead): array
{
    return DB::table('lead_activity')->where('lead_id', $lead->id)->whereIn('kind', [TeamCalls::BOQ, TeamCalls::VISIT])->orderBy('id')->get()->all();
}

it('lets each member log a call only with the clients they work for right now', function (string $point, array $reach): void {
    $lead = callClient($this, $point);
    foreach (['bela', 'esha', 'ekta', 'vik', 'lila'] as $who) {
        Desk::as($this, $this->studio, $who);
        $may = in_array($who, $reach, true);
        $visit = in_array($who, ['vik', 'lila'], true);
        $drawer = $this->get(Desk::APP.'/team-calls/'.$lead->public_id.'?from='.($visit ? 'visits' : 'boq'));
        $may ? $drawer->assertOk()->assertSee($visit ? 'Visit time agreed' : 'Details confirmed')->assertDontSee($visit ? 'Details confirmed' : 'Visit time agreed')->assertDontSee('Budget Mismatch')->assertDontSee('Next follow-up')
            : $drawer->assertNotFound();
        $saved = teamCall($this, $lead, ['from' => $visit ? 'visits' : 'boq', 'remark' => 'By '.$who]);
        $may ? $saved->assertRedirect(Desk::APP.'/clients')->assertSessionHasNoErrors() : $saved->assertNotFound();
    }
    $calls = teamCallsOf($lead);
    expect(array_column($calls, 'body'))->toBe(array_map(fn (string $who): string => 'By '.$who, $reach));
    foreach ($calls as $call) {
        expect($call->kind)->toBe(in_array(Str::after($call->body, 'By '), ['vik', 'lila'], true) ? TeamCalls::VISIT : TeamCalls::BOQ);
    }
})->with([
    'still with Sales' => ['sales only', []],
    'BOQ asked, nobody has it' => ['boq asked', ['bela']],
    'BOQ given to Esha' => ['boq given to Esha', ['bela', 'esha']],
    'BOQ moved from Esha to Ekta' => ['boq moved to Ekta', ['bela', 'ekta']],
    'BOQ lead archived' => ['boq archived', []],
    'visit planned' => ['visit scheduled', ['vik', 'lila']],
    'visit under way' => ['visit started', ['vik', 'lila']],
    'visit sent for review' => ['visit submitted', ['vik', 'lila']],
    'visit approved' => ['visit approved', []],
    'visit cancelled' => ['visit cancelled', []],
]);

it('keeps the lead of Sales as it was: status, follow-ups and the calls of Sales', function (string $answer, string $status): void {
    $lead = callClient($this, 'boq given to Esha');
    $tasks = DB::table('lead_tasks')->where('lead_id', $lead->id)->count();
    Desk::as($this, $this->studio, 'esha');
    teamCall($this, $lead, ['answer' => $answer, $answer.'_status' => $status, 'remark' => null])->assertSessionHasNoErrors();
    $after = DB::table('leads')->where('id', $lead->id)->first();
    [$call] = teamCallsOf($lead);
    expect([$after->status_id, $after->assignee_id, $after->revision])->toBe([$lead->status_id, $lead->assignee_id, $lead->revision])
        ->and(DB::table('lead_tasks')->where('lead_id', $lead->id)->count())->toBe($tasks)
        ->and(DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.call')->count())->toBe(0)
        ->and(json_decode($call->details, true))->toEqual(['picked' => $answer === 'picked', 'status' => $status])
        ->and($call->body)->toBeNull()->and((int) $call->user_id)->toBe((int) $this->studio['esha']->user->id);
})->with([
    ['picked', 'Details confirmed'], ['picked', 'Wants changes'], ['picked', 'Call back later'],
    ['not_picked', 'No answer'], ['not_picked', 'Busy'], ['not_picked', 'Wrong number'],
]);

it('refuses what is not an answer of this team', function (array $change, string $field): void {
    $lead = callClient($this, 'boq given to Esha');
    Desk::as($this, $this->studio, 'esha');
    $input = $change + ['from' => 'boq', 'answer' => 'not_picked', 'not_picked_status' => 'No answer', 'request_key' => (string) Str::uuid()];
    $this->postJson(Desk::APP.'/team-calls/'.$lead->public_id, $input)->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(teamCallsOf($lead))->toBe([]);
})->with([
    'a status of Sales' => [['answer' => 'picked', 'picked_status' => 'Budget Mismatch'], 'picked_status'],
    'a status of the visit team' => [['answer' => 'picked', 'picked_status' => 'Visit time agreed'], 'picked_status'],
    'picked without a status' => [['answer' => 'picked'], 'picked_status'],
    'not picked without a status' => [['not_picked_status' => ''], 'not_picked_status'],
    'no answer at all' => [['answer' => ''], 'answer'],
    'another page' => [['from' => 'leads'], 'from'],
    'a remark that is too long' => [['remark' => str_repeat('a', 2001)], 'remark'],
    'no key' => [['request_key' => 'x'], 'request_key'],
]);

it('saves a call once when the button is pressed twice', function (): void {
    $lead = callClient($this, 'boq given to Esha');
    Desk::as($this, $this->studio, 'esha');
    $key = (string) Str::uuid();
    teamCall($this, $lead, ['request_key' => $key])->assertRedirect();
    teamCall($this, $lead, ['request_key' => $key])->assertRedirect();
    expect(teamCallsOf($lead))->toHaveCount(1);
});

it('keeps everybody else out of the short panel', function (string $who): void {
    $lead = callClient($this, 'boq given to Esha');
    Desk::as($this, $this->studio, $who);
    $this->get(Desk::APP.'/team-calls/'.$lead->public_id)->assertForbidden();
    teamCall($this, $lead)->assertForbidden();
    expect(teamCallsOf($lead))->toBe([]);
})->with(['sara', 'vera']);

it('opens the panel of the member from the call icon of each list', function (string $who, string $page, string $panel): void {
    $lead = callClient($this, str_contains($page, 'visits') ? 'visit scheduled' : 'boq given to Esha');
    Desk::as($this, $this->studio, $who);
    $html = $this->get(Desk::APP.$page)->assertOk()->getContent();
    $team = '/team-calls/'.$lead->url_reference;
    $full = '/leads/'.$lead->url_reference.'/call-outcome';
    expect([str_contains($html, $team), str_contains($html, $full), str_contains($html, 'id="log-call-drawer"')])->toBe([
        'team' => [true, false, true], 'full' => [false, true, true], 'dial' => [false, false, false],
    ][$panel]);
})->with([
    'BOQ Lead, BOQ Builder' => ['bela', '/boqs', 'team'],
    'BOQ Maker, BOQ Builder' => ['esha', '/boqs', 'team'],
    'BOQ Lead, Quotations' => ['bela', '/quotations?lead=none&view=unstarted', 'team'],
    'Owner, BOQ Builder' => ['owner', '/boqs', 'full'],
    'Manager, BOQ Builder' => ['mona', '/boqs', 'full'],
    'viewer, BOQ Builder' => ['vera', '/boqs', 'dial'],
    'visitor, Site Visits' => ['vik', '/site-visits', 'team'],
    'Visitor Lead, Site Visits' => ['lila', '/site-visits', 'team'],
    'Owner, Site Visits' => ['owner', '/site-visits', 'full'],
]);

it('shows the calls to the people who run the lead', function (): void {
    $lead = callClient($this, 'boq given to Esha');
    Desk::as($this, $this->studio, 'esha');
    teamCall($this, $lead, ['answer' => 'picked', 'picked_status' => 'Will send details', 'remark' => 'Sends the plan tonight'])->assertSessionHasNoErrors();
    $this->get(Desk::APP.'/team-calls/'.$lead->public_id)->assertOk()->assertSee('Previous calls (1)')->assertSee('Sends the plan tonight');
    $this->get(Desk::APP.'/boqs/leads/'.$lead->url_reference.'/remarks')->assertOk()->assertSee('BOQ team calls')->assertSee('Sends the plan tonight');
    Desk::as($this, $this->studio, 'owner');
    $this->get(Desk::APP.'/activity-log')->assertOk()->assertSee('BOQ team call')->assertSee('Sends the plan tonight');
    $this->get(Desk::APP.'/leads/'.$lead->url_reference)->assertOk()->assertSee('BOQ team call');
});

it('does not reach a client of another studio', function (): void {
    $lead = callClient($this, 'boq given to Esha');
    $other = Desk::studio($this);
    Desk::as($this, $other, 'bela');
    $this->get(Desk::APP.'/team-calls/'.$lead->public_id)->assertNotFound();
    teamCall($this, $lead)->assertNotFound();
    expect(teamCallsOf($lead))->toBe([]);
});
