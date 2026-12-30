<?php

// The call drawer, option by option: all 16 call statuses and all 8 follow-up choices.
// The expected result of each option is written out here on purpose, apart from the code it checks.

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\WorkspaceSettings;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const CALL_APP = 'http://app.atelier.test';

/**
 * What each group of call statuses must do.
 *  positive: client picked up and is interested    callback: client picked up, call again later
 *  missed:   client did not pick up                rejected: lead is closed as Lost
 */
const CALL_GROUPS = [
    'positive' => ['stage' => 'contacted', 'attempt' => 'picked', 'follow_up' => true, 'remark_required' => true, 'visit' => true],
    'callback' => ['stage' => 'contacted', 'attempt' => 'follow_up', 'follow_up' => true, 'remark_required' => false, 'visit' => true],
    'missed' => ['stage' => 'new', 'attempt' => 'not_picked', 'follow_up' => true, 'remark_required' => false, 'visit' => false],
    'rejected' => ['stage' => 'lost', 'attempt' => 'rejected', 'follow_up' => false, 'remark_required' => false, 'visit' => false],
];

/** The 16 chips of "1. Call status": tab, chip, group. */
const CALL_STATUSES = [
    'Interested' => ['Connected', 'Interested', 'positive'],
    'Meeting Agreed' => ['Connected', 'Meeting Agreed', 'positive'],
    'Send More Info' => ['Connected', 'Send More Info', 'positive'],
    'Call Back Later' => ['Connected', 'Call Back Later', 'callback'],
    'Not Interested' => ['Connected', 'Not Interested', 'rejected'],
    'Budget Mismatch' => ['Connected', 'Budget Mismatch', 'rejected'],
    'Cancelled' => ['Connected', 'Cancelled', 'rejected'],
    'Rejected' => ['Connected', 'Rejected', 'rejected'],
    'Not Picked' => ['Not connected', 'Not Picked', 'missed'],
    'RNR' => ['Not connected', 'RNR', 'missed'],
    'Busy' => ['Not connected', 'Busy', 'missed'],
    'Cut the call' => ['Not connected', 'Cut the call', 'missed'],
    'Not Reachable' => ['Not connected', 'Not Reachable', 'missed'],
    'Switched Off' => ['Not connected', 'Switched Off', 'missed'],
    'Invalid' => ['Not connected', 'Invalid', 'rejected'],
    'Multiple RNR' => ['Not connected', 'Multiple RNR', 'missed'],
];

/** The 8 chips of "2. Next follow-up": value sent, days from today, time of day (IST). */
const CALL_FOLLOW_UPS = [
    'In 1 Hour' => ['1h', 0, '16:30'],
    'In 2 Hours' => ['2h', 0, '17:30'],
    'Tomorrow' => ['tomorrow', 1, '10:00'],
    'In 2 Days' => ['2d', 2, '10:00'],
    'In 3 Days' => ['3d', 3, '10:00'],
    'Next Week' => ['next', 7, '10:00'],
    'Custom Date' => ['custom', 5, '16:45'],
    'No follow-up' => ['none', null, null],
];

dataset('call statuses', CALL_STATUSES);
dataset('follow-up choices', CALL_FOLLOW_UPS);

/**
 * A studio with site visits in its plan and one Sales co-worker, who is signed in.
 *
 * @return array{0: int, 1: object}
 */
function callStudio(TestCase $test): array
{
    $fixture = (fn () => $this->entitlementFixture())->call($test);
    $tenant = (int) $fixture['tenant']->id;
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['site_visit' => true]);
    $user = User::factory()->create(['name' => 'Sara Sales', 'password' => 'acceptance-test-passphrase']);
    $memberId = DB::table('memberships')->insertGetId([
        'public_id' => (string) Str::ulid(), 'tenant_id' => $tenant, 'user_id' => $user->id, 'role' => 'sales',
        'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $test->withCredentials();
    (fn () => $this->signIntoPanel($user))->call($test);

    return [$tenant, (object) ['id' => $memberId, 'user' => $user]];
}

function callLead(int $tenant, object $sales, string $name): object
{
    app(TenantContext::class)->set($tenant);
    $lead = app(LeadDirectory::class)->record(
        ['name' => $name, 'source' => 'manual', 'phone' => '+9198'.random_int(10000000, 99999999), 'assignee_id' => $sales->id],
        'manual:'.Str::uuid(), $sales->user->id,
    );
    app(TenantContext::class)->clear();

    return $lead;
}

/** The Owner sets the studio's office time in Workspace settings. */
function callOfficeTime(int $tenant, string $opens, string $closes): void
{
    $owner = User::query()->findOrFail(DB::table('memberships')->where('tenant_id', $tenant)->where('role', 'owner')->value('user_id'));
    app(TenantContext::class)->set($tenant);
    $settings = app(WorkspaceSettings::class);
    $current = $settings->read();
    $settings->save($owner, ['revision' => $current['revision'], 'office_opens' => $opens, 'office_closes' => $closes]
        + array_intersect_key($current['values'], array_flip(['project_types', 'property_types', 'markup_percent', 'discount_percent', 'tax_percent'])));
    app(TenantContext::class)->clear();
}

/** Saves a call the way the drawer does. A remark and "In 2 Hours" are sent unless the test says otherwise. */
function callSave(TestCase $test, object $lead, string $status, array $data = []): TestResponse
{
    [$connection] = CALL_STATUSES[$status];

    return $test->postJson(CALL_APP.'/leads/'.$lead->public_id.'/call-outcome', $data + [
        'connection' => $connection, 'disposition' => $status, 'notes' => 'Spoke about a 3BHK interior',
        'follow_up_preset' => '2h', 'request_key' => (string) Str::uuid(),
    ]);
}

/** @return list<array<string, mixed>> the saved calls of the lead, oldest first */
function callLog(object $lead): array
{
    return DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.call')->orderBy('id')->pluck('details')
        ->map(fn (string $details) => json_decode($details, true))->all();
}

function callStage(object $lead): string
{
    return (string) DB::table('leads')->join('lead_statuses', 'lead_statuses.id', '=', 'leads.status_id')->where('leads.id', $lead->id)->value('lead_statuses.code');
}

/** @return Collection<int, object> follow-ups of the lead in the given state, oldest first */
function callFollowUps(object $lead, string $state = 'open'): Collection
{
    return DB::table('lead_tasks')->where('lead_id', $lead->id)->where('kind', 'follow_up')->where('state', $state)->orderBy('id')->get();
}

function callNextCallAt(object $lead): ?string
{
    return DB::table('leads')->where('id', $lead->id)->value('callback_at');
}

function callVisitFields(): array
{
    return ['schedule_site_visit' => 1, 'visit_starts_at' => now('Asia/Kolkata')->addDay()->format('Y-m-d\TH:i'), 'visit_location' => 'Plot 12, Civil Lines'];
}

// ---------------------------------------------------------------------------------------------
// 1. Call status: the 16 chips, one by one
// ---------------------------------------------------------------------------------------------

test('each call status saves the call with its own result, lead stage and follow-up', function (string $connection, string $status, string $group) {
    [$tenant, $sales] = callStudio($this);
    $lead = callLead($tenant, $sales, 'Status check');
    $expected = CALL_GROUPS[$group];

    callSave($this, $lead, $status)->assertOk()->assertJson(['saved' => true]);

    $calls = callLog($lead);
    expect($calls)->toHaveCount(1)
        ->and($calls[0]['connection'])->toBe($connection)
        ->and($calls[0]['disposition'])->toBe($status)
        ->and($calls[0]['attempt_status'])->toBe($expected['attempt'])
        ->and($calls[0]['outcome'])->toBe(match (true) {
            $status === 'Invalid' => 'wrong_number',
            $connection === 'Not connected' => 'no_answer',
            $status === 'Call Back Later' => 'callback_requested',
            default => 'connected',
        })
        ->and(callStage($lead))->toBe($expected['stage'])
        ->and(callFollowUps($lead))->toHaveCount($expected['follow_up'] ? 1 : 0);

    if ($expected['follow_up']) {
        expect(callFollowUps($lead)[0]->title)->toBe('Call follow-up · '.$status)
            ->and((int) callFollowUps($lead)[0]->assignee_id)->toBe($sales->id)
            ->and(callNextCallAt($lead))->not->toBeNull();
    } else {
        expect(callNextCallAt($lead))->toBeNull();
    }
})->with('call statuses');

test('a call remark is required only for Interested, Meeting Agreed and Send More Info', function (string $connection, string $status, string $group) {
    [$tenant, $sales] = callStudio($this);
    $lead = callLead($tenant, $sales, 'Remark check');

    $response = callSave($this, $lead, $status, ['notes' => '']);

    if (CALL_GROUPS[$group]['remark_required']) {
        $response->assertStatus(422)->assertJsonValidationErrors('notes');
        expect(callLog($lead))->toBeEmpty()->and(callStage($lead))->toBe('new');
    } else {
        $response->assertOk();
        expect(callLog($lead))->toHaveCount(1);
    }
})->with('call statuses');

test('a site visit is booked from the call only when the client picked up and did not refuse', function (string $connection, string $status, string $group) {
    [$tenant, $sales] = callStudio($this);
    $lead = callLead($tenant, $sales, 'Visit check');

    $response = callSave($this, $lead, $status, callVisitFields());
    $visits = DB::table('lead_tasks')->where('lead_id', $lead->id)->where('kind', 'site_visit')->where('state', 'open')->count();

    if (CALL_GROUPS[$group]['visit']) {
        $response->assertOk();
        expect($visits)->toBe(1)->and(callStage($lead))->toBe('site_visit_scheduled')->and(callLog($lead))->toHaveCount(1);
    } else {
        $response->assertStatus(422)->assertJsonValidationErrors('schedule_site_visit');
        expect($visits)->toBe(0)->and(callLog($lead))->toBeEmpty()->and(callStage($lead))->toBe('new');
    }
})->with('call statuses');

test('"site visit not required" is accepted only when the client picked up and did not refuse', function (string $connection, string $status, string $group) {
    [$tenant, $sales] = callStudio($this);
    $lead = callLead($tenant, $sales, 'No visit check');

    $response = callSave($this, $lead, $status, ['no_site_visit' => 1]);

    if (CALL_GROUPS[$group]['visit']) {
        $response->assertOk();
        expect(callLog($lead)[0]['no_site_visit'])->toBeTrue();
    } else {
        $response->assertStatus(422)->assertJsonValidationErrors('no_site_visit');
        expect(callLog($lead))->toBeEmpty();
    }
})->with('call statuses');

test('a call status sent under the wrong tab is refused', function () {
    [$tenant, $sales] = callStudio($this);
    $lead = callLead($tenant, $sales, 'Wrong tab');

    foreach ([['Connected', 'RNR'], ['Not connected', 'Interested'], ['Connected', 'Maybe Later']] as [$connection, $status]) {
        $this->postJson(CALL_APP.'/leads/'.$lead->public_id.'/call-outcome', [
            'connection' => $connection, 'disposition' => $status, 'notes' => 'x', 'request_key' => (string) Str::uuid(),
        ])->assertStatus(422)->assertJsonValidationErrors('disposition');
    }

    expect(callLog($lead))->toBeEmpty();
});

// ---------------------------------------------------------------------------------------------
// 2. Next follow-up: the 8 chips, one by one
// ---------------------------------------------------------------------------------------------

test('each follow-up choice plans the follow-up at its own time', function (string $preset, ?int $days, ?string $time) {
    $now = CarbonImmutable::now('Asia/Kolkata')->setTime(15, 30);
    $this->travelTo($now);
    [$tenant, $sales] = callStudio($this);
    $lead = callLead($tenant, $sales, 'Follow-up check');
    $planned = $days === null ? null : $now->addDays($days)->setTimeFromTimeString($time);

    callSave($this, $lead, 'Interested', ['follow_up_preset' => $preset, 'follow_up_custom' => $preset === 'custom' ? $planned->format('Y-m-d\TH:i') : null])->assertOk();

    if ($planned === null) {
        expect(callFollowUps($lead))->toBeEmpty()->and(callNextCallAt($lead))->toBeNull();

        return;
    }
    $followUp = callFollowUps($lead)->sole();
    expect(CarbonImmutable::parse($followUp->starts_at, 'UTC')->setTimezone('Asia/Kolkata')->format('Y-m-d H:i'))->toBe($planned->format('Y-m-d H:i'))
        ->and(callNextCallAt($lead))->toBe($followUp->starts_at)
        ->and(callLog($lead)[0]['follow_up_preset'])->toBe($preset);
})->with('follow-up choices');

test('"In 1 Hour" and "In 2 Hours" stay inside the standard office time (10:00 am to 7:00 pm)', function (string $clock, string $preset, int $days, string $time) {
    $now = CarbonImmutable::now('Asia/Kolkata')->setTimeFromTimeString($clock);
    $this->travelTo($now);
    [$tenant, $sales] = callStudio($this);
    $lead = callLead($tenant, $sales, 'Office time');

    callSave($this, $lead, 'Busy', ['follow_up_preset' => $preset])->assertOk();

    $due = CarbonImmutable::parse(callFollowUps($lead)->sole()->starts_at, 'UTC')->setTimezone('Asia/Kolkata');
    expect($due->format('Y-m-d H:i'))->toBe($now->addDays($days)->setTimeFromTimeString($time)->format('Y-m-d H:i'));
})->with([
    'at night: this morning at opening' => ['02:52', '1h', 0, '10:00'],
    'early morning, lands before opening' => ['08:00', '1h', 0, '10:00'],
    'early morning, lands after opening: kept' => ['09:15', '1h', 0, '10:15'],
    'afternoon: kept' => ['15:30', '2h', 0, '17:30'],
    'lands exactly at closing: kept' => ['17:00', '2h', 0, '19:00'],
    'lands after closing: next morning' => ['18:30', '1h', 1, '10:00'],
    'late evening: next morning' => ['17:30', '2h', 1, '10:00'],
    'crosses midnight: next morning' => ['23:30', '2h', 1, '10:00'],
]);

test('a follow-up on a custom date needs the date, except on a rejected lead where no follow-up is made', function () {
    [$tenant, $sales] = callStudio($this);
    $lead = callLead($tenant, $sales, 'Custom date');

    callSave($this, $lead, 'Interested', ['follow_up_preset' => 'custom'])->assertStatus(422)->assertJsonValidationErrors('follow_up_custom');
    callSave($this, $lead, 'Busy', ['follow_up_preset' => 'custom'])->assertStatus(422)->assertJsonValidationErrors('follow_up_custom');
    expect(callLog($lead))->toBeEmpty();

    callSave($this, $lead, 'Not Interested', ['follow_up_preset' => 'custom'])->assertOk();
    expect(callLog($lead))->toHaveCount(1)->and(callFollowUps($lead))->toBeEmpty()->and(callStage($lead))->toBe('lost');
});

test('a custom follow-up date that has passed is refused, and one outside office time is kept as chosen', function () {
    [$tenant, $sales] = callStudio($this);
    $lead = callLead($tenant, $sales, 'Past custom date');
    $custom = fn (CarbonImmutable $when) => ['follow_up_preset' => 'custom', 'follow_up_custom' => $when->format('Y-m-d\TH:i')];
    $now = CarbonImmutable::now('Asia/Kolkata');

    foreach ([$now->subDays(3), $now->subHour(), $now] as $passed) {
        callSave($this, $lead, 'Interested', $custom($passed))->assertStatus(422)->assertJsonValidationErrors('follow_up_custom');
    }
    expect(callLog($lead))->toBeEmpty()->and(callFollowUps($lead))->toBeEmpty()->and(callStage($lead))->toBe('new');

    // The client asked for a call at 9:15 pm: the caller's own choice is not moved.
    $evening = $now->addDay()->setTime(21, 15);
    callSave($this, $lead, 'Interested', $custom($evening))->assertOk();
    expect(CarbonImmutable::parse(callFollowUps($lead)->sole()->starts_at, 'UTC')->setTimezone('Asia/Kolkata')->format('Y-m-d H:i'))->toBe($evening->format('Y-m-d H:i'));
});

test('the quick follow-up choices follow the office time the studio set in Workspace settings (9:30 am to 6:15 pm)', function (string $clock, string $preset, int $days, string $time) {
    $now = CarbonImmutable::now('Asia/Kolkata')->setTimeFromTimeString($clock);
    $this->travelTo($now);
    [$tenant, $sales] = callStudio($this);
    callOfficeTime($tenant, '09:30', '18:15');
    $lead = callLead($tenant, $sales, 'Own office time');

    callSave($this, $lead, 'Busy', ['follow_up_preset' => $preset])->assertOk();

    $due = CarbonImmutable::parse(callFollowUps($lead)->sole()->starts_at, 'UTC')->setTimezone('Asia/Kolkata');
    expect($due->format('Y-m-d H:i'))->toBe($now->addDays($days)->setTimeFromTimeString($time)->format('Y-m-d H:i'));
})->with([
    'lands before opening: this morning at opening' => ['08:00', '1h', 0, '09:30'],
    'lands exactly at opening: kept' => ['08:30', '1h', 0, '09:30'],
    'lands between the studio opening and 10:00 am: kept' => ['08:45', '1h', 0, '09:45'],
    'lands exactly at closing: kept' => ['16:15', '2h', 0, '18:15'],
    'lands after the studio closing but before 7:00 pm: next morning' => ['17:30', '1h', 1, '09:30'],
    'crosses midnight: next morning' => ['23:30', '2h', 1, '09:30'],
    'Tomorrow: at opening' => ['15:30', 'tomorrow', 1, '09:30'],
    'In 2 Days: at opening' => ['15:30', '2d', 2, '09:30'],
    'In 3 Days: at opening' => ['15:30', '3d', 3, '09:30'],
    'Next Week: at opening' => ['15:30', 'next', 7, '09:30'],
]);

test('the call drawer offers the studio\'s own office time, and a custom date outside it is still kept', function () {
    [$tenant, $sales] = callStudio($this);
    callOfficeTime($tenant, '09:30', '18:15');
    $lead = callLead($tenant, $sales, 'Drawer office time');

    $this->get(CALL_APP.'/leads/'.$lead->public_id.'/call-drawer?from=leads')->assertOk()
        ->assertSee('data-dtp-opens="09:30"', false)->assertSee('data-dtp-closes="18:15"', false)
        ->assertDontSee('data-dtp-opens="10:00"', false);

    $evening = CarbonImmutable::now('Asia/Kolkata')->addDay()->setTime(20, 45);
    callSave($this, $lead, 'Interested', ['follow_up_preset' => 'custom', 'follow_up_custom' => $evening->format('Y-m-d\TH:i')])->assertOk();
    expect(CarbonImmutable::parse(callFollowUps($lead)->sole()->starts_at, 'UTC')->setTimezone('Asia/Kolkata')->format('Y-m-d H:i'))->toBe($evening->format('Y-m-d H:i'));
});

test('one studio changing its office time does not change another studio', function () {
    $now = CarbonImmutable::now('Asia/Kolkata')->setTime(15, 30);
    $this->travelTo($now);
    [$changedTenant] = callStudio($this);
    callOfficeTime($changedTenant, '08:00', '17:00');

    [$tenant, $sales] = callStudio($this);
    $lead = callLead($tenant, $sales, 'Standard office time');

    $this->get(CALL_APP.'/leads/'.$lead->public_id.'/call-drawer?from=leads')->assertOk()
        ->assertSee('data-dtp-opens="10:00"', false)->assertSee('data-dtp-closes="19:00"', false);
    callSave($this, $lead, 'Busy', ['follow_up_preset' => 'tomorrow'])->assertOk();
    expect(CarbonImmutable::parse(callFollowUps($lead)->sole()->starts_at, 'UTC')->setTimezone('Asia/Kolkata')->format('Y-m-d H:i'))
        ->toBe($now->addDay()->setTime(10, 0)->format('Y-m-d H:i'));
});

// ---------------------------------------------------------------------------------------------
// Call status and follow-up together
// ---------------------------------------------------------------------------------------------

test('all 16 call statuses work with all 8 follow-up choices', function () {
    $this->withoutMiddleware(ThrottleRequests::class);
    [$tenant, $sales] = callStudio($this);
    $checked = 0;

    foreach (CALL_STATUSES as $status => [, , $group]) {
        foreach (CALL_FOLLOW_UPS as $label => [$preset]) {
            $lead = callLead($tenant, $sales, $status.' + '.$label);
            $custom = $preset === 'custom' ? now('Asia/Kolkata')->addDays(5)->format('Y-m-d\TH:i') : null;

            callSave($this, $lead, $status, ['follow_up_preset' => $preset, 'follow_up_custom' => $custom])->assertOk();

            $plansFollowUp = CALL_GROUPS[$group]['follow_up'] && $preset !== 'none';
            expect(callFollowUps($lead)->count())->toBe($plansFollowUp ? 1 : 0, $status.' + '.$label.': follow-up')
                ->and(callNextCallAt($lead) !== null)->toBe($plansFollowUp, $status.' + '.$label.': next call date')
                ->and(callStage($lead))->toBe(CALL_GROUPS[$group]['stage'], $status.' + '.$label.': stage');
            $checked++;
        }
    }

    expect($checked)->toBe(128);
});

test('a new follow-up replaces the planned one, "No follow-up" leaves the lead with none, and a rejected call cancels what is left', function () {
    [$tenant, $sales] = callStudio($this);
    $lead = callLead($tenant, $sales, 'Follow-up chain');

    callSave($this, $lead, 'Interested', ['follow_up_preset' => 'tomorrow'])->assertOk();
    $first = callFollowUps($lead)->sole();

    // Missed call sent without a follow-up choice: the lead still has to be reached, so the planned one stays.
    callSave($this, $lead, 'Not Picked', ['follow_up_preset' => null])->assertOk();
    expect(callFollowUps($lead)->sole()->id)->toBe($first->id)->and(callNextCallAt($lead))->toBe($first->starts_at);

    // Missed call with a new follow-up: the new one replaces the old one.
    callSave($this, $lead, 'RNR', ['follow_up_preset' => '2d'])->assertOk();
    $second = callFollowUps($lead)->sole();
    expect($second->id)->not->toBe($first->id)->and(callFollowUps($lead, 'complete')->sole()->id)->toBe($first->id);

    // "No follow-up" on a missed call closes the one planned for later.
    callSave($this, $lead, 'Busy', ['follow_up_preset' => 'none'])->assertOk();
    expect(callFollowUps($lead))->toBeEmpty()->and(callFollowUps($lead, 'complete'))->toHaveCount(2)->and(callNextCallAt($lead))->toBeNull();

    // And the same on a picked call.
    callSave($this, $lead, 'Meeting Agreed', ['follow_up_preset' => '3d'])->assertOk();
    callSave($this, $lead, 'Send More Info', ['follow_up_preset' => 'none'])->assertOk();
    expect(callFollowUps($lead))->toBeEmpty()->and(callFollowUps($lead, 'complete'))->toHaveCount(3)->and(callNextCallAt($lead))->toBeNull();

    // Rejected: lead is Lost, open follow-up cancelled, no next call date.
    callSave($this, $lead, 'Call Back Later', ['follow_up_preset' => 'next'])->assertOk();
    $last = callFollowUps($lead)->sole();
    callSave($this, $lead, 'Budget Mismatch')->assertOk();
    expect(callStage($lead))->toBe('lost')->and(callFollowUps($lead))->toBeEmpty()
        ->and(callFollowUps($lead, 'cancelled')->sole()->id)->toBe($last->id)->and(callNextCallAt($lead))->toBeNull();
});

test('a lost lead is reopened by a picked call, and a missed call on it cannot plan a follow-up', function () {
    [$tenant, $sales] = callStudio($this);
    $lead = callLead($tenant, $sales, 'Lost lead');
    callSave($this, $lead, 'Rejected')->assertOk();
    expect(callStage($lead))->toBe('lost');

    callSave($this, $lead, 'Switched Off', ['follow_up_preset' => '2h'])->assertStatus(422)->assertJsonValidationErrors('disposition');
    expect(callLog($lead))->toHaveCount(1);

    callSave($this, $lead, 'Switched Off', ['follow_up_preset' => 'none'])->assertOk();
    expect(callLog($lead))->toHaveCount(2)->and(callStage($lead))->toBe('lost')->and(callFollowUps($lead))->toBeEmpty();

    callSave($this, $lead, 'Interested', ['follow_up_preset' => '2h'])->assertOk();
    expect(callStage($lead))->toBe('contacted')->and(callFollowUps($lead))->toHaveCount(1);
});

test('the same save sent twice is recorded once', function () {
    [$tenant, $sales] = callStudio($this);
    $lead = callLead($tenant, $sales, 'Double click');
    $key = (string) Str::uuid();

    callSave($this, $lead, 'Meeting Agreed', ['request_key' => $key])->assertOk();
    callSave($this, $lead, 'Meeting Agreed', ['request_key' => $key])->assertOk();

    expect(callLog($lead))->toHaveCount(1)->and(callFollowUps($lead))->toHaveCount(1);
});
