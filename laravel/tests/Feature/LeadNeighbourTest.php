<?php

// "Previous" and "Next" on the lead page walk through the lead list the person came from, in its order:
// the soonest callback first, then the latest enquiry, and never to a lead they may not open.
//
//   Asha (callback tomorrow, Sara) · Balu (callback the day after, Sohan) · Chitra (1 h old, Sara) · Farid (came back
//   90 min ago, Sara) · Esha and Dev (the same minute: the later record first; Sohan, Sara) · Gita (no owner)

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\BoqDeskFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** @return array{studio: array<string, mixed>, leads: array<string, object>} */
function neighbourDesk(mixed $test): array
{
    $now = now()->startOfMinute()->toImmutable();
    $other = BoqDeskFixture::studio($test);
    $studio = BoqDeskFixture::studio($test);
    $leads = [];
    foreach ([
        'Asha' => ['sara', $now->addDay(), $now->subDays(9), null],
        'Balu' => ['sohan', $now->addDays(2), $now->subDays(8), null],
        'Chitra' => ['sara', null, $now->subHour(), null],
        'Farid' => ['sara', null, $now->subDays(30), $now->subMinutes(90)],
        'Dev' => ['sara', null, $now->subHours(2), null],
        'Esha' => ['sohan', null, $now->subHours(2), null],
        'Gita' => ['nobody', null, $now->subDays(20), null],
        'Xena' => ['sara', null, $now->subHours(3), null],
        'Yash' => ['sohan', null, $now->subHours(4), null],
    ] as $name => [$handler, $callback, $created, $resubmitted]) {
        // A lead of another studio with the same dates stands beside every one of them.
        foreach ([[$other, 'Foreign '.$name], [$studio, $name]] as [$desk, $title]) {
            $lead = BoqDeskFixture::lead($desk, $title, $handler, 'none');
            DB::table('leads')->where('id', $lead->id)->update(['callback_at' => $callback, 'created_at' => $created, 'last_submitted_at' => $resubmitted,
                'archived_at' => in_array($name, ['Xena', 'Yash'], true) ? $now : null, 'source' => in_array($name, ['Balu', 'Dev'], true) ? 'referral' : 'manual']);
        }
        $leads[$name] = $lead;
    }

    return ['studio' => $studio, 'leads' => $leads];
}

/** @return array{0: ?string, 1: ?string} the names behind "Previous" and "Next" on a lead's page */
function besides(mixed $test, object $lead, string $referer = BoqDeskFixture::APP.'/leads'): array
{
    $beside = $test->withHeaders(['Referer' => $referer])->get($lead->url)->assertOk()->viewData('neighbours');

    return [$beside['previous']->name ?? null, $beside['next']->name ?? null];
}

test('previous and next follow the list the person came from', function (string $who, string $list, array $order) {
    ['studio' => $studio, 'leads' => $leads] = neighbourDesk($this);
    BoqDeskFixture::as($this, $studio, $who);
    $url = BoqDeskFixture::APP.str_replace('{sohan}', $studio['sohan']->public_id, $list);

    expect($this->get($url)->assertOk()->viewData('leads')->pluck('name')->all())->toBe($order);
    foreach ($order as $place => $name) {
        expect(besides($this, $leads[$name]))->toBe([$order[$place - 1] ?? null, $order[$place + 1] ?? null], $name);
    }
})->with([
    'owner, the whole list' => ['owner', '/leads', ['Asha', 'Balu', 'Chitra', 'Farid', 'Esha', 'Dev', 'Gita']],
    'owner, leads of one member' => ['owner', '/leads?assignee={sohan}', ['Balu', 'Esha']],
    'owner, one source' => ['owner', '/leads?source=referral', ['Balu', 'Dev']],
    'owner, search with one hit' => ['owner', '/leads?search=Farid', ['Farid']],
    'owner, without an owner' => ['owner', '/leads?view=unassigned', ['Gita']],
    'owner, archived leads' => ['owner', '/leads?view=archived', ['Xena', 'Yash']],
    'manager, the whole list' => ['mona', '/leads', ['Asha', 'Balu', 'Chitra', 'Farid', 'Esha', 'Dev', 'Gita']],
    'sales, own leads only' => ['sara', '/leads', ['Asha', 'Chitra', 'Farid', 'Dev']],
    'sales, asking for a colleague\'s leads gets their own' => ['sara', '/leads?assignee={sohan}', ['Asha', 'Chitra', 'Farid', 'Dev']],
    'sales, own leads of one source' => ['sara', '/leads?source=referral', ['Dev']],
    'other sales' => ['sohan', '/leads', ['Balu', 'Esha']],
]);

test('without a list the plain one counts, and coming from another page forgets the filters', function () {
    ['studio' => $studio, 'leads' => $leads] = neighbourDesk($this);
    BoqDeskFixture::as($this, $studio, 'owner');
    expect(besides($this, $leads['Balu']))->toBe(['Asha', 'Chitra']);

    $this->get(BoqDeskFixture::APP.'/leads?assignee='.$studio['sohan']->public_id)->assertOk();
    expect(besides($this, $leads['Balu']))->toBe([null, 'Esha'])
        // From lead to lead the list stays the same.
        ->and(besides($this, $leads['Balu'], $leads['Esha']->url))->toBe([null, 'Esha'])
        ->and(besides($this, $leads['Balu'], BoqDeskFixture::APP.'/follow-ups'))->toBe(['Asha', 'Chitra'])
        ->and(besides($this, $leads['Balu']))->toBe(['Asha', 'Chitra']);
});

test('a lead that left the list keeps its place, and one that is gone is passed over', function () {
    ['studio' => $studio, 'leads' => $leads] = neighbourDesk($this);
    BoqDeskFixture::as($this, $studio, 'owner');
    $this->get(BoqDeskFixture::APP.'/leads?assignee='.$studio['sohan']->public_id)->assertOk();
    expect(besides($this, $leads['Chitra']))->toBe(['Balu', 'Esha'])->and(besides($this, $leads['Gita']))->toBe(['Esha', null]);

    $this->get(BoqDeskFixture::APP.'/leads')->assertOk();
    DB::table('leads')->where('id', $leads['Farid']->id)->update(['archived_at' => now()]);
    expect(besides($this, $leads['Chitra']))->toBe(['Balu', 'Esha'])->and(besides($this, $leads['Esha']))->toBe(['Chitra', 'Dev'])
        // An archived lead has archived neighbours, whatever list came before.
        ->and(besides($this, $leads['Farid']))->toBe([null, 'Xena'])->and(besides($this, $leads['Yash']))->toBe(['Xena', null]);
});

test('the buttons keep the tab, are disabled at the ends and cost one query', function () {
    ['studio' => $studio, 'leads' => $leads] = neighbourDesk($this);
    BoqDeskFixture::as($this, $studio, 'sara');
    $this->get(BoqDeskFixture::APP.'/leads')->assertOk();

    $this->get($leads['Chitra']->url.'/requirements')->assertOk()
        ->assertSee('rel="prev" href="'.$leads['Asha']->url.'/requirements"', false)->assertSee('rel="next" href="'.$leads['Farid']->url.'/requirements"', false)
        ->assertSee('aria-label="Next lead: Farid"', false);
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $this->get($leads['Asha']->url)->assertOk()->assertSee('This is the first lead of the list')->assertSee('aria-label="Next lead: Chitra"', false);
    expect(array_filter($queries, fn (string $sql): bool => str_contains($sql, '? as side')))->toHaveCount(1);
    $this->get($leads['Dev']->url)->assertOk()->assertSee('This is the last lead of the list')->assertDontSee('rel="next" href="'.BoqDeskFixture::APP.'/leads', false);
    // The neighbour of the whole list is still closed to them.
    $this->get($leads['Balu']->url)->assertForbidden();
});
