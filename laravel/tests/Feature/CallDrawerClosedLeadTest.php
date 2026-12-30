<?php

// A call on a lead that is closed (Lost / Won) or archived.
//
//   Drawer ...... on a closed lead "No follow-up" is the choice already made, on the lead page and in the
//                 drawer loaded from a list row alike: a missed call can then be saved as it is.
//   Lost lead ... a missed call with a follow-up is refused with the reason; without a follow-up it is logged
//                 and the lead stays Lost; a connected, positive call reopens the lead.
//   Archived .... a positive or missed call is refused and nothing is kept.
//   Remark ...... 4000 characters at most.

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
 * A studio with one lead handled by Sara (signed in), moved to the given status.
 *
 * @return array{0: array<string, mixed>, 1: object}
 */
function closedCallLead(TestCase $test, string $statusCode): array
{
    $studio = Desk::studio($test);
    $lead = Desk::lead($studio, 'Closed Call Client', 'sara', 'none');
    $status = DB::table('lead_statuses')->where('tenant_id', $lead->tenant_id)->where('code', $statusCode)->value('id');
    expect($status)->not->toBeNull();
    DB::table('leads')->where('id', $lead->id)->update(['status_id' => $status]);
    Desk::as($test, $studio, 'sara');

    return [$studio, $lead];
}

/**
 * @param  array<string, mixed>  $fields
 */
function closedCall(TestCase $test, object $lead, array $fields): TestResponse
{
    return $test->postJson(Desk::APP.'/leads/'.$lead->public_id.'/call-outcome', $fields + [
        'connection' => 'Connected', 'disposition' => 'Interested', 'notes' => 'Spoke about a 3BHK interior',
        'follow_up_preset' => 'none', 'request_key' => (string) Str::uuid(),
    ]);
}

function closedCallCount(object $lead): int
{
    return DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.call')->count();
}

function closedCallStatus(object $lead): string
{
    return (string) DB::table('leads')->join('lead_statuses', 'lead_statuses.id', '=', 'leads.status_id')->where('leads.id', $lead->id)->value('lead_statuses.code');
}

dataset('status and first follow-up choice', [
    'new lead' => ['new', '2h'],
    'contacted lead' => ['contacted', '2h'],
    'qualified lead' => ['qualified', '2h'],
    'lost lead' => ['lost', 'none'],
    'won lead' => ['won', 'none'],
]);

test('the call drawer of the lead page starts on "No follow-up" only for a closed lead', function (string $status, string $preset) {
    [, $lead] = closedCallLead($this, $status);

    $this->get($lead->url)->assertOk()
        ->assertSee('name="follow_up_preset" value="'.$preset.'"', false)
        ->assertDontSee('name="follow_up_preset" value="'.($preset === 'none' ? '2h' : 'none').'"', false);
})->with('status and first follow-up choice');

test('the call drawer loaded from a list row starts on the same follow-up choice as the lead page', function (string $status, string $preset) {
    [, $lead] = closedCallLead($this, $status);

    foreach (['leads', 'followups', 'work', 'worked'] as $from) {
        $this->get(Desk::APP.'/leads/'.$lead->public_id.'/call-outcome?from='.$from)->assertOk()
            ->assertSee('name="follow_up_preset" value="'.$preset.'"', false);
    }
})->with('status and first follow-up choice');

dataset('missed outcomes', ['Not Picked', 'RNR', 'Busy', 'Cut the call', 'Not Reachable', 'Switched Off', 'Multiple RNR']);

test('a missed call on a lost lead is logged without a follow-up and the lead stays Lost', function (string $outcome) {
    [, $lead] = closedCallLead($this, 'lost');

    closedCall($this, $lead, ['connection' => 'Not connected', 'disposition' => $outcome, 'notes' => null])->assertOk();

    expect(closedCallCount($lead))->toBe(1)->and(closedCallStatus($lead))->toBe('lost')
        ->and(DB::table('lead_tasks')->where('lead_id', $lead->id)->count())->toBe(0);
})->with('missed outcomes');

test('a missed call with a follow-up on a lost lead is refused with the reason and nothing is kept', function (string $preset) {
    [, $lead] = closedCallLead($this, 'lost');

    closedCall($this, $lead, ['connection' => 'Not connected', 'disposition' => 'RNR', 'follow_up_preset' => $preset,
        'follow_up_custom' => $preset === 'custom' ? now('Asia/Kolkata')->addDays(2)->format('Y-m-d\TH:i') : null])
        ->assertStatus(422)->assertJsonPath('errors.disposition.0', 'Reopen this lost lead before scheduling work, or log the missed call without a follow-up.');

    expect(closedCallCount($lead))->toBe(0)->and(closedCallStatus($lead))->toBe('lost')
        ->and(DB::table('lead_tasks')->where('lead_id', $lead->id)->count())->toBe(0);
})->with(['1h', '2h', 'tomorrow', '2d', '3d', 'next', 'custom']);

test('a connected positive call reopens a lost lead and plans the follow-up as a reminder', function (string $outcome, string $preset) {
    [, $lead] = closedCallLead($this, 'lost');

    closedCall($this, $lead, ['disposition' => $outcome, 'follow_up_preset' => $preset])->assertOk();

    $tasks = DB::table('lead_tasks')->where('lead_id', $lead->id)->get();
    expect(closedCallCount($lead))->toBe(1)->and(closedCallStatus($lead))->toBe('contacted')
        ->and($tasks)->toHaveCount($preset === 'none' ? 0 : 1);
    foreach ($tasks as $task) {
        expect($task->kind)->toBe('follow_up')->and($task->location)->toBeNull()->and($task->state)->toBe('open');
    }
})->with([
    'Interested, tomorrow' => ['Interested', 'tomorrow'],
    'Meeting Agreed, in 2 days' => ['Meeting Agreed', '2d'],
    'Send More Info, next week' => ['Send More Info', 'next'],
    'Call Back Later, in 3 days' => ['Call Back Later', '3d'],
    'Interested, no follow-up' => ['Interested', 'none'],
]);

test('a rejecting call on a lost lead is logged and the lead stays Lost', function (string $connection, string $outcome) {
    [, $lead] = closedCallLead($this, 'lost');

    closedCall($this, $lead, ['connection' => $connection, 'disposition' => $outcome])->assertOk();

    expect(closedCallCount($lead))->toBe(1)->and(closedCallStatus($lead))->toBe('lost');
})->with([
    ['Connected', 'Not Interested'], ['Connected', 'Budget Mismatch'], ['Connected', 'Cancelled'], ['Connected', 'Rejected'], ['Not connected', 'Invalid'],
]);

test('a call that is not a rejection is refused on an archived lead and nothing is kept', function (string $connection, string $outcome, string $preset) {
    [, $lead] = closedCallLead($this, 'contacted');
    DB::table('leads')->where('id', $lead->id)->update(['archived_at' => now()]);

    closedCall($this, $lead, ['connection' => $connection, 'disposition' => $outcome, 'follow_up_preset' => $preset])
        ->assertStatus(422)->assertJsonPath('errors.disposition.0', 'Restore this archived lead before logging a new call.');

    expect(closedCallCount($lead))->toBe(0)->and(closedCallStatus($lead))->toBe('contacted')
        ->and(DB::table('lead_tasks')->where('lead_id', $lead->id)->count())->toBe(0);
})->with([
    ['Connected', 'Interested', 'tomorrow'], ['Connected', 'Meeting Agreed', 'none'], ['Connected', 'Call Back Later', '2h'],
    ['Not connected', 'RNR', 'none'], ['Not connected', 'Switched Off', 'tomorrow'],
]);

test('the call remark takes 4000 characters and no more', function (int $length, bool $saved) {
    [, $lead] = closedCallLead($this, 'new');

    $response = closedCall($this, $lead, ['notes' => str_repeat('क', $length)]);

    $saved ? $response->assertOk() : $response->assertStatus(422)->assertJsonValidationErrors(['notes']);
    expect(closedCallCount($lead))->toBe($saved ? 1 : 0);
    if ($saved) {
        expect(mb_strlen((string) DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.call')->value('body')))->toBe($length);
    }
})->with([[1, true], [3999, true], [4000, true], [4001, false], [9000, false]]);

test('the visit decision of a call is one choice, only on a connected positive call', function (array $fields, string $field) {
    [, $lead] = closedCallLead($this, 'new');

    closedCall($this, $lead, $fields)->assertStatus(422)->assertJsonValidationErrors([$field]);

    expect(closedCallCount($lead))->toBe(0)->and(DB::table('lead_tasks')->where('lead_id', $lead->id)->count())->toBe(0);
})->with([
    'visit and no visit together' => [['schedule_site_visit' => 1, 'no_site_visit' => 1, 'visit_starts_at' => '2031-01-10T11:00', 'visit_location' => 'Flat 4'], 'no_site_visit'],
    'no visit on a missed call' => [['connection' => 'Not connected', 'disposition' => 'RNR', 'no_site_visit' => 1], 'no_site_visit'],
    'no visit on a rejecting call' => [['disposition' => 'Rejected', 'no_site_visit' => 1], 'no_site_visit'],
    'visit on a missed call' => [['connection' => 'Not connected', 'disposition' => 'Busy', 'schedule_site_visit' => 1, 'visit_starts_at' => '2031-01-10T11:00', 'visit_location' => 'Flat 4'], 'schedule_site_visit'],
    'visit on a rejecting call' => [['disposition' => 'Cancelled', 'schedule_site_visit' => 1, 'visit_starts_at' => '2031-01-10T11:00', 'visit_location' => 'Flat 4'], 'schedule_site_visit'],
    'visit without a location' => [['schedule_site_visit' => 1, 'visit_starts_at' => '2031-01-10T11:00'], 'visit_location'],
    'visit and BOQ confirmation together' => [['schedule_site_visit' => 1, 'boq_confirmed' => 1, 'visit_starts_at' => '2031-01-10T11:00', 'visit_location' => 'Flat 4'], 'boq_confirmed'],
    'BOQ confirmation on a missed call' => [['connection' => 'Not connected', 'disposition' => 'RNR', 'boq_confirmed' => 1], 'boq_confirmed'],
    'BOQ confirmation without a remark' => [['boq_confirmed' => 1, 'no_site_visit' => 1, 'disposition' => 'Call Back Later', 'notes' => ''], 'notes'],
]);
