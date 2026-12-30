<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/*
 * "Today" on the dashboard and on Follow-ups & Tasks is the studio's day in India (00:00-24:00 IST),
 * whatever the server's UTC date is. The studio user is never told about UTC.
 */
dataset('india clock', [
    'just after midnight IST (UTC is still yesterday)' => ['00:10'],
    'early morning IST (UTC is still yesterday)' => ['05:00'],
    'exactly 05:30 IST (UTC midnight)' => ['05:30'],
    'midday IST' => ['12:00'],
    'just before midnight IST' => ['23:50'],
]);

/**
 * Bound to the test case so it can use the fixture traits.
 *
 * @return Closure(string): array{base: string, tasks: array<string, CarbonImmutable>}
 */
function indiaDayFixture(): Closure
{
    return function (string $clock): array {
        $test = $this;
        $day = CarbonImmutable::parse('2026-07-15 '.$clock, 'Asia/Kolkata');
        $test->travelTo($day);
        $fixture = $test->entitlementFixture();
        $base = 'http://app.atelier.test';
        $test->withCredentials();
        $test->signIntoPanel($fixture['user']);
        $lead = $test->postJson($base.'/api/v1/leads', [
            'name' => 'India day lead', 'phone' => '+919812345670', 'source' => 'manual', 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $member = DB::table('memberships')->where('tenant_id', $fixture['tenant']->id)->value('public_id');
        $today = $day->startOfDay();
        $tasks = [
            'ZQ-yesterday-2359' => $today->subMinute(),
            'ZQ-today-0000' => $today,
            'ZQ-today-0100' => $today->setTime(1, 0),
            'ZQ-today-2330' => $today->setTime(23, 30),
            'ZQ-today-2359' => $today->setTime(23, 59),
            'ZQ-tomorrow-0000' => $today->addDay(),
            'ZQ-tomorrow-0529' => $today->addDay()->setTime(5, 29),
            'ZQ-dayafter-0000' => $today->addDays(2),
        ];
        foreach ($tasks as $name => $at) {
            $test->postJson($base.'/api/v1/leads/'.$lead.'/tasks', [
                'kind' => 'follow_up', 'starts_at' => now()->addDays(5)->format('Y-m-d\TH:i'), 'assignee' => $member,
                'notes' => $name, 'request_key' => (string) Str::uuid(),
            ])->assertCreated();
            // Booked ahead, then moved to the exact minute under test (a past time cannot be booked).
            DB::table('lead_tasks')->where('tenant_id', $fixture['tenant']->id)->where('notes', $name)
                ->update(['starts_at' => $at->utc()->format('Y-m-d H:i:s'), 'title' => $name]);
        }

        return ['base' => $base, 'tasks' => $tasks];
    };
}

/**
 * @param  list<string>  $shown
 */
function expectOnlyTasks(object $response, array $shown): void
{
    $all = ['ZQ-yesterday-2359', 'ZQ-today-0000', 'ZQ-today-0100', 'ZQ-today-2330', 'ZQ-today-2359', 'ZQ-tomorrow-0000', 'ZQ-tomorrow-0529', 'ZQ-dayafter-0000'];
    $response->assertOk();
    foreach ($all as $name) {
        in_array($name, $shown, true) ? $response->assertSee($name) : $response->assertDontSee($name);
    }
}

test('the dashboard task filter counts the India day as today', function (string $clock) {
    $fx = indiaDayFixture()->call($this, $clock);
    $today = ['ZQ-today-0000', 'ZQ-today-0100', 'ZQ-today-2330', 'ZQ-today-2359'];

    $default = $this->get($fx['base'].'/dashboard');
    expectOnlyTasks($default, $today);
    $default->assertDontSee('(UTC)')->assertSee('<option value="today" selected>Today</option>', false);
    expectOnlyTasks($this->get($fx['base'].'/dashboard?due=today'), $today);
    expectOnlyTasks($this->get($fx['base'].'/dashboard?due=overdue'), ['ZQ-yesterday-2359']);
    expectOnlyTasks($this->get($fx['base'].'/dashboard?due=upcoming'), ['ZQ-tomorrow-0000', 'ZQ-tomorrow-0529', 'ZQ-dayafter-0000']);
    expectOnlyTasks($this->get($fx['base'].'/dashboard?due=all'), array_keys($fx['tasks']));
})->with('india clock');

test('Follow-ups and Today\'s Work use the same India day as the dashboard', function (string $clock) {
    $fx = indiaDayFixture()->call($this, $clock);
    $today = ['ZQ-today-0000', 'ZQ-today-0100', 'ZQ-today-2330', 'ZQ-today-2359'];
    $hub = $fx['base'].'/follow-ups';

    expectOnlyTasks($this->get($hub.'?due=today'), $today);
    expectOnlyTasks($this->get($hub.'?due=overdue'), ['ZQ-yesterday-2359']);
    expectOnlyTasks($this->get($hub.'?due=tomorrow'), ['ZQ-tomorrow-0000', 'ZQ-tomorrow-0529']);
    expectOnlyTasks($this->get($hub.'?due=upcoming'), ['ZQ-dayafter-0000']);
    expectOnlyTasks($this->get($hub.'?due=open'), array_keys($fx['tasks']));
    $this->get($hub)->assertOk()->assertDontSee('(UTC)');

    // Today's Work opens on today; its "upcoming" starts at the next India midnight.
    expectOnlyTasks($this->get($fx['base'].'/todays-work'), $today);
    expectOnlyTasks($this->get($fx['base'].'/todays-work?due=overdue'), ['ZQ-yesterday-2359']);
    expectOnlyTasks($this->get($fx['base'].'/todays-work?due=upcoming'), ['ZQ-tomorrow-0000', 'ZQ-tomorrow-0529', 'ZQ-dayafter-0000']);
})->with('india clock');

test('a date range on Follow-ups is read as India dates', function (string $clock) {
    $fx = indiaDayFixture()->call($this, $clock);
    $hub = $fx['base'].'/follow-ups';

    expectOnlyTasks($this->get($hub.'?due=open&from=2026-07-15&to=2026-07-15'), ['ZQ-today-0000', 'ZQ-today-0100', 'ZQ-today-2330', 'ZQ-today-2359']);
    expectOnlyTasks($this->get($hub.'?due=open&from=2026-07-16&to=2026-07-16'), ['ZQ-tomorrow-0000', 'ZQ-tomorrow-0529']);
    expectOnlyTasks($this->get($hub.'?due=open&to=2026-07-14'), ['ZQ-yesterday-2359']);
})->with('india clock');
