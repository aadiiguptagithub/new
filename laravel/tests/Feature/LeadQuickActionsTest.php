<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

beforeEach(function (): void {
    $this->travelTo('2026-06-15 06:00:00');
    config(['whatsapp.enabled' => true]);
});

/** One lead with one open task: a follow-up of its holder, or a site visit of the visitor. */
function quickLead(array $studio, string $name, string $holder, string $kind = 'follow_up', string $worker = 'sara', array $task = [], array $lead = []): object
{
    $row = Desk::lead($studio, $name, $holder, 'none');
    DB::table('leads')->where('id', $row->id)->update($lead + ['email' => null]);
    DB::table('lead_tasks')->insert($task + [
        'public_id' => $public = (string) Str::ulid(), 'tenant_id' => $studio['tenant'], 'lead_id' => $row->id, 'assignee_id' => $studio[$worker]->id,
        'kind' => $kind, 'task_type' => $kind === 'site_visit' ? 'site_visit' : 'call', 'state' => 'open', 'starts_at' => '2026-06-15 08:00:00', 'title' => 'Task of '.$name,
        'location' => $kind === 'site_visit' ? 'Civil Lines' : null, 'request_key' => hash('sha256', $public), 'request_fingerprint' => hash('sha256', 'x'.$public),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return DB::table('leads')->where('id', $row->id)->first();
}

/** Calls and a remark on a lead, so that Worked Leads lists it. */
function workedLead(array $studio, string $name, string $holder, string $caller = 'sara', array $lead = []): object
{
    $row = Desk::lead($studio, $name, $holder, 'none');
    DB::table('leads')->where('id', $row->id)->update($lead + ['email' => null, 'phone' => '9812345678']);
    foreach ([['lead.call', null, ['connection' => 'Not connected', 'disposition' => 'Busy', 'attempt_status' => 'busy'], '2026-06-14 05:00:00'], ['lead.call', 'Wants a walnut kitchen', ['connection' => 'Connected', 'disposition' => 'Interested', 'attempt_status' => 'picked'], '2026-06-15 05:00:00']] as [$kind, $body, $details, $at]) {
        DB::table('lead_activity')->insert(['tenant_id' => $studio['tenant'], 'lead_id' => $row->id, 'user_id' => $studio[$caller]->user->id, 'kind' => $kind, 'body' => $body, 'details' => json_encode($details), 'request_key' => hash('sha256', $name.$at), 'created_at' => $at]);
    }

    return DB::table('leads')->where('id', $row->id)->first();
}

/** @return list<string> the lines of a lead list */
function leadLines(TestResponse $page): array
{
    return array_map(fn (string $line): string => Str::before($line, '</tr>'), array_slice(explode('<tr class="ld-row">', $page->getContent()), 1));
}

/** @return array<string, array{call: string, whatsapp: ?string, chat: ?string, copy: ?string, order: string}> the quick icons of every line, by lead */
function quickIcons(TestResponse $page): array
{
    $lines = [];
    foreach (array_slice(preg_split('~<div (?=[^>]*ld-hover-actions)~', $page->getContent()), 1) as $line) {
        $line = Str::before($line, '</div>');
        preg_match('~aria-label="Quick actions for ([^"]+)"~', $line, $name);
        preg_match('~is-call"[^>]*data-drawer-url="([^"]+)"~s', $line, $drawer);
        preg_match('~is-whatsapp" href="https://wa\.me/(\d+)"~', $line, $whatsapp);
        preg_match('~is-crm-chat" href="([^"]+)"~', $line, $chat);
        preg_match('~is-copy" data-copy-text="([^"]+)"~', $line, $copy);
        preg_match_all('~ld-quick-icon is-([a-z-]+)~', $line, $order);
        $lines[html_entity_decode($name[1])] = [
            'call' => $drawer !== [] ? html_entity_decode($drawer[1]) : (preg_match('~is-call"[^>]*href="tel:~', $line) === 1 ? 'dial' : 'none'),
            'whatsapp' => $whatsapp[1] ?? null, 'chat' => $chat[1] ?? null, 'copy' => $copy[1] ?? null, 'order' => implode(' ', $order[1]),
        ];
    }

    return $lines;
}

it('gives a line call, WhatsApp, the chat in the CRM and copy, and all of them open', function (string $who, string $path, string $from, string $kind): void {
    $studio = Desk::studio($this);
    $lead = quickLead($studio, 'Asha & Sons', 'sara', $kind, $kind === 'site_visit' ? 'vik' : 'sara', lead: ['phone' => '+919812345678']);
    Desk::as($this, $studio, $who);
    $icons = quickIcons($this->get(Desk::APP.$path)->assertOk())['Asha & Sons'];

    expect($icons['order'])->toBe('call whatsapp crm-chat copy')
        ->and($icons['whatsapp'])->toBe('919812345678')->and($icons['copy'])->toBe('+919812345678');
    $this->get($icons['call'])->assertOk()->assertSee('name="from_page" value="'.$from.'"', false)->assertSee('Asha &amp; Sons', false);
    // A site visit opens the chat of its client in WhatsApp > Chats, a lead its own WhatsApp tab.
    expect($icons['chat'])->toBe($path === '/site-visits' ? Desk::APP.'/whatsapp/chats?lead='.$lead->url_reference : Desk::APP.'/leads/'.$lead->url_reference.'/whatsapp');
    $this->get($icons['chat'])->assertOk();
    expect($this->get(Desk::APP.$path)->getContent())->toContain('id="log-call-drawer"');
})->with([
    'Owner, Leads' => ['owner', '/leads', 'leads', 'follow_up'], 'Manager, Leads' => ['mona', '/leads', 'leads', 'follow_up'], 'Sales, Leads' => ['sara', '/leads', 'leads', 'follow_up'],
    'Owner, Follow-ups' => ['owner', '/follow-ups', 'followups', 'follow_up'], 'Manager, Follow-ups' => ['mona', '/follow-ups', 'followups', 'follow_up'], 'Sales, Follow-ups' => ['sara', '/follow-ups', 'followups', 'follow_up'],
    'the agenda' => ['owner', '/follow-ups?view=agenda', 'followups', 'follow_up'], "Today's Work" => ['sara', '/todays-work', 'work', 'follow_up'],
    'a visit among the follow-ups' => ['owner', '/follow-ups', 'followups', 'site_visit'], 'Owner, Site Visits' => ['owner', '/site-visits', 'visits', 'site_visit'],
]);

it('shows a line of Worked Leads and of the Archive like a line of Leads', function (string $who, string $path): void {
    $studio = Desk::studio($this);
    $lead = workedLead($studio, 'Asha & Sons', 'sara', lead: ['archived_at' => $path === '/archive' ? now() : null]);
    Desk::as($this, $studio, $who);
    $page = $this->get(Desk::APP.$path)->assertOk()->assertSee('id="quick-remark-drawer"', false)->assertSee('id="log-call-drawer"', false)->assertDontSee('>Rep</th>', false)->assertDontSee('>Dials</th>', false)->assertDontSee('Assigned to');
    $lines = leadLines($page);
    $icons = quickIcons($page)['Asha & Sons'];

    expect($lines)->toHaveCount(1)->and($icons['order'])->toBe('call whatsapp crm-chat copy')
        ->and($lines[0])->toContain('ld-lead-cell', '2 calls · Picked', 'Interested', $studio['sara']->user->name, 'Wants a walnut kitchen', 'Add remark', '<span>View</span>', 'Log call outcome', 'Schedule site visit')
        ->and(substr_count($page->getContent(), 'data-owner-picks='))->toBe(1);
    $this->get($icons['call'])->assertOk()->assertSee('name="from_page" value="'.($path === '/archive' ? 'leads' : 'worked').'"', false);
    $this->get($icons['chat'])->assertOk();
    // Who may change the owner, and who may archive, delete or restore, is the same as in Leads.
    foreach (['data-lead-assign-url' => in_array($who, ['owner', 'mona'], true), $path === '/archive' ? 'Restore lead' : 'Archive lead' => in_array($who, ['owner', 'mona'], true), 'Delete lead' => in_array($who, ['owner', 'mona'], true)] as $text => $there) {
        expect(str_contains($lines[0], $text))->toBe($there, $text);
        $path === '/worked-leads' && expect(str_contains(leadLines($this->get(Desk::APP.'/leads'))[0], $text))->toBe($there, 'Leads: '.$text);
    }
})->with([
    'Owner, Worked Leads' => ['owner', '/worked-leads'], 'Manager, Worked Leads' => ['mona', '/worked-leads'], 'Sales, Worked Leads' => ['sara', '/worked-leads'],
    'Owner, Archive' => ['owner', '/archive'], 'Manager, Archive' => ['mona', '/archive'],
]);

it('names the owner of a worked lead and the one who worked on it', function (string $holder, string $caller, string $owner, string $by): void {
    $studio = Desk::studio($this);
    workedLead($studio, 'Client', $holder, $caller);
    Desk::as($this, $studio, 'owner');
    $line = leadLines($this->get(Desk::APP.'/worked-leads')->assertOk())[0];
    $name = fn (string $who): string => $who === 'nobody' ? 'Unassigned' : e($studio[$who]->user->name);

    expect($line)->toContain('data-ld-cselect-label>'.$name($owner).($owner === 'owner' ? ' (Me)' : '').'</span>', '<small>by '.$name($by).'</small>');
})->with(['same person' => ['sara', 'sara', 'sara', 'sara'], 'worked by the Owner' => ['sara', 'owner', 'sara', 'owner'], 'own lead' => ['owner', 'sara', 'owner', 'sara'], 'nobody holds it' => ['nobody', 'mona', 'nobody', 'mona']]);

it('keeps the remark of the chosen dates in the line, and shows it whole when the card does not hold it', function (string $query, bool $shown): void {
    $studio = Desk::studio($this);
    workedLead($studio, 'Client', 'sara');
    Desk::as($this, $studio, 'owner');
    $line = leadLines($this->get(Desk::APP.'/worked-leads'.$query)->assertOk())[0];

    expect(str_contains($line, 'ld-remark-snippet'))->toBe($shown)->and($line)->toContain('Remarks (1)')->not->toContain('title="Wants a walnut kitchen"');
})->with(['all dates' => ['', true], 'only the day of the first call' => ['?window=custom&from=2026-06-14&to=2026-06-14', false], 'today' => ['?window=today', true]]);

it('lets a Site Visitor log a call, write and open the chat of the client, but shows no call panel of Sales and no lead', function (string $who): void {
    $studio = Desk::studio($this);
    $lead = quickLead($studio, 'Visit client', 'sara', 'site_visit', 'vik', lead: ['phone' => '+919812345678']);
    Desk::as($this, $studio, $who);
    $page = $this->get(Desk::APP.'/site-visits')->assertOk()->assertDontSee('/call-outcome', false);

    expect(quickIcons($page)['Visit client'])->toMatchArray(['call' => Desk::APP.'/team-calls/'.$lead->url_reference.'?from=visits', 'order' => 'call whatsapp crm-chat copy', 'chat' => Desk::APP.'/whatsapp/chats?lead='.$lead->url_reference]);
    $this->get(Desk::APP.'/whatsapp/chats?lead='.$lead->url_reference)->assertOk();
    $this->get(Desk::APP.'/leads/'.$lead->public_id.'/whatsapp')->assertForbidden();
    $this->get(Desk::APP.'/follow-ups')->assertForbidden();
})->with(['Site Visitor' => ['vik'], 'Site Visitor Lead' => ['lila']]);

it('opens the call panel and the chat only for the leads the member holds', function (string $path, string $kind): void {
    $studio = Desk::studio($this);
    $studio['cust'] = Desk::member($studio['tenant'], 'sales', 'Calls And Visits', ['leads.edit', 'site_visits.edit']);
    $foreign = [];
    foreach (['Own lead' => 'cust', 'Lead of Sara' => 'sara', 'Lead of nobody' => 'nobody'] as $name => $holder) {
        $foreign[$name] = quickLead($studio, $name, $holder, $kind, 'cust', lead: ['phone' => '9812345678']);
    }
    Desk::as($this, $studio, 'cust');
    $icons = quickIcons($this->get(Desk::APP.$path)->assertOk());

    expect(array_map(fn (array $line): string => $line['order'], $icons))->toEqualCanonicalizing([
        'Own lead' => 'call whatsapp crm-chat copy', 'Lead of Sara' => 'call whatsapp copy', 'Lead of nobody' => 'call whatsapp copy'])
        ->and($icons['Own lead']['call'])->toContain('/leads/');
    // Without the lead, a visitor still logs the calls of their own visits.
    foreach (['Lead of Sara', 'Lead of nobody'] as $name) {
        $kind === 'site_visit' ? expect($icons[$name]['call'])->toContain('/team-calls/') : expect($icons[$name]['call'])->toBe('dial');
    }
    $this->get(Desk::APP.'/leads/'.$foreign['Lead of Sara']->public_id.'/call-drawer')->assertForbidden();
})->with([['/follow-ups', 'follow_up'], ['/todays-work', 'follow_up'], ['/site-visits', 'site_visit']]);

it('has the same icons on a line of the BOQ requests and of the clients', function (string $who, string $path, string $call, bool $chats): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'accepted', 'Asha & Sons');
    DB::table('leads')->where('id', $lead->id)->update(['phone' => '9812345678', 'intake' => json_encode(['whatsapp' => '98111 22333'])]);
    Desk::convert($this, $studio, $lead, $quote);
    DB::table('clients')->where('tenant_id', $studio['tenant'])->update(['phone' => '9812345678']);
    Desk::as($this, $studio, $who);
    $page = $this->get(Desk::APP.$path)->assertOk();
    $icons = quickIcons($page)['Asha & Sons'];

    expect($icons['whatsapp'])->toBe('919811122333')->and($icons['copy'])->toBe('9812345678')
        ->and($icons['order'])->toBe($chats ? 'call whatsapp crm-chat copy' : 'call whatsapp copy')
        ->and(str_contains($page->getContent(), 'id="log-call-drawer"'))->toBe($call !== 'dial');
    if ($chats) {
        expect($icons['chat'])->toBe($path === '/boqs' ? Desk::APP.'/whatsapp/chats?lead='.$lead->url_reference : Desk::APP.'/leads/'.$lead->url_reference.'/whatsapp');
        $this->get($icons['chat'])->assertOk();
    }
    match ($call) {
        'dial' => expect($icons['call'])->toBe('dial'),
        'team' => $this->get($icons['call'])->assertOk()->assertSee('Details confirmed')->assertDontSee('from_page')->assertSee('Asha &amp; Sons', false),
        default => $this->get($icons['call'])->assertOk()->assertSee('name="from_page" value="'.$call.'"', false)->assertSee('Asha &amp; Sons', false),
    };
})->with([
    'Owner, BOQ requests' => ['owner', '/boqs', 'boq', true], 'Manager, BOQ requests' => ['mona', '/boqs', 'boq', true],
    'BOQ Lead, BOQ requests' => ['bela', '/boqs', 'team', true], 'BOQ Maker, own BOQ leads' => ['esha', '/boqs', 'team', true],
    'Owner, Clients' => ['owner', '/clients', 'clients', true], 'Manager, Clients' => ['mona', '/clients', 'clients', true], 'Sales, own client' => ['sara', '/clients', 'clients', true],
    'BOQ Lead, Clients' => ['bela', '/clients', 'team', false], 'BOQ Maker, Clients' => ['esha', '/clients', 'team', false], 'Viewer, Clients' => ['vera', '/clients', 'dial', false],
]);

it('shows only the icons a number is there for', function (?string $phone, mixed $given, string $order, ?string $opens): void {
    $studio = Desk::studio($this);
    quickLead($studio, 'Client', 'sara', 'site_visit', 'vik', lead: ['phone' => $phone, 'intake' => json_encode(['whatsapp' => $given])]);
    Desk::as($this, $studio, 'owner');

    foreach (['/leads', '/follow-ups', '/site-visits'] as $path) {
        $line = quickIcons($this->get(Desk::APP.$path)->assertOk())['Client'] ?? ['order' => '', 'whatsapp' => null];
        expect($line['order'])->toBe($order, $path)->and($line['whatsapp'])->toBe($opens, $path);
    }
})->with([
    'ten digits' => ['9812345678', null, 'call whatsapp crm-chat copy', '919812345678'], 'with 0 before it' => ['09812345678', null, 'call whatsapp crm-chat copy', '919812345678'],
    'another number for WhatsApp' => ['+919812345678', '98111 22333', 'call whatsapp crm-chat copy', '919811122333'], 'WhatsApp is no number' => ['+919812345678', 'same', 'call whatsapp crm-chat copy', '919812345678'],
    'only a WhatsApp number' => [null, '9811122333', 'whatsapp crm-chat', '919811122333'], 'too short for WhatsApp' => ['24012', null, 'call copy', null], 'no number at all' => [null, null, '', null],
]);

it('leaves the chat out while the WhatsApp module is switched off', function (string $path): void {
    config(['whatsapp.enabled' => false]);
    $studio = Desk::studio($this);
    quickLead($studio, 'Client', 'sara', 'site_visit', 'vik', lead: ['phone' => '9812345678']);
    Desk::as($this, $studio, 'owner');

    expect(quickIcons($this->get(Desk::APP.$path)->assertOk())['Client']['order'])->toBe('call whatsapp copy');
})->with(['/leads', '/follow-ups', '/site-visits']);

it('lists a task under its lead with everything the row said before', function (array $task, array $shown, array $hidden): void {
    $studio = Desk::studio($this);
    quickLead($studio, 'Client <b>', 'sara', task: $task, lead: ['phone' => '9812345678', 'email' => 'client@example.test']);
    Desk::as($this, $studio, 'owner');
    $page = $this->get(Desk::APP.'/follow-ups?due=all')->assertOk()->assertDontSee('Client <b>', false);
    $row = Str::before(Str::after($page->getContent(), '<tr class="ld-row">'), '</tr>');

    foreach (['Lead &amp; contact', 'Scheduled for (IST)', 'Assigned to', 'Task', 'Status', 'Actions'] as $head) {
        $page->assertSee($head.'</th>', false);
    }
    expect($row)->toContain('Client &lt;b&gt;', '9812345678', 'client@example.test', $studio['sara']->user->name, '>Open</a>', ...$shown);
    foreach ($hidden as $text) {
        expect($row)->not->toContain($text);
    }
})->with([
    'due today' => [[], ['Task of Client', '>Call</span>', '1:30 pm IST', 'Mon, 15 Jun 2026', '>Today<', 'ld-tone-green', 'Normal priority', 'Reschedule', 'Snooze 2h', '>Done<'], []],
    'late and urgent' => [['starts_at' => '2026-06-10 05:00:00', 'priority' => 'high', 'notes' => 'Bring "walnut" samples'], ['>Overdue<', 'ld-tone-red', 'High priority', 'Bring &quot;walnut&quot; samples'], []],
    'later' => [['starts_at' => '2026-06-20 05:00:00', 'task_type' => 'quotation'], ['>Upcoming<', 'Send quotation'], []],
    'put aside' => [['snoozed_until' => '2026-06-15 09:00:00'], ['>Snoozed<', 'ld-tone-grey', '>Resume<'], ['Snooze 2h']],
    'finished' => [['state' => 'complete', 'finished_at' => '2026-06-15 05:00:00'], ['>Completed<', 'ld-tone-green'], ['Reschedule', '>Done<']],
    'called off' => [['state' => 'cancelled', 'finished_at' => '2026-06-15 05:00:00'], ['>Cancelled<', 'ld-tone-grey'], ['Reschedule']],
    'without title and type' => [['title' => null, 'task_type' => null], ['>Follow-up</strong>', '>Follow-up</span>'], []],
    'a site visit' => [['kind' => 'site_visit', 'task_type' => null, 'title' => null, 'location' => 'Flat 4B'], ['>Site visit</strong>', 'Flat 4B', 'Start / Final Submit'], ['>Done<']],
]);

it('comes back to the list, the tab and the filters a call was logged from', function (string $from, string $page, string $to): void {
    $studio = Desk::studio($this);
    $lead = quickLead($studio, 'Client', 'sara', 'site_visit', 'vik');
    Desk::as($this, $studio, 'owner');
    $this->withHeader('Referer', $from)->post(Desk::APP.'/leads/'.$lead->public_id.'/call-outcome', [
        'connection' => 'Not connected', 'disposition' => 'Busy', 'follow_up_preset' => 'none', 'from_page' => $page, 'request_key' => (string) Str::uuid(),
    ])->assertRedirect($to);

    $this->get($to)->assertOk()->assertSee('Call outcome saved.');
})->with([
    'Follow-ups, one tab' => [Desk::APP.'/follow-ups?due=overdue&view=agenda', 'followups', Desk::APP.'/follow-ups?due=overdue&view=agenda'], 'Follow-ups, plain' => [Desk::APP.'/follow-ups', 'followups', Desk::APP.'/follow-ups'],
    "Today's Work" => [Desk::APP.'/todays-work?due=all', 'work', Desk::APP.'/todays-work?due=all'], 'Site Visits, one tab' => [Desk::APP.'/site-visits?state=today', 'visits', Desk::APP.'/site-visits?state=today'],
    'completed visits' => [Desk::APP.'/site-visits/completed', 'visits', Desk::APP.'/site-visits/completed'], 'from another page' => [Desk::APP.'/leads?calls=late', 'visits', Desk::APP.'/site-visits'],
    'BOQ requests, one tab' => [Desk::APP.'/boqs?show=waiting', 'boq', Desk::APP.'/boqs?show=waiting'], 'Clients, searched' => [Desk::APP.'/clients?search=Client', 'clients', Desk::APP.'/clients?search=Client'],
    'Clients, from another page' => [Desk::APP.'/projects', 'clients', Desk::APP.'/clients'],
    'Worked Leads, filtered' => [Desk::APP.'/worked-leads?outcome=missed&window=7d', 'worked', Desk::APP.'/worked-leads?outcome=missed&window=7d'], 'Leads, one view' => [Desk::APP.'/leads?view=active&page=1', 'leads', Desk::APP.'/leads?view=active&page=1'],
    'Leads with the new lead form open' => [Desk::APP.'/leads?create=1', 'leads', Desk::APP.'/leads'], 'the Archive' => [Desk::APP.'/archive', 'leads', Desk::APP.'/archive'],
    'from another site' => ['https://evil.test/site-visits', 'visits', Desk::APP.'/site-visits'], 'a look-alike address' => [Desk::APP.'.evil.test/follow-ups', 'followups', Desk::APP.'/follow-ups'],
]);

it('comes back to the list a remark was added in', function (string $from, string $to): void {
    $studio = Desk::studio($this);
    $lead = workedLead($studio, 'Client', 'sara');
    Desk::as($this, $studio, 'owner');
    $this->withHeader('Referer', $from)->post(Desk::APP.'/leads/'.$lead->public_id.'/conversations', ['channel' => 'phone', 'notes' => 'Called back', 'from_list' => '1', 'request_key' => (string) Str::uuid()])->assertRedirect($to);

    $this->get($to)->assertOk()->assertSee('Remark added to lead.');
})->with([
    'Worked Leads, filtered' => [Desk::APP.'/worked-leads?window=today', Desk::APP.'/worked-leads?window=today'], 'Leads, one view' => [Desk::APP.'/leads?view=active', Desk::APP.'/leads?view=active'],
    'the Archive' => [Desk::APP.'/archive', Desk::APP.'/archive'], 'another page' => [Desk::APP.'/clients', Desk::APP.'/leads'], 'another site' => ['https://evil.test/worked-leads', Desk::APP.'/leads'],
]);

it('archives, restores and deletes from a list and comes back to it', function (string $who, string $method, string $action, mixed $list, ?string $to): void {
    $studio = Desk::studio($this);
    $lead = workedLead($studio, 'Client', 'sara', lead: ['archived_at' => $action === '/restore' ? now() : null]);
    Desk::as($this, $studio, $who);
    $answer = $this->{$method}(Desk::APP.'/leads/'.$lead->public_id.$action, ['return_to' => $list]);

    $to === null ? $answer->assertForbidden() : $answer->assertRedirect(Desk::APP.$to);
    $now = DB::table('leads')->where('id', $lead->id)->first();
    $to === null ? expect($now->archived_at)->toBe($lead->archived_at) : expect($action === '' ? $now === null : ($now->archived_at !== null) === ($action === '/archive'))->toBeTrue();
})->with([
    'archive in Worked Leads' => ['owner', 'patch', '/archive', 'worked', '/worked-leads'], 'archive in Leads' => ['owner', 'patch', '/archive', 'leads', '/leads'], 'restore in the Archive' => ['owner', 'patch', '/restore', 'archive', '/archive'],
    'delete in Worked Leads' => ['owner', 'delete', '', 'worked', '/worked-leads'], 'delete in the Archive' => ['owner', 'delete', '', 'archive', '/archive'], 'delete, unknown list' => ['owner', 'delete', '', 'billing', '/leads'], 'delete, a list of lists' => ['owner', 'delete', '', ['worked'], '/leads'],
    'Sales may not archive' => ['sara', 'patch', '/archive', 'worked', null], 'Sales may not delete' => ['sara', 'delete', '', 'worked', null],
]);
