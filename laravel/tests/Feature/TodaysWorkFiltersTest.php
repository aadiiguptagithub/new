<?php

// Today's Work: the filters above the table (no side drawer).
//  1. Every tab says how many tasks it holds, and opens exactly those.
//  2. Search, task type and assignee narrow all tabs at once; a tab keeps them, "Clear filters" drops them.
//  3. Who only sees their own tasks gets no assignee choice.

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

beforeEach(fn () => $this->travelTo('2026-06-15 06:00:00'));

function workTask(array $studio, string $title, string $member, string $startsAt, array $change = []): void
{
    $lead = Desk::lead($studio, 'Client of '.$title, $member, 'none');
    DB::table('lead_tasks')->insert($change + [
        'public_id' => $public = (string) Str::ulid(), 'tenant_id' => $studio['tenant'], 'lead_id' => $lead->id, 'assignee_id' => $studio[$member]->id,
        'kind' => 'follow_up', 'task_type' => 'call', 'state' => 'open', 'starts_at' => now()->parse($startsAt), 'title' => $title, 'location' => null,
        'request_key' => hash('sha256', $public), 'request_fingerprint' => hash('sha256', 'x'.$public), 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** Two members' tasks: one of each kind of moment, state and type. */
function workDay(array $studio): void
{
    workTask($studio, 'Early today', 'sara', '2026-06-14 18:30:00');
    workTask($studio, 'Late today', 'sohan', '2026-06-15 18:29:59', ['task_type' => 'quotation']);
    workTask($studio, 'Last night', 'sara', '2026-06-14 18:29:59');
    workTask($studio, 'Old visit', 'sohan', '2026-06-10', ['kind' => 'site_visit', 'task_type' => null, 'location' => 'Civil Lines']);
    workTask($studio, 'After midnight', 'sara', '2026-06-15 18:30:00', ['notes' => 'Bring the walnut samples']);
    workTask($studio, 'Finished', 'sara', '2026-06-12', ['state' => 'complete', 'finished_at' => now()]);
    workTask($studio, 'Called off', 'sohan', '2026-06-15 08:00:00', ['state' => 'cancelled', 'finished_at' => now()]);
    workTask($studio, 'Put aside', 'sara', '2026-06-15 07:00:00', ['snoozed_until' => '2026-06-15 09:00:00']);
}

/** @return list<string> the task titles of the table, in its order */
function workTitles(TestResponse $page): array
{
    return $page->viewData('tasks')->getCollection()->pluck('title')->all();
}

/** @return array<string, int> what the tabs say */
function workTabs(TestResponse $page): array
{
    preg_match_all('~<a class="sv-filter-pill[^>]*>\s*(\w+) <b>([\d,]+)</b>~', $page->getContent(), $found);

    return array_map(intval(...), array_combine($found[1], $found[2]));
}

it('counts on every tab the tasks that tab opens', function (string $who, string $path, array $tabs): void {
    $studio = Desk::studio($this);
    workDay($studio);
    Desk::as($this, $studio, $who);
    $page = $this->get(Desk::APP.$path)->assertOk();

    expect(workTabs($page))->toBe(array_map(count(...), $tabs));
    foreach ($tabs as $tab => $titles) {
        $opened = $this->get(Desk::APP.$path.(str_contains($path, '?') ? '&' : '?').'due='.strtolower($tab))->assertOk();
        expect(workTitles($opened))->toBe($titles, $tab)->and(workTabs($opened))->toBe(array_map(count(...), $tabs), $tab);
        $opened->assertSee('Work schedule · '.count($titles));
    }
})->with([
    'Owner' => ['owner', '/todays-work', [
        'Today' => ['Early today', 'Late today'], 'Overdue' => ['Old visit', 'Last night'], 'Upcoming' => ['After midnight'], 'Completed' => ['Finished'],
        'All' => ['Old visit', 'Finished', 'Last night', 'Early today', 'Put aside', 'Called off', 'Late today', 'After midnight']]],
    'the older address' => ['owner', '/work', [
        'Today' => ['Early today', 'Late today'], 'Overdue' => ['Old visit', 'Last night'], 'Upcoming' => ['After midnight'], 'Completed' => ['Finished'],
        'All' => ['Old visit', 'Finished', 'Last night', 'Early today', 'Put aside', 'Called off', 'Late today', 'After midnight']]],
    'Sales, own tasks' => ['sara', '/todays-work', [
        'Today' => ['Early today'], 'Overdue' => ['Last night'], 'Upcoming' => ['After midnight'], 'Completed' => ['Finished'],
        'All' => ['Finished', 'Last night', 'Early today', 'Put aside', 'After midnight']]],
    'Sales cannot ask for everybody' => ['sohan', '/todays-work?scope=all', [
        'Today' => ['Late today'], 'Overdue' => ['Old visit'], 'Upcoming' => [], 'Completed' => [], 'All' => ['Old visit', 'Called off', 'Late today']]],
    'one task type' => ['owner', '/todays-work?task_type=quotation', ['Today' => ['Late today'], 'Overdue' => [], 'Upcoming' => [], 'Completed' => [], 'All' => ['Late today']]],
    'site visits, also those without a type' => ['owner', '/todays-work?task_type=site_visit', ['Today' => [], 'Overdue' => ['Old visit'], 'Upcoming' => [], 'Completed' => [], 'All' => ['Old visit']]],
    'assigned to me, nothing' => ['owner', '/todays-work?scope=mine', ['Today' => [], 'Overdue' => [], 'Upcoming' => [], 'Completed' => [], 'All' => []]],
    'search in the title' => ['owner', '/todays-work?search=today', ['Today' => ['Early today', 'Late today'], 'Overdue' => [], 'Upcoming' => [], 'Completed' => [], 'All' => ['Early today', 'Late today']]],
    'search in the notes' => ['owner', '/todays-work?search=walnut', ['Today' => [], 'Overdue' => [], 'Upcoming' => ['After midnight'], 'Completed' => [], 'All' => ['After midnight']]],
    'search in the client' => ['mona', '/todays-work?search=Client+of+Old', ['Today' => [], 'Overdue' => ['Old visit'], 'Upcoming' => [], 'Completed' => [], 'All' => ['Old visit']]],
    'type and search together' => ['owner', '/todays-work?task_type=call&search=today', ['Today' => ['Early today'], 'Overdue' => [], 'Upcoming' => [], 'Completed' => [], 'All' => ['Early today']]],
    'a percent sign is no wildcard' => ['owner', '/todays-work?search=%25', ['Today' => [], 'Overdue' => [], 'Upcoming' => [], 'Completed' => [], 'All' => []]],
]);

it('keeps the chosen filters on the tabs and offers to clear them', function (string $who, string $query, array $kept, bool $clear): void {
    $studio = Desk::studio($this);
    Desk::as($this, $studio, $who);
    $page = $this->get(Desk::APP.'/todays-work'.$query)->assertOk();
    preg_match_all('~<a class="sv-filter-pill[^>]*href="[^"?]*\?([^"]*)"~s', $page->getContent(), $links);
    $due = str_contains($query, 'due=overdue') ? 'overdue' : 'today';

    expect($links[1])->toHaveCount(5);
    foreach (['today', 'overdue', 'upcoming', 'completed', 'all'] as $n => $tab) {
        parse_str(html_entity_decode($links[1][$n]), $asked);
        expect($asked)->toEqual(['due' => $tab] + $kept);
    }
    $page->assertSee('<input type="hidden" name="due" value="'.$due.'">', false);
    $clear ? $page->assertSee('Clear filters')->assertSee('/todays-work?due='.$due.'"', false) : $page->assertDontSee('Clear filters');
})->with([
    'nothing chosen' => ['owner', '', [], false],
    'only a tab' => ['owner', '?due=overdue', [], false],
    'everybody is no choice' => ['owner', '?scope=all&search=&task_type=', [], false],
    'search' => ['owner', '?search=kitchen+%26+hall&due=overdue', ['search' => 'kitchen & hall'], true],
    'the number nought' => ['owner', '?search=0', ['search' => '0'], true],
    'task type' => ['mona', '?task_type=call', ['task_type' => 'call'], true],
    'assigned to me' => ['owner', '?scope=mine&due=overdue', ['scope' => 'mine'], true],
    'all of them, not the page' => ['owner', '?scope=mine&task_type=call&search=a&page=1', ['search' => 'a', 'task_type' => 'call', 'scope' => 'mine'], true],
    'Sales did not choose "mine"' => ['sara', '', [], false],
    'Sales with a type' => ['sara', '?task_type=call', ['task_type' => 'call'], true],
]);

it('has the filters on the page and not in a drawer', function (string $who, bool $assignee): void {
    $studio = Desk::studio($this);
    Desk::as($this, $studio, $who);
    $page = $this->get(Desk::APP.'/todays-work?task_type=whatsapp&search='.urlencode('"><script>x</script>'))->assertOk()
        ->assertSee('class="work-filter-bar"', false)->assertSee('<option value="whatsapp" selected>WhatsApp</option>', false)
        ->assertDontSee('Filter Work schedule')->assertDontSee('id="work-filters"', false)->assertDontSee('<script>x</script>', false);

    $assignee ? $page->assertSee('Assigned to me') : $page->assertDontSee('Assigned to me');
})->with([['owner', true], ['mona', true], ['sara', false]]);

it('leaves the Follow-ups & Tasks page with its own filters', function (): void {
    $studio = Desk::studio($this);
    workDay($studio);
    Desk::as($this, $studio, 'owner');

    $this->get(Desk::APP.'/follow-ups')->assertOk()->assertSee('Filter follow-ups')->assertSee('Early today')->assertDontSee('class="work-filter-bar"', false)->assertDontSee('Filter Work schedule');
});

it('never counts the tasks of another studio', function (): void {
    workDay(Desk::studio($this));
    $studio = Desk::studio($this);
    Desk::as($this, $studio, 'owner');

    expect(workTabs($this->get(Desk::APP.'/todays-work?due=all')->assertOk()))->toBe(['Today' => 0, 'Overdue' => 0, 'Upcoming' => 0, 'Completed' => 0, 'All' => 0]);
});
