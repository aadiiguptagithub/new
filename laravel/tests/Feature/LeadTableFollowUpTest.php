<?php

// Follow-ups from the Leads table, and the bottom menu of a phone.
//  1. Whoever may edit a lead plans, moves, finishes and cancels its follow-ups in a drawer of the table and comes back
//     to the same filtered list. A lead somebody may not open gives nothing away.
//  2. The five shortcuts of a phone are always links the side menu shows this person, and the side menu keeps them all.

use App\Domain\Identity\Panel;
use App\Support\BottomNav;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const LTF_APP = 'http://app.atelier.test';

/** @return array{tenant: int, lead: object, member: string, membership: int, user: int} */
function leadTableStudio(TestCase $test): array
{
    return (function (): array {
        $this->withCredentials();
        $fixture = $this->entitlementFixture();
        $this->signIntoPanel($fixture['user']);
        $id = $this->postJson(LTF_APP.'/api/v1/leads', ['name' => 'Table lead', 'email' => 'table@example.test', 'source' => 'manual', 'request_key' => (string) Str::uuid()])
            ->assertCreated()->json('data.id');
        $membership = DB::table('memberships')->where('tenant_id', $fixture['tenant']->id)->where('user_id', $fixture['user']->id)->first();

        return ['tenant' => (int) $fixture['tenant']->id, 'lead' => DB::table('leads')->where('public_id', $id)->first(), 'member' => $membership->public_id, 'membership' => (int) $membership->id, 'user' => (int) $fixture['user']->id];
    })->call($test);
}

/** @param  array<string, string>  $change */
function planFromTable(TestCase $test, array $studio, array $change = [], string $from = LTF_APP.'/leads'): TestResponse
{
    return $test->from($from)->post(LTF_APP.'/follow-ups', $change + [
        'work_form' => 'lead-follow-up', 'return_to' => 'leads', 'lead' => $studio['lead']->public_id, 'assignee' => $studio['member'],
        'task_type' => 'call', 'title' => 'Ask for the floor plan', 'tz' => 'Asia/Kolkata',
        'starts_at' => now('Asia/Kolkata')->addDay()->format('Y-m-d\TH:i'), 'request_key' => (string) Str::uuid(),
    ]);
}

test('the drawer of the table opens empty, and lists what is planned afterwards', function () {
    $studio = leadTableStudio($this);
    $drawer = LTF_APP.'/leads/'.$studio['lead']->url_reference.'/follow-ups';

    $this->get(LTF_APP.'/leads')->assertOk()->assertSee('data-dialog-open="lead-follow-up-drawer"', false)->assertSee($drawer, false);
    $this->get($drawer)->assertOk()->assertSee('Save follow-up')->assertSee('name="return_to" value="leads"', false)->assertDontSee('Mark done');
    planFromTable($this, $studio)->assertRedirect(LTF_APP.'/leads');
    $this->get(LTF_APP.'/leads')->assertOk()->assertSee('Follow-up scheduled.');
    $this->get($drawer)->assertOk()->assertSee('Ask for the floor plan')->assertSee('Mark done')->assertSee('Cancel follow-up')->assertSee('Change date or person');
});

test('saving goes back to the list as it was filtered, and never to another address', function (string $from, string $to) {
    planFromTable($this, leadTableStudio($this), from: $from)->assertRedirect($to);
})->with([
    'plain list' => [LTF_APP.'/leads', LTF_APP.'/leads'],
    'filtered second page' => [LTF_APP.'/leads?view=overdue&page=2', LTF_APP.'/leads?view=overdue&page=2'],
    'search' => [LTF_APP.'/leads?search=table', LTF_APP.'/leads?search=table'],
    'another page of the panel' => [LTF_APP.'/projects', LTF_APP.'/leads'],
    'another website' => ['https://other.example/leads?x=1', LTF_APP.'/leads'],
    'a look-alike host' => ['http://app.atelier.test.other.example/leads?x=1', LTF_APP.'/leads'],
]);

test('a planned follow-up can be moved, finished and cancelled from the table', function (array $change, string $state) {
    $studio = leadTableStudio($this);
    planFromTable($this, $studio)->assertRedirect();
    $task = DB::table('lead_tasks')->where('lead_id', $studio['lead']->id)->first();
    $change = array_map(fn ($value) => $value === 'member' ? $studio['member'] : ($value === 'later' ? now('Asia/Kolkata')->addDays(3)->format('Y-m-d\TH:i') : $value), $change);

    $this->from(LTF_APP.'/leads?view=active')
        ->patch(LTF_APP.'/leads/'.$studio['lead']->url_reference.'/tasks/'.$task->public_id.(isset($change['starts_at']) ? '/reschedule' : ''), $change + ['return_to' => 'leads'])
        ->assertRedirect(LTF_APP.'/leads?view=active');
    $after = DB::table('lead_tasks')->where('id', $task->id)->first();
    expect($after->state)->toBe($state)
        ->and($after->starts_at !== $task->starts_at)->toBe(array_key_exists('starts_at', $change));
})->with([
    'moved' => [['starts_at' => 'later', 'tz' => 'Asia/Kolkata', 'assignee' => 'member'], 'open'],
    'finished' => [['state' => 'complete'], 'complete'],
    'cancelled' => [['state' => 'cancelled'], 'cancelled'],
]);

test('bad input is refused and plans nothing', function (array $change) {
    $studio = leadTableStudio($this);
    planFromTable($this, $studio, $change);
    expect(DB::table('lead_tasks')->where('lead_id', $studio['lead']->id)->count())->toBe(0);
})->with([
    'no date' => [['starts_at' => '']],
    'unknown person' => [['assignee' => '01AAAAAAAAAAAAAAAAAAAAAAAA']],
    'unknown type' => [['task_type' => 'party']],
    'a site visit in disguise' => [['task_type' => 'site_visit']],
]);

test('the drawer follows the rights of the person', function (string $role, bool $own, int $status) {
    $studio = leadTableStudio($this);
    DB::table('memberships')->where('id', $studio['membership'])->update(['role' => $role]);
    DB::table('leads')->where('id', $studio['lead']->id)->update(['assignee_id' => $own ? $studio['membership'] : null]);

    $this->get(LTF_APP.'/leads/'.$studio['lead']->url_reference.'/follow-ups')->assertStatus($status);
})->with([
    'owner' => ['owner', false, 200],
    'manager' => ['manager', false, 200],
    'sales, own lead' => ['sales', true, 200],
    'sales, somebody else’s lead' => ['sales', false, 403],
    'viewer' => ['viewer', false, 403],
]);

test('a lead of another studio is not found', function () {
    $other = leadTableStudio($this);
    $studio = leadTableStudio($this);

    $this->get(LTF_APP.'/leads/'.$other['lead']->public_id.'/follow-ups')->assertNotFound();
    planFromTable($this, ['lead' => $other['lead']] + $studio);
    expect(DB::table('lead_tasks')->where('lead_id', $other['lead']->id)->count())->toBe(0);
});

test('the bottom menu is a part of the side menu for every role', function (string $role) {
    $studio = leadTableStudio($this);
    DB::table('memberships')->where('id', $studio['membership'])->update(['role' => $role]);
    $html = $this->get(LTF_APP.'/notifications')->assertOk()->getContent();

    preg_match('/<nav class="bottom-nav".*?<\/nav>/s', $html, $bottom);
    preg_match_all('/<a[^>]+href="([^"]+)"/', $bottom[0] ?? '', $links);
    $rest = str_replace($bottom[0] ?? '', '', $html);
    expect(count($links[1]))->toBeGreaterThan(1)->toBeLessThanOrEqual(5)
        ->and(substr_count($bottom[0], 'is-centre'))->toBeLessThanOrEqual(1);
    foreach ($links[1] as $link) {
        expect($rest)->toContain('href="'.$link.'"');
    }
})->with(['owner', 'manager', 'sales', 'site_visitor_lead', 'site_visitor', 'boq_lead', 'estimator', 'viewer']);

test('the raised button stands in the middle', function (array $labels, array $order, ?string $centre) {
    $links = array_map(fn ($label) => ['label' => $label, 'icon' => 'grid', 'href' => '/'.Str::slug($label)], $labels);
    $items = BottomNav::items(Panel::Workspace, ['menu' => $links]);

    expect(array_column($items, 'label'))->toBe($order)
        ->and(collect($items)->firstWhere('centre', true)['label'] ?? null)->toBe($centre);
})->with([
    'everything' => [['Dashboard', 'Today’s Work', 'Leads', 'Site Visits', 'BOQ Builder', 'Quotations'], ['Dashboard', 'Today’s Work', 'Leads', 'Site Visits', 'BOQ Builder'], 'Leads'],
    'a BOQ maker' => [['Dashboard', 'BOQ Builder', 'Rate Catalogue'], ['Dashboard', 'BOQ Builder', 'Rate Catalogue'], 'BOQ Builder'],
    'a site visitor' => [['Dashboard', 'Today’s Work', 'Site Visits'], ['Dashboard', 'Site Visits', 'Today’s Work'], 'Site Visits'],
    'only the dashboard' => [['Dashboard'], ['Dashboard'], null],
    'nothing' => [[], [], null],
]);
