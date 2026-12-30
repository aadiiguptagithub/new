<?php

// The lead queries that were rewritten for studios with tens of thousands of leads answer exactly as before:
// the page of a list, the counts above it, the mark an open list watches, the search for the same person.

use App\Domain\Crm\LeadDirectory;
use App\Support\ListPage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const LSS_NOW = '2026-06-15 07:00:00'; // 12:30 in India, so "today" began at 18:30 UTC the day before

beforeEach(fn () => $this->travelTo(LSS_NOW));
afterEach(fn () => Paginator::currentPageResolver(fn () => request()->input('page', 1)));

function lssLead(array $studio, string $name, array $change = [], string $handler = 'sara'): object
{
    $lead = BoqDeskFixture::lead($studio, $name, $handler, 'none');
    if (isset($change['stage'])) {
        $change['status_id'] = DB::table('lead_statuses')->where('tenant_id', $studio['tenant'])->where('stage', $change['stage'])->value('id');
        unset($change['stage']);
    }
    DB::table('leads')->where('id', $lead->id)->update($change + ['updated_at' => now()]);

    return $lead;
}

function lssTask(array $studio, object $lead, string $startsAt, array $change = []): void
{
    DB::table('lead_tasks')->insert($change + [
        'public_id' => $public = (string) Str::ulid(), 'tenant_id' => $studio['tenant'], 'lead_id' => $lead->id, 'assignee_id' => $studio['sara']->id,
        'kind' => 'follow_up', 'task_type' => 'call', 'state' => 'open', 'starts_at' => $startsAt, 'title' => 'Call', 'location' => null,
        'request_key' => hash('sha256', $public), 'request_fingerprint' => hash('sha256', 'x'.$public), 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** Two studios with the same leads, one for each state a call or follow-up can be in. Returns the first. */
function lssStudio(mixed $test): array
{
    $before = '2026-06-13 09:00:00';
    $earlier = '2026-06-15 05:00:00';
    $later = '2026-06-15 11:00:00';
    foreach ([BoqDeskFixture::studio($test), $studio = BoqDeskFixture::studio($test)] as $desk) {
        lssLead($desk, 'Nothing planned');
        lssLead($desk, 'Call late', ['callback_at' => $before]);
        lssLead($desk, 'Call earlier today', ['callback_at' => $earlier]);
        lssLead($desk, 'Call later today', ['callback_at' => $later]);
        lssLead($desk, 'Closed with a late call', ['callback_at' => $before, 'stage' => 'closed']);
        lssLead($desk, 'Archived with a late call', ['callback_at' => $before, 'archived_at' => now()]);
        lssLead($desk, 'Nobody has it', ['callback_at' => $before], 'nobody');
        lssTask($desk, lssLead($desk, 'Late call snoozed', ['callback_at' => $before]), $before, ['snoozed_until' => $later]);
        lssTask($desk, lssLead($desk, 'Snooze is over', ['callback_at' => $before]), $before, ['snoozed_until' => $earlier]);
        lssTask($desk, lssLead($desk, 'Another follow-up snoozed', ['callback_at' => $before]), $earlier, ['snoozed_until' => $later]);
        lssTask($desk, lssLead($desk, 'Late follow-up'), $before);
        lssTask($desk, lssLead($desk, 'Late follow-up done'), $before, ['state' => 'complete', 'finished_at' => now()]);
        lssTask($desk, lssLead($desk, 'Follow-up today'), $later);
        lssTask($desk, lssLead($desk, 'Late visit', [], 'sohan'), $before, ['kind' => 'site_visit', 'location' => 'Baner, Pune']);
    }

    return $studio;
}

test('the late calls and follow-ups are counted and listed as their rules say', function () {
    $studio = lssStudio($this);
    BoqDeskFixture::inStudio($studio, function () use ($studio): void {
        $leads = app(LeadDirectory::class);
        $all = $leads->dashboardTotals();
        $names = fn (string $view): array => $leads->list(['view' => $view])->pluck('name')->sort()->values()->all();

        expect($names('overdue'))->toBe(['Another follow-up snoozed', 'Call late', 'Late follow-up', 'Nobody has it', 'Snooze is over'])
            ->and([(int) $all->total, (int) $all->active_count, (int) $all->closed_count, (int) $all->unassigned_count, (int) $all->archived_count])->toBe([13, 12, 1, 1, 1])
            // The same without "Late follow-up" (no call of its own) and with the call of earlier today.
            ->and([(int) $all->overdue_count, (int) $all->callback_due, (int) $all->visit_scheduled_count])->toBe([5, 5, 1]);

        $own = $leads->dashboardTotals($studio['sohan']->id, true);
        expect([(int) $own->total, (int) $own->my_count, (int) $own->overdue_count, (int) $own->visit_scheduled_count])->toBe([1, 1, 0, 1]);
    });
});

test('a page of the list is the page paginate() gives', function (array $filter, int $page, int $perPage) {
    $studio = lssStudio($this);
    Paginator::currentPageResolver(fn () => $page);
    BoqDeskFixture::inStudio($studio, function () use ($filter, $perPage): void {
        $list = fn () => app(LeadDirectory::class)->list($filter);
        $new = ListPage::of($list(), 'lead.id', $perPage);
        $old = $list()->paginate($perPage);

        expect($new->total())->toBe($old->total())->and($new->lastPage())->toBe($old->lastPage())
            ->and($new->currentPage())->toBe($old->currentPage())->and(json_encode($new->items()))->toBe(json_encode($old->items()))
            ->and(ListPage::of($list(), 'lead.id', $perPage, $old->total())->total())->toBe($old->total())
            ->and(json_encode(ListPage::first($list(), 'lead.id', $perPage)))->toBe(json_encode($list()->limit($perPage)->get()));
    });
})->with([
    'the whole list' => [[]], 'archived' => [['view' => 'archived']], 'open' => [['view' => 'active']], 'late' => [['view' => 'overdue']],
    'without an owner' => [['view' => 'unassigned']], 'a search with hits' => [['search' => 'late']], 'a search without' => [['search' => 'no such name']],
    'one status' => [['stage' => 'closed']],
])->with([[1, 5], [2, 5], [3, 5], [9, 5], [1, 50]]);

test('the mark of the list moves with every change and with nothing else', function () {
    $studio = lssStudio($this);
    $other = BoqDeskFixture::studio($this);
    $mark = fn (?string $who = null): string => BoqDeskFixture::inStudio($studio, fn () => app(LeadDirectory::class)->changeMark($who === null ? null : $studio[$who]->id));
    $change = fn (string $name, array $fields) => DB::table('leads')->where('tenant_id', $studio['tenant'])->where('name', $name)->update($fields);
    $seen = [$mark()];
    $moved = function () use (&$seen, $mark): bool {
        $now = $mark();
        $new = ! in_array($now, $seen, true);
        $seen[] = $now;

        return $new;
    };

    expect($moved())->toBeFalse();
    lssLead($other, 'Elsewhere');
    expect($moved())->toBeFalse('a lead of another studio');
    lssLead($studio, 'Just came in');
    expect($moved())->toBeTrue('a new lead');
    $change('Late visit', ['revision' => DB::raw('revision + 1')]);
    expect($moved())->toBeTrue('a change within the same second');
    $this->travel(1)->minutes();
    $change('Call late', ['updated_at' => now()]);
    expect($moved())->toBeTrue('a later change');
    $sara = $mark('sara');
    $sohan = $mark('sohan');
    $change('Late visit', ['revision' => DB::raw('revision + 1'), 'updated_at' => now()->addSecond()]);
    expect($mark('sara'))->toBe($sara)->and($mark('sohan'))->not->toBe($sohan);
    $moved();
    $change('Late visit', ['assignee_id' => $studio['sara']->id, 'revision' => DB::raw('revision + 1')]);
    expect($mark('sara'))->not->toBe($sara)->and($moved())->toBeTrue('handed over');
});

test('a new enquiry finds the lead of the same person', function (array $enquiry, ?string $found) {
    $studio = BoqDeskFixture::studio($this);
    foreach ([BoqDeskFixture::studio($this), $studio] as $desk) {
        BoqDeskFixture::inStudio($desk, function () use ($desk, $studio): void {
            $came = fn (string $name, string $phone, ?string $email, bool $same = false) => app(LeadDirectory::class)->record(
                ['name' => $name, 'phone' => $phone, 'email' => $email, 'source' => 'manual'], 'manual:'.Str::uuid(), $desk['owner']->user->id, deduplicate: $same);
            $came('Asha', '+919811100001', 'asha@client.test');
            // Balu wrote again with another phone, then with another email.
            $came('Balu', '+919811100002', 'balu@client.test');
            $came('Balu', '+919811100003', 'balu@client.test', true);
            $came('Balu', '+919811100002', 'balu.office@client.test', true);
            $archived = $came('Chitra, archived', '+919811100004', 'chitra@client.test');
            $came('Chitra', '+919811100004', null);
            DB::table('leads')->where('id', $archived->id)->update(['archived_at' => now()]);
            $twin = $came('Dev, archived', '+919811100005', null);
            DB::table('leads')->where('id', $twin->id)->update(['archived_at' => now()]);
            if ($desk['tenant'] !== $studio['tenant']) {
                $came('Foreign', '+919811100009', 'foreign@client.test');
            }
        });
    }
    $before = DB::table('leads')->where('tenant_id', $studio['tenant'])->count();
    $lead = BoqDeskFixture::inStudio($studio, fn () => app(LeadDirectory::class)->record(
        $enquiry + ['name' => 'Whoever', 'source' => 'manual'], 'widget:'.Str::uuid(), null, deduplicate: true, publicSubmission: true));

    expect($lead->name)->toBe($found ?? 'Whoever')->and((int) $lead->tenant_id)->toBe($studio['tenant'])
        ->and(DB::table('leads')->where('tenant_id', $studio['tenant'])->count())->toBe($before + ($found === null ? 1 : 0));
})->with([
    'the phone' => [['phone' => '+919811100001'], 'Asha'],
    'the phone without the country code' => [['phone' => '9811100001'], 'Asha'],
    'the email in other letters' => [['email' => 'ASHA@client.test'], 'Asha'],
    'a new phone and a known email' => [['phone' => '+919811177777', 'email' => 'asha@client.test'], 'Asha'],
    'the second phone' => [['phone' => '+919811100003'], 'Balu'],
    'the second email' => [['email' => 'balu.office@client.test'], 'Balu'],
    'the phone of one and the email of an older one: the phone decides' => [['phone' => '+919811100002', 'email' => 'asha@client.test'], 'Balu'],
    'the second phone of one and the email of an older one: the phone decides' => [['phone' => '+919811100003', 'email' => 'asha@client.test'], 'Balu'],
    'an archived lead gives way to an open one' => [['phone' => '+919811100004'], 'Chitra'],
    'the email only the archived one has' => [['email' => 'chitra@client.test'], 'Chitra, archived'],
    'only an archived lead' => [['phone' => '+919811100005'], 'Dev, archived'],
    'nobody has this phone' => [['phone' => '+919811100008'], null],
    'only another studio knows them' => [['phone' => '+919811100009', 'email' => 'foreign@client.test'], null],
    'a part of a known phone' => [['phone' => '98111000'], null],
]);
