<?php

// The workspace dashboard and its popups.
//  1. Every role opens the view of its own work; a view the role does not have falls back to the first one it has.
//  2. The numbers: chosen period, own work or the team's, one member picked out, nothing archived or cancelled.
//  3. A card, the popup it opens and the page behind it speak of the same rows. A popup shows the first ten.
//  4. What a member may not see is not there: no card, no popup (404), no money, nothing of another studio.
// Every rule is checked with several cases; the expected result of each case is written out in its dataset.

use App\Domain\Boq\BoqDesk;
use App\Domain\Crm\LeadDirectory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

// The middle of a month, 11:30 in India, so "this month" and "last month" are the same on every day the tests run.
beforeEach(fn () => $this->travelTo('2026-06-15 06:00:00'));

/** Puts a lead in another moment, as if it had come in then. */
function dashLead(array $studio, string $name, string $handler = 'sara', string $received = 'now', array $change = [], string $handOver = 'none'): object
{
    $lead = Desk::lead($studio, $name, $handler, $handOver);
    DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->parse($received)->utc(), 'callback_at' => null] + $change);

    return $lead;
}

function dashTask(array $studio, object $lead, ?string $member, string $kind, string $startsAt, array $change = []): object
{
    $id = DB::table('lead_tasks')->insertGetId($change + [
        'public_id' => $public = (string) Str::ulid(), 'tenant_id' => $studio['tenant'], 'lead_id' => $lead->id, 'assignee_id' => $member === null ? null : $studio[$member]->id,
        'kind' => $kind, 'state' => 'open', 'starts_at' => now()->parse($startsAt), 'title' => null, 'location' => $kind === 'site_visit' ? 'Flat 4B, Civil Lines' : null,
        'request_key' => hash('sha256', $public), 'request_fingerprint' => hash('sha256', 'x'.$public), 'created_at' => now(), 'updated_at' => now(),
    ]);

    return (object) ['id' => $id, 'public_id' => $public];
}

function dashCall(array $studio, object $lead, string $member, string $at = 'now', string $outcome = 'Interested'): void
{
    DB::table('lead_activity')->insert(['tenant_id' => $studio['tenant'], 'lead_id' => $lead->id, 'user_id' => $studio[$member]->user->id, 'kind' => 'lead.call', 'body' => 'Spoke to the client',
        'details' => json_encode(['attempt_status' => 'picked', 'connection' => 'Connected', 'disposition' => $outcome]), 'created_at' => now()->parse($at)]);
}

/** The columns of a visit that has come this far. */
function dashStep(string $step): array
{
    $confirmed = ['confirmation' => ['status' => 'confirmed', 'method' => 'call']];
    $point = ['lat' => 25.43, 'lng' => 81.84, 'captured_at' => now()->toIso8601String()];
    $report = fn (array $report): string => json_encode($report);

    return match ($step) {
        'booked' => ['visit_report' => null],
        'asked' => ['visit_report' => $report(['confirmation' => ['status' => 'no_answer']])],
        'confirmed' => ['visit_report' => $report($confirmed)],
        'on_way' => ['visit_report' => $report($confirmed + ['checkin_location' => $point]), 'visit_started_at' => now()],
        'on_site' => ['visit_report' => $report($confirmed + ['checkin_location' => $point, 'reached_location' => $point + ['site_distance_m' => 1500]]), 'visit_started_at' => now()],
        'closed' => ['visit_report' => null, 'state' => 'complete', 'finished_at' => now()],
        'reported', 'approved', 'needs_follow_up' => ['visit_report' => $report($confirmed + ['checkin_location' => $point, 'reached_location' => $point, 'checkout_location' => $point]), 'state' => 'complete',
            'visit_started_at' => now(), 'visit_submitted_at' => now(), 'finished_at' => now(), 'visit_review_state' => $step === 'reported' ? 'pending' : $step, 'visit_reviewed_at' => $step === 'reported' ? null : now()],
        'cancelled' => ['state' => 'cancelled', 'finished_at' => now()],
    };
}

function dashOpen(TestCase $test, array $studio, string $who, string $query = ''): TestResponse
{
    Desk::as($test, $studio, $who);

    return $test->get(Desk::APP.'/'.$query)->assertOk();
}

/** The number a popup says it found, e.g. 12 of "Showing 10 of 12 leads". */
function dashTotal(TestResponse $popup): int
{
    preg_match('~<footer class="wd-popup-foot">\s*<p>(?:Showing \d+ of )?([\d,]+) ~', $popup->getContent(), $found);

    return (int) str_replace(',', '', $found[1] ?? '-1');
}

function dashRows(TestResponse $popup): int
{
    return substr_count($popup->getContent(), '<li class="wd-row-item">') + (int) substr_count(Str::between($popup->getContent(), '<tbody>', '</tbody>'), '<tr>');
}

// ---------------------------------------------------------------- 1. which view a role opens

it('opens the views of the work a role does', function (string $who, array $views): void {
    $studio = Desk::studio($this);
    $page = dashOpen($this, $studio, $who);

    expect(array_keys($page->viewData('views')))->toBe($views)
        ->and($page->viewData('view'))->toBe($views[0] ?? null);
    foreach (['admin', 'calling', 'site'] as $view) {
        $asked = $this->get(Desk::APP.'/?view='.$view)->assertOk();
        expect($asked->viewData('view'))->toBe(in_array($view, $views, true) ? $view : ($views[0] ?? null));
    }
})->with([
    'Owner sees all three' => ['owner', ['admin', 'calling', 'site']],
    'Manager sees all three' => ['mona', ['admin', 'calling', 'site']],
    'Sales sees calling' => ['sara', ['calling']],
    'Site Visitor sees visits' => ['vik', ['site']],
    'Site Visitor Lead sees visits' => ['lila', ['site']],
    'BOQ Lead sees BOQs' => ['bela', ['site']],
    'BOQ Maker sees BOQs' => ['esha', ['site']],
    'Viewer sees BOQs' => ['vera', ['site']],
]);

it('reads the views of a custom role from its permissions', function (array $permissions, array $views): void {
    $studio = Desk::studio($this);
    $studio['cust'] = Desk::member($studio['tenant'], 'sales', 'Custom Person', $permissions);
    $page = dashOpen($this, $studio, 'cust');

    expect(array_keys($page->viewData('views')))->toBe($views);
    $views === [] ? $page->assertSee('Nothing to show yet')->assertDontSee('data-drawer-fragment id="dashboard-popup"', false) : $page->assertDontSee('Nothing to show yet');
})->with([
    'leads only' => [['leads.edit'], ['calling']],
    'leads of everybody' => [['leads.edit', 'leads.view_all'], ['admin', 'calling']],
    'leads of everybody and BOQs' => [['leads.edit', 'leads.view_all', 'boq.view'], ['admin', 'calling', 'site']],
    'leads and visits' => [['leads.edit', 'site_visits.edit'], ['calling', 'site']],
    'visits only' => [['site_visits.edit'], ['site']],
    'BOQ reading only' => [['boq.view'], ['site']],
    'seeing all leads without opening them is no work' => [['leads.view_all'], []],
    'no work at all' => [[], []],
]);

it('opens for every role of a studio that has nothing yet', function (string $who, string $query): void {
    $studio = Desk::studio($this);

    dashOpen($this, $studio, $who, $query)->assertSee('Good morning');
})->with(['owner', 'mona', 'sara', 'vik', 'lila', 'bela', 'esha', 'vera'])->with(['', '?period=last_month', '?period=quarter', '?period=year', '?view=site&period=year']);

it('refuses a choice it does not know', function (string $query, string $field): void {
    $studio = Desk::studio($this);
    Desk::as($this, $studio, 'owner');

    $this->getJson(Desk::APP.'/?'.$query)->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->getJson(Desk::APP.'/dashboard/alerts/overdue?'.$query)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'unknown view' => ['view=finance', 'view'], 'unknown period' => ['period=decade', 'period'], 'member is not an id' => ['member=12', 'member'],
    'a role in the address' => ['role=owner', 'role'], 'another studio in the address' => ['tenant_id=1', 'tenant_id'],
]);

it('sends whoever is not signed in to the login', function (string $path): void {
    Desk::studio($this);

    $this->get(Desk::APP.$path)->assertRedirect(Desk::APP.'/login');
})->with(['/', '/dashboard/alerts/overdue', '/dashboard/site-visits', '/dashboard/members/01MA3SD8N3WNNK3QE40JNCQYTP']);

// ---------------------------------------------------------------- 2. the numbers

/** Leads of Sara and Sohan over this year. */
function dashLeads(array $studio): void
{
    dashLead($studio, 'Sara June', 'sara', '2026-06-10');
    dashLead($studio, 'Sohan June', 'sohan', '2026-06-01 00:00:00 Asia/Kolkata');
    dashLead($studio, 'Nobody June', 'nobody', '2026-06-14');
    dashLead($studio, 'Sara May', 'sara', '2026-05-31 23:59:59 Asia/Kolkata');
    dashLead($studio, 'Sara April', 'sara', '2026-04-05');
    dashLead($studio, 'Sohan February', 'sohan', '2026-02-05');
    dashLead($studio, 'Sara last year', 'sara', '2025-12-31');
    dashLead($studio, 'Sara archived', 'sara', '2026-06-11', ['archived_at' => now()]);
}

it('counts the leads of the period, own or of the team', function (string $who, string $query, int $received, int $total): void {
    $studio = Desk::studio($this);
    dashLeads($studio);
    $query = str_replace('{sohan}', $studio['sohan']->public_id, $query);

    expect(dashOpen($this, $studio, $who, $query)->viewData('leads'))->toMatchArray(['received' => $received, 'total' => $total]);
})->with([
    'Owner, this month' => ['owner', '', 3, 7], 'Owner, last month' => ['owner', '?period=last_month', 1, 7], 'Owner, three months' => ['owner', '?period=quarter', 5, 7],
    'Owner, this year' => ['owner', '?period=year', 6, 7], 'Owner, only Sohan' => ['owner', '?member={sohan}', 1, 2], 'Owner, only Sohan this year' => ['owner', '?period=year&member={sohan}', 2, 2],
    'Owner, calling view' => ['owner', '?view=calling', 3, 7], 'Manager, this month' => ['mona', '', 3, 7],
    'Sara, this month' => ['sara', '', 1, 4], 'Sara, last month' => ['sara', '?period=last_month', 1, 4], 'Sara, this year' => ['sara', '?period=year', 3, 4],
    'Sara cannot pick Sohan' => ['sara', '?member={sohan}', 1, 4],
]);

it('counts where the visits of the period stand', function (array $steps, array $expected): void {
    $studio = Desk::studio($this);
    foreach ($steps as $n => $step) {
        dashTask($studio, dashLead($studio, 'Client '.$n), 'vik', 'site_visit', '2026-06-12 05:00:00', dashStep($step));
    }
    foreach (['owner', 'mona', 'lila', 'vik'] as $who) {
        expect(dashOpen($this, $studio, $who, '?view=site')->viewData('visits'))->toMatchArray($expected);
    }
    $board = dashOpen($this, $studio, 'owner')->viewData('visitors');
    expect($board->count())->toBe($expected['scheduled'] > 0 ? 1 : 0)
        ->and($board->sum('scheduled'))->toBe($expected['scheduled'])->and($board->sum('confirmed'))->toBe($expected['confirmed'])
        ->and($board->sum('done'))->toBe($expected['done'])->and($board->sum('reported'))->toBe($expected['reported']);
})->with([
    'booked, nobody asked the client: 0 confirmed, not blank' => [['booked'], ['scheduled' => 1, 'confirmed' => 0, 'done' => 0, 'reported' => 0]],
    'client did not pick up' => [['asked'], ['scheduled' => 1, 'confirmed' => 0, 'done' => 0, 'reported' => 0]],
    'client said yes' => [['confirmed'], ['scheduled' => 1, 'confirmed' => 1, 'done' => 0, 'reported' => 0]],
    'on the way' => [['on_way'], ['scheduled' => 1, 'confirmed' => 1, 'done' => 0, 'reported' => 0]],
    'at the site' => [['on_site'], ['scheduled' => 1, 'confirmed' => 1, 'done' => 1, 'reported' => 0]],
    'closed without a report' => [['closed'], ['scheduled' => 1, 'confirmed' => 1, 'done' => 1, 'reported' => 0]],
    'report sent' => [['reported'], ['scheduled' => 1, 'confirmed' => 1, 'done' => 1, 'reported' => 1, 'approved' => 0]],
    'report approved' => [['approved'], ['scheduled' => 1, 'confirmed' => 1, 'done' => 1, 'reported' => 1, 'approved' => 1]],
    'cancelled is not counted' => [['cancelled'], ['scheduled' => 0, 'confirmed' => 0, 'done' => 0, 'reported' => 0]],
    'one of each' => [['booked', 'confirmed', 'on_way', 'on_site', 'closed', 'reported', 'needs_follow_up', 'cancelled'], ['scheduled' => 7, 'confirmed' => 6, 'done' => 4, 'reported' => 2, 'follow_up' => 1]],
]);

it('credits everybody who worked on a won lead once, and shows the money only to those who may see it', function (): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'accepted');
    // Two visits by the same visitor are still one share.
    dashTask($studio, $lead, 'vik', 'site_visit', '2026-06-12 05:00:00', dashStep('approved'));
    dashTask($studio, $lead, 'vik', 'site_visit', '2026-06-13 05:00:00', dashStep('approved'));
    Desk::convert($this, $studio, $lead, $quote, 'owner');
    $amount = (int) DB::table('boq_quotations')->where('id', $quote->id)->value('grand_total_minor');

    $page = dashOpen($this, $studio, 'owner');
    $approved = $page->viewData('leaderboard')->mapWithKeys(fn (object $line): array => [$line->member->name => [$line->boqs, $line->approved]]);
    expect($amount)->toBeGreaterThan(0)->and($page->viewData('wins'))->toBe(['projects' => 1, 'clients' => 1, 'amount' => $amount])
        ->and($approved['Sara Sales'])->toBe([1, $amount])->and($approved['Vik Visitor'])->toBe([1, $amount])->and($approved['Esha Estimator'])->toBe([1, $amount])
        ->and($approved['Sohan Sales'])->toBe([0, 0])->and($approved->sum(fn (array $line): int => $line[0]))->toBe(3);
    dashOpen($this, $studio, 'sara')->assertSee('Projects Won')->assertDontSee('₹');
    dashOpen($this, $studio, 'vik')->assertDontSee('₹')->assertDontSee('Projects Won');
    dashOpen($this, $studio, 'lila')->assertDontSee('₹')->assertDontSee('Projects Won');
    dashOpen($this, $studio, 'bela')->assertSee('₹');
});

// ---------------------------------------------------------------- 3. card = popup = page

/** One lead or visit for every alert, and some that belong in none. Returns nothing: the cards say what they count. */
function dashWaiting(array $studio): void
{
    dashLead($studio, 'New today', 'sara', '-2 hours');
    dashLead($studio, 'Untouched one', 'sara', '-3 days');
    dashLead($studio, 'Untouched two', 'sohan', '-9 days');
    dashLead($studio, 'Without anybody', 'nobody', '-1 hour');
    $late = dashLead($studio, 'Late follow-up', 'sara', '-5 days', ['callback_at' => now()->subDays(2)]);
    dashCall($studio, $late, 'sara', '-4 days');
    dashTask($studio, $late, 'sara', 'follow_up', '-2 days');
    $today = dashLead($studio, 'Follow-up today', 'sara', '-5 days', ['callback_at' => now()->addHours(3)]);
    dashCall($studio, $today, 'sara', '-4 days');
    dashTask($studio, $today, 'sara', 'follow_up', '+3 hours');
    foreach (['Visit today' => ['vik', '+4 hours', 'confirmed'], 'Visit tomorrow' => ['vik', '+1 day', 'booked'], 'Visit late' => ['vik', '-2 days', 'booked'], 'Visit open' => [null, '+2 days', 'booked'],
        'On the way' => ['vik', '-1 hour', 'on_way'], 'Report sent' => ['vik', '-3 hours', 'reported'], 'Report approved' => ['vik', '-1 day', 'approved'], 'Visit cancelled' => ['vik', '-1 day', 'cancelled']] as $name => [$visitor, $at, $step]) {
        $lead = dashLead($studio, $name, 'sara', '-6 days');
        dashCall($studio, $lead, 'sara', '-5 days');
        dashTask($studio, $lead, $visitor, 'site_visit', $at, dashStep($step));
    }
}

it('opens from every card the same rows the card counted, and links to the page that lists them', function (string $who, string $view, array $cards): void {
    $studio = Desk::studio($this);
    dashWaiting($studio);
    $page = dashOpen($this, $studio, $who, '?view='.$view);
    preg_match_all('~<(a|button) (?:href="([^"]*)" )?[^>]*class="wd-alert [^>]*data-drawer-url="([^"]+)"[^>]*>.*?<strong>([^<]+)</strong>.*?wd-alert-count">(\d+)<~s', $page->getContent(), $found, PREG_SET_ORDER);
    $seen = [];
    foreach ($found as [, , $href, $url, $title, $count]) {
        $seen[html_entity_decode($title, ENT_QUOTES)] = (int) $count;
        $popup = $this->get(html_entity_decode($url))->assertOk();
        expect(dashTotal($popup))->toBe((int) $count, $title)->and(dashRows($popup))->toBe(min(10, (int) $count), $title);
        if ($href === '') {
            continue;
        }
        $popup->assertSee('href="'.$href.'"', false);
        // "SV Report Done" counts today; its page lists every completed visit.
        if (! str_contains($url, 'report-done') && ! str_contains($url, '/boq-')) {
            $list = $this->get(html_entity_decode($href))->assertOk();
            expect($list->viewData(str_contains($href, '/site-visits') ? 'visits' : 'leads')->total())->toBe((int) $count, $title);
        }
    }
    expect($seen)->toBe($cards);
})->with([
    'Owner, admin view' => ['owner', 'admin', ['Unassigned' => 1, 'Untouched (24h+)' => 2, 'Overdue Follow-ups' => 1, 'SV Report Due' => 1, 'SV Report Done' => 2]],
    'Manager has no visit pages' => ['mona', 'admin', ['Unassigned' => 1, 'Untouched (24h+)' => 2, 'Overdue Follow-ups' => 1, 'SV Report Due' => 1, 'SV Report Done' => 2]],
    'Owner, calling view' => ['owner', 'calling', ['Unassigned' => 1, 'Untouched (24h+)' => 2, 'Overdue Follow-ups' => 1, 'Due Today' => 1, 'Ready for BOQ' => 1]],
    'Sales, own leads only' => ['sara', 'calling', ['Visits Booked' => 5, 'Untouched (24h+)' => 1, 'Overdue Follow-ups' => 1, 'Due Today' => 1, 'Ready for BOQ' => 1]],
    'another Sales member' => ['sohan', 'calling', ['Visits Booked' => 0, 'Untouched (24h+)' => 1, 'Overdue Follow-ups' => 0, 'Due Today' => 0, 'Ready for BOQ' => 0]],
    'Site Visitor Lead' => ['lila', 'site', ['Unassigned Visits' => 1, 'Today’s Visits' => 1, 'Overdue Visits' => 1, 'SV Report Due' => 1, 'Reports to Review' => 1]],
    'Site Visitor' => ['vik', 'site', ['Upcoming Visits' => 1, 'Today’s Visits' => 1, 'Overdue Visits' => 1, 'SV Report Due' => 1, 'SV Report Done' => 2]],
]);

it('narrows a card and its popup to the member picked on the page', function (): void {
    $studio = Desk::studio($this);
    dashWaiting($studio);
    Desk::as($this, $studio, 'owner');

    foreach (['sara' => 1, 'sohan' => 1, 'mona' => 0] as $who => $count) {
        $popup = $this->get(Desk::APP.'/dashboard/alerts/untouched?member='.$studio[$who]->public_id)->assertOk();
        expect(dashTotal($popup))->toBe($count, $who);
    }
    // Leads nobody holds belong to no member, so that card always counts the studio.
    expect(dashTotal($this->get(Desk::APP.'/dashboard/alerts/unassigned?member='.$studio['sara']->public_id)))->toBe(1);
});

it('shows ten rows at most and says how many there are', function (int $leads, int $rows, string $says, string $button): void {
    $studio = Desk::studio($this);
    for ($n = 1; $n <= $leads; $n++) {
        dashLead($studio, 'Lead '.$n, 'sara', '-3 days');
    }
    Desk::as($this, $studio, 'owner');
    $popup = $this->get(Desk::APP.'/dashboard/alerts/untouched')->assertOk()->assertSee($says)->assertSee($button)->assertSee('calls=late', false);

    expect(dashRows($popup))->toBe($rows);
})->with([
    'none' => [0, 0, 'Nothing waits here', 'See all'], 'one' => [1, 1, '1 lead', 'See all'], 'ten' => [10, 10, '10 leads', 'See all'], 'twelve' => [12, 10, 'Showing 10 of 12 leads', 'See all 12'],
]);

it('counts each queue of the BOQ desk as its popup and its page do', function (string $who, array $queues): void {
    [$studio] = Desk::quoted($this, 'pending', 'In review client');
    $waiting = Desk::lead($studio, 'Waiting client');
    $given = Desk::lead($studio, 'Given client');
    Desk::give($studio, $given, 'ekta');
    Desk::as($this, $studio, $who);
    foreach ($queues as $queue => $count) {
        $popup = $this->get(Desk::APP.'/dashboard/alerts/boq-'.$queue);
        if ($count === null) {
            $popup->assertNotFound();

            continue;
        }
        expect(dashTotal($popup->assertOk()))->toBe($count, $queue)->and(dashRows($popup))->toBe($count, $queue);
        $list = $this->get(Desk::APP.'/boqs?show='.$queue)->assertOk();
        foreach (['Waiting client', 'Given client', 'In review client'] as $name) {
            expect(str_contains($popup->getContent(), $name))->toBe(str_contains($list->getContent(), $name), $queue.' '.$name);
        }
    }
})->with([
    'Owner' => ['owner', ['waiting' => 1, 'building' => 1, 'review' => 1, 'returned' => 0, 'approved' => 0, 'final' => 0]],
    'BOQ Lead' => ['bela', ['waiting' => 1, 'building' => 1, 'review' => 1]],
    'Maker with the lead in review' => ['esha', ['waiting' => null, 'building' => 0, 'review' => 1]],
    'the other Maker' => ['ekta', ['waiting' => null, 'building' => 1, 'review' => 0]],
    'Sales has no BOQ desk' => ['sara', ['building' => null, 'review' => null]],
]);

// ---------------------------------------------------------------- the popup of a member

it('shows of a co-worker what the reader may see', function (string $who, string $view, array $sees, array $hidden): void {
    [$studio, $lead] = Desk::quoted($this, 'sent', 'Boq Client');
    $called = dashLead($studio, 'Called client', 'esha');
    dashCall($studio, $called, 'esha');
    dashTask($studio, dashLead($studio, 'Followed client'), 'esha', 'follow_up', '-1 day', ['state' => 'complete', 'finished_at' => now()->subDay(), 'title' => 'Share the samples']);
    dashTask($studio, dashLead($studio, 'Visited client'), 'esha', 'site_visit', '-1 day', dashStep('approved'));
    dashTask($studio, dashLead($studio, 'Cancelled client'), 'esha', 'site_visit', '-1 day', dashStep('cancelled'));
    dashCall($studio, dashLead($studio, 'Called in May'), 'esha', '2026-05-20');
    Desk::as($this, $studio, $who);
    $popup = $this->get(Desk::APP.'/dashboard/members/'.$studio['esha']->public_id.'?view='.$view)->assertOk()->assertSee('Esha Estimator')->assertDontSee('Cancelled client')->assertDontSee('Called in May');

    foreach ($sees as $name) {
        $popup->assertSee($name);
    }
    foreach ($hidden as $name) {
        $popup->assertDontSee($name);
    }
    expect(dashTotal($popup))->toBe(count($sees))->and(dashRows($popup))->toBe(count($sees));
})->with([
    'Owner sees all of it' => ['owner', 'admin', ['Boq Client', 'Called client', 'Followed client', 'Visited client'], []],
    'Manager sees all of it' => ['mona', 'site', ['Boq Client', 'Called client', 'Followed client', 'Visited client'], []],
    'Site Visitor Lead sees visits' => ['lila', 'site', ['Visited client'], ['Boq Client', 'Called client', 'Followed client']],
    'BOQ Lead sees BOQs' => ['bela', 'site', ['Boq Client'], ['Visited client', 'Called client', 'Followed client']],
]);

it('opens a co-worker only for whoever sees the team', function (string $who, int $status): void {
    $studio = Desk::studio($this);
    Desk::as($this, $studio, $who);

    $this->get(Desk::APP.'/dashboard/members/'.$studio['sohan']->public_id)->assertStatus($status);
})->with([['owner', 200], ['mona', 200], ['lila', 200], ['bela', 200], ['sara', 404], ['sohan', 404], ['vik', 404], ['esha', 404], ['vera', 404]]);

it('puts the latest work first and keeps to the chosen period', function (string $period, array $order): void {
    $studio = Desk::studio($this);
    dashCall($studio, dashLead($studio, 'Second'), 'sara', '2026-06-12');
    dashTask($studio, dashLead($studio, 'First'), 'sara', 'follow_up', '2026-06-14');
    dashTask($studio, dashLead($studio, 'Third'), 'vik', 'site_visit', '2026-06-11', dashStep('confirmed'));
    dashCall($studio, dashLead($studio, 'May call'), 'sara', '2026-05-20');
    Desk::as($this, $studio, 'owner');

    $this->get(Desk::APP.'/dashboard/members/'.$studio['sara']->public_id.'?period='.$period)->assertOk()->assertSeeInOrder($order === [] ? ['No activity in this period'] : $order);
})->with([
    'this month' => ['month', ['First', 'Second', 'Third']], 'last month' => ['last_month', ['May call']], 'three months' => ['quarter', ['First', 'Second', 'Third', 'May call']],
]);

it('still opens the work of a co-worker who has left', function (): void {
    $studio = Desk::studio($this);
    dashCall($studio, dashLead($studio, 'Old client'), 'sohan');
    DB::table('memberships')->where('id', $studio['sohan']->id)->update(['status' => 'suspended']);
    Desk::as($this, $studio, 'owner');

    $this->get(Desk::APP.'/dashboard/members/'.$studio['sohan']->public_id)->assertOk()->assertSee('Old client');
});

// ---------------------------------------------------------------- the site visit panel

it('filters the site visit panel by status, visitor and date', function (string $query, array $sees): void {
    $studio = Desk::studio($this);
    $visits = ['Booked' => ['vik', '2026-06-20', 'booked'], 'Said yes' => ['vik', '2026-06-15 09:00', 'confirmed'], 'Driving' => ['owner', '2026-06-15 05:00', 'on_way'], 'There now' => ['vik', '2026-06-15 05:30', 'on_site'],
        'Closed' => ['owner', '2026-06-02', 'closed'], 'Sent' => ['vik', '2026-06-10', 'reported'], 'Open one' => [null, '2026-06-22', 'booked'], 'In May' => ['vik', '2026-05-10', 'approved'], 'Dropped' => ['vik', '2026-06-10', 'cancelled']];
    foreach ($visits as $name => [$visitor, $at, $step]) {
        dashTask($studio, dashLead($studio, $name), $visitor, 'site_visit', $at, dashStep($step));
    }
    Desk::as($this, $studio, 'lila');
    $popup = $this->get(Desk::APP.'/dashboard/site-visits?'.str_replace('{vik}', $studio['vik']->public_id, $query))->assertOk();

    foreach (array_keys($visits) as $name) {
        expect(str_contains($popup->getContent(), '<th scope="row">'.$name.'<'))->toBe(in_array($name, $sees, true), $name);
    }
    expect(dashTotal($popup))->toBe(count($sees))->and(dashRows($popup))->toBe(count($sees));
})->with([
    'this month by default' => ['', ['Booked', 'Said yes', 'Driving', 'There now', 'Closed', 'Sent', 'Open one']],
    'the period of the page' => ['period=last_month', ['In May']],
    'all dates' => ['dates=all', ['Booked', 'Said yes', 'Driving', 'There now', 'Closed', 'Sent', 'Open one', 'In May']],
    'today' => ['dates=today', ['Said yes', 'Driving', 'There now']],
    'own dates win over the period' => ['period=last_month&dates=today', ['Said yes', 'Driving', 'There now']],
    'one visitor' => ['visitor={vik}', ['Booked', 'Said yes', 'There now', 'Sent']],
    'nobody yet' => ['visitor=none', ['Open one']],
    'not confirmed' => ['state=unconfirmed', ['Booked', 'Open one']],
    'confirmed, as the card counts it' => ['state=confirmed', ['Said yes', 'Driving', 'There now', 'Closed', 'Sent']],
    'on the way' => ['state=on_way', ['Driving']],
    'on site' => ['state=on_site', ['There now']],
    'done' => ['state=done', ['There now', 'Closed', 'Sent']],
    'report sent' => ['state=reported', ['Sent']],
    'report missing' => ['state=report_due', ['Driving', 'There now', 'Closed']],
    'all three together' => ['dates=all&visitor={vik}&state=reported', ['Sent', 'In May']],
]);

it('opens the panel only for whoever reads the visits of the team', function (string $who, int $status): void {
    $studio = Desk::studio($this);
    Desk::as($this, $studio, $who);

    $this->get(Desk::APP.'/dashboard/site-visits')->assertStatus($status);
})->with([['owner', 200], ['mona', 200], ['lila', 200], ['vik', 404], ['sara', 404], ['bela', 404], ['esha', 404], ['vera', 404]]);

it('refuses a panel filter it does not know', function (string $query, string $field): void {
    $studio = Desk::studio($this);
    Desk::as($this, $studio, 'owner');

    $this->getJson(Desk::APP.'/dashboard/site-visits?'.$query)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([['visitor=5', 'visitor'], ['visitor=none2', 'visitor'], ['dates=2026', 'dates'], ['state=lost', 'state']]);

it('lists the visits of one visitor on the Site Visits page', function (string $who, string $visitor, array $sees): void {
    $studio = Desk::studio($this);
    dashTask($studio, dashLead($studio, 'Vik client'), 'vik', 'site_visit', '+1 day');
    dashTask($studio, dashLead($studio, 'Owner client'), 'owner', 'site_visit', '+1 day');
    Desk::as($this, $studio, $who);
    $names = $this->get(Desk::APP.'/site-visits?visitor='.$studio[$visitor]->public_id)->assertOk()->viewData('visits')->getCollection()->pluck('lead_name')->all();

    expect($names)->toBe($sees);
})->with([
    'Owner picks Vik' => ['owner', 'vik', ['Vik client']], 'Owner picks themself' => ['owner', 'owner', ['Owner client']], 'Site Visitor Lead picks the Owner' => ['lila', 'owner', ['Owner client']],
    'somebody without a visit' => ['owner', 'sohan', []], 'Vik still sees only his own' => ['vik', 'owner', []], 'Vik picks himself' => ['vik', 'vik', ['Vik client']],
]);

// ---------------------------------------------------------------- 4. what is not theirs is not there

it('opens an alert only for the roles whose dashboard has it', function (string $alert, array $allowed): void {
    $studio = Desk::studio($this);
    foreach (['owner', 'mona', 'sara', 'vik', 'lila', 'bela', 'esha', 'vera'] as $who) {
        Desk::as($this, $studio, $who);
        $this->get(Desk::APP.'/dashboard/alerts/'.$alert)->assertStatus(in_array($who, $allowed, true) ? 200 : 404);
    }
})->with([
    ['unassigned', ['owner', 'mona']], ['untouched', ['owner', 'mona', 'sara']], ['boq-ready', ['owner', 'mona', 'sara']],
    ['visits-unassigned', ['owner', 'mona', 'lila']], ['visits-today', ['owner', 'mona', 'vik', 'lila']], ['report-review', ['owner', 'lila']],
    ['boq-waiting', ['owner', 'mona', 'bela']], ['boq-review', ['owner', 'mona', 'bela', 'esha', 'vera']], ['no-such-alert', []],
]);

it('never shows the work of another studio', function (string $path): void {
    $other = Desk::studio($this);
    dashWaiting($other);
    dashCall($other, dashLead($other, 'Foreign client'), 'sara');
    $studio = Desk::studio($this);
    Desk::as($this, $studio, 'owner');
    $answer = $this->get(Desk::APP.str_replace(['{member}', '{vik}'], [$other['sara']->public_id, $other['vik']->public_id], $path));

    if (str_contains($path, '/members/')) {
        $answer->assertNotFound();

        return;
    }
    $answer->assertOk()->assertDontSee('Foreign client')->assertDontSee('Untouched one')->assertDontSee('Visit today');
    // The id the reader typed comes back in links; it finds nothing.
    str_contains($path, '{vik}') ? expect(dashRows($answer))->toBe(0) : $answer->assertDontSee($other['vik']->public_id);
})->with(['/?view=admin', '/?view=calling&member={member}', '/?view=site&period=year', '/dashboard/alerts/untouched', '/dashboard/alerts/unassigned?member={member}', '/dashboard/alerts/visits-today',
    '/dashboard/members/{member}', '/dashboard/site-visits?dates=all', '/dashboard/site-visits?dates=all&visitor={vik}']);

it('prints names as text', function (): void {
    $studio = Desk::studio($this);
    $name = '<img src=x onerror=alert(1)>';
    $lead = dashLead($studio, $name, 'sara', '-3 days', [], 'request');
    dashTask($studio, $lead, 'vik', 'site_visit', '+1 hour', ['location' => $name]);
    DB::table('users')->where('id', $studio['sara']->user->id)->update(['name' => $name]);
    Desk::as($this, $studio, 'owner');

    foreach (['/', '/?view=calling', '/?view=site', '/dashboard/alerts/untouched', '/dashboard/alerts/visits-today', '/dashboard/alerts/boq-waiting', '/dashboard/site-visits', '/dashboard/members/'.$studio['sara']->public_id] as $path) {
        $this->get(Desk::APP.$path)->assertOk()->assertDontSee($name, false)->assertSee('&lt;img src=x', false);
    }
});

// ---------------------------------------------------------------- the lists behind the cards

it('filters the leads the cards link to', function (array $filter, array $names): void {
    $studio = Desk::studio($this);
    dashLead($studio, 'Never called', 'sara', '-3 days');
    dashLead($studio, 'Just in', 'sara', '-23 hours');
    dashLead($studio, 'A day old', 'sara', '-24 hours');
    dashCall($studio, dashLead($studio, 'Called', 'sara', '-3 days'), 'sara');
    dashTask($studio, dashLead($studio, 'Approved, no BOQ', 'sara', '-1 hour'), 'vik', 'site_visit', '-1 day', dashStep('approved'));
    dashTask($studio, dashLead($studio, 'Approved, BOQ on', 'sara', '-1 hour', [], 'switch'), 'vik', 'site_visit', '-1 day', dashStep('approved'));
    dashTask($studio, dashLead($studio, 'Only sent', 'sara', '-1 hour'), 'vik', 'site_visit', '-1 day', dashStep('reported'));
    $closed = DB::table('lead_statuses')->where('tenant_id', $studio['tenant'])->where('stage', 'closed')->value('id');
    dashLead($studio, 'Lost', 'sara', '-3 days', ['status_id' => $closed]);

    $found = Desk::inStudio($studio, fn () => app(LeadDirectory::class)->list($filter)->pluck('lead.name')->sort()->values()->all());
    expect($closed)->not->toBeNull()->and($found)->toBe($names);
})->with([
    'no call in 24 hours' => [['calls' => 'late'], ['A day old', 'Never called']],
    'report approved' => [['visit_state' => 'approved'], ['Approved, BOQ on', 'Approved, no BOQ']],
    'BOQ not turned on' => [['boq_state' => 'off'], ['A day old', 'Approved, no BOQ', 'Called', 'Just in', 'Lost', 'Never called', 'Only sent']],
    'ready for BOQ' => [['view' => 'active', 'visit_state' => 'approved', 'boq_state' => 'off'], ['Approved, no BOQ']],
]);

it('knows every queue of the desk by the same name everywhere', function (): void {
    expect(array_keys(BoqDesk::QUEUES))->toBe(['waiting', 'building', 'review', 'returned', 'approved', 'final']);
});

// ---------------------------------------------------------------- the quick icons of a popup line

/** The lines of a popup by name: how the call icon works, who WhatsApp opens, and the links of the line. */
function dashIcons(TestResponse $popup): array
{
    $lines = [];
    foreach (array_slice(explode('<li class="wd-row-item">', $popup->getContent()), 1) as $line) {
        preg_match('~<strong><a href="([^"]+)">([^<]+)</a>~', $line, $name);
        preg_match('~is-call"[^>]*data-drawer-url="([^"]+)"~s', $line, $drawer);
        preg_match('~is-whatsapp" href="https://wa\.me/(\d+)"~', $line, $whatsapp);
        preg_match('~is-copy" data-copy-text="([^"]+)"~', $line, $copy);
        preg_match('~is-crm-chat" href="([^"]+)"~', $line, $chat);
        $lines[html_entity_decode($name[2])] = [
            'call' => match (true) {
                str_contains($drawer[1] ?? '', '/team-calls/') => 'team', $drawer !== [] => 'drawer', preg_match('~is-call"[^>]* href="tel:~', $line) === 1 => 'dial', default => 'none'
            },
            'drawer' => html_entity_decode($drawer[1] ?? ''), 'whatsapp' => $whatsapp[1] ?? null, 'copy' => $copy[1] ?? null,
            'line' => html_entity_decode($name[1]), 'chat' => html_entity_decode($chat[1] ?? ''),
        ];
    }

    return $lines;
}

it('gives every line of a popup the icons its reader may use, and each of them opens', function (string $who, string $view, array $alerts): void {
    config(['whatsapp.enabled' => true]);
    $studio = Desk::studio($this);
    dashWaiting($studio);
    Desk::as($this, $studio, $who);
    $page = $this->get(Desk::APP.'/?view='.$view)->assertOk()->getContent();
    expect(substr_count($page, 'id="log-call-drawer"'))->toBe(1);

    foreach ($alerts as $alert => $expected) {
        $lines = dashIcons($this->get(Desk::APP.'/dashboard/alerts/'.$alert.'?view='.$view)->assertOk());
        expect($lines)->not->toBe([], $alert);
        foreach ($lines as $name => $line) {
            $call = is_array($expected) ? $expected[$name] : $expected;
            $phone = DB::table('leads')->where('tenant_id', $studio['tenant'])->where('name', $name)->value('phone');
            expect($line['call'])->toBe($call, "$alert: $name")
                ->and($line['whatsapp'])->toBe(substr($phone, 1), "$alert: $name")
                ->and($line['copy'])->toBe($phone, "$alert: $name")
                ->and($line['chat'] !== '')->toBe($call === 'drawer', "$alert: $name");
            $this->get($line['line'])->assertOk();
            if ($call === 'drawer') {
                $this->get($line['chat'])->assertOk();
                $this->get($line['drawer'])->assertOk()->assertSee('name="from_page" value="dashboard"', false)->assertSee('data-panel-mutation', false)->assertSee($name);
            }
            if ($call === 'team') {
                // The short panel of the visit team: its own answers, never the lead status or follow-up of Sales.
                $this->get($line['drawer'])->assertOk()->assertSee($name)->assertDontSee('name="disposition"', false)->assertDontSee('name="follow_up_', false);
            }
        }
    }
})->with([
    'Owner, admin view' => ['owner', 'admin', ['unassigned' => 'drawer', 'untouched' => 'drawer', 'overdue' => 'drawer', 'report-due' => 'drawer', 'report-done' => 'drawer']],
    'Owner, site view' => ['owner', 'site', ['visits-today' => 'drawer', 'visits-unassigned' => 'drawer', 'report-review' => 'drawer']],
    'Manager, admin view' => ['mona', 'admin', ['unassigned' => 'drawer', 'untouched' => 'drawer', 'overdue' => 'drawer', 'report-due' => 'drawer', 'report-done' => 'drawer']],
    'Sales, own leads' => ['sara', 'calling', ['untouched' => 'drawer', 'overdue' => 'drawer', 'due-today' => 'drawer', 'visits-booked' => 'drawer', 'boq-ready' => 'drawer']],
    'another Sales member' => ['sohan', 'calling', ['untouched' => 'drawer']],
    'Site Visitor, own short call' => ['vik', 'site', ['visits-today' => 'team', 'visits-overdue' => 'team', 'report-due' => 'team', 'report-done' => ['Report sent' => 'team', 'Report approved' => 'dial']]],
    'Site Visitor Lead, own short call' => ['lila', 'site', ['visits-unassigned' => 'team', 'report-due' => 'team', 'report-review' => 'team']],
]);

it('offers the full call drawer to a visitor who also handles leads only on the leads they hold, and the short one on the others', function (): void {
    $studio = Desk::studio($this);
    $studio['cust'] = Desk::member($studio['tenant'], 'sales', 'Calls And Visits', ['leads.edit', 'site_visits.edit']);
    foreach (['Own lead' => 'cust', 'Lead of Sara' => 'sara', 'Lead of nobody' => 'nobody'] as $name => $holder) {
        dashTask($studio, dashLead($studio, $name, $holder), 'cust', 'site_visit', '+2 hours');
    }
    Desk::as($this, $studio, 'cust');
    $lines = dashIcons($this->get(Desk::APP.'/dashboard/alerts/visits-today?view=site')->assertOk());

    expect(array_map(fn (array $line): string => $line['call'], $lines))->toEqualCanonicalizing(['Own lead' => 'drawer', 'Lead of Sara' => 'team', 'Lead of nobody' => 'team']);
    foreach (['sara', 'nobody'] as $holder) {
        $foreign = dashLead($studio, 'Foreign '.$holder, $holder);
        $this->get(Desk::APP.'/leads/'.$foreign->url_reference.'/call-drawer?from=dashboard')->assertForbidden();
    }
});

it('opens WhatsApp on the number the client gave for it, or else on the phone', function (?string $phone, mixed $given, ?string $opens): void {
    config(['whatsapp.enabled' => true]);
    $studio = Desk::studio($this);
    dashLead($studio, 'Client', 'sara', '-3 days', ['phone' => $phone, 'intake' => $given === false ? null : json_encode(['whatsapp' => $given])]);
    Desk::as($this, $studio, 'sara');
    $line = dashIcons($this->get(Desk::APP.'/dashboard/alerts/untouched')->assertOk())['Client'];

    expect($line['whatsapp'])->toBe($opens)
        ->and($line['copy'])->toBe($phone)
        ->and($line['call'])->toBe($phone === null ? 'none' : 'drawer')
        ->and($line['chat'] !== '')->toBe($opens !== null);
})->with([
    'ten digits' => ['9812345678', false, '919812345678'], 'with 0 before it' => ['09812345678', false, '919812345678'], 'with the country' => ['+919812345678', false, '919812345678'],
    'another number for WhatsApp' => ['+919812345678', '98111 22333', '919811122333'], 'WhatsApp is no number' => ['+919812345678', 'same as phone', '919812345678'],
    'WhatsApp saved as a list' => ['+919812345678', ['x'], '919812345678'], 'only a WhatsApp number' => [null, '9811122333', '919811122333'], 'no number at all' => [null, false, null],
]);

it('comes back to the same dashboard after a call is saved from a popup', function (string $from, string $to): void {
    $studio = Desk::studio($this);
    $lead = dashLead($studio, 'Client', 'sara', '-3 days');
    Desk::as($this, $studio, 'owner');
    $from = str_replace('{sara}', $studio['sara']->public_id, $from);
    $save = $this->withHeader('Referer', $from)->post(Desk::APP.'/leads/'.$lead->public_id.'/call-outcome', [
        'connection' => 'Not connected', 'disposition' => 'Busy', 'follow_up_preset' => 'none', 'from_page' => 'dashboard', 'request_key' => (string) Str::uuid(),
    ]);

    $save->assertRedirect($to = str_replace('{sara}', $studio['sara']->public_id, $to));
    $this->get($to)->assertOk()->assertSee('Call outcome saved.');
    expect(DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.call')->count())->toBe(1);
})->with([
    'plain' => [Desk::APP.'/', Desk::APP.'/'], 'with its choices' => [Desk::APP.'/?view=calling&period=last_month&member={sara}', Desk::APP.'/?view=calling&period=last_month&member={sara}'],
    'from another page' => [Desk::APP.'/leads?calls=late', Desk::APP], 'from another site' => ['https://evil.test/?view=admin', Desk::APP], 'a look-alike address' => [Desk::APP.'.evil.test/?view=admin', Desk::APP],
]);

it('ends with where the leads came from', function (string $who, string $view, bool $shown): void {
    $studio = Desk::studio($this);
    dashWaiting($studio);
    $page = dashOpen($this, $studio, $who, '?view='.$view)->getContent();
    preg_match_all('~<h2[^>]*>\s*([^<]+?)\s*<~', Str::before(Str::after($page, '<div class="wd">'), 'id="dashboard-popup"'), $titles);

    expect(end($titles[1]) === 'Lead Source Conversion')->toBe($shown)->and(substr_count($page, 'Lead Source Conversion'))->toBe($shown ? 1 : 0);
})->with([['owner', 'calling', true], ['owner', 'site', false], ['mona', 'calling', true], ['sara', 'calling', true], ['vik', 'site', false], ['bela', 'site', false]]);

it('shows sources, telecallers and the site visit team in one row of the admin view', function (string $who, string $period, string $label): void {
    $studio = Desk::studio($this);
    dashWaiting($studio);
    $page = dashOpen($this, $studio, $who, '?view=admin&period='.$period)->getContent();
    preg_match_all('~<h2>([^<]+)</h2>~', Str::before(Str::after($page, 'class="wd-row wd-row-trio"'), 'class="wd-row '), $titles);

    expect($titles[1])->toBe(['Lead Source Conversion', 'Telecaller Performance', 'Site Visit Team'])
        ->and(array_map(fn (string $title): int => substr_count($page, '<h2>'.$title.'</h2>'), $titles[1]))->toBe([1, 1, 1])
        ->and($page)->toContain($label.' · Leads → Visits → Conv', $label.' · Assigned → Done → Conv');
})->with(['owner', 'mona'])->with([['month', 'This Month'], ['last_month', 'Last Month'], ['quarter', 'Last 3 Months'], ['year', 'This Year']]);
