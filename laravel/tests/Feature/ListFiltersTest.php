<?php

// The lists that look and work like the leads list: BOQ Builder, Quotations, Clients and Projects. Every saved view and filter keeps
// exactly the lines it names, alone and together, the number beside a view is the number of its lines, and nobody finds through a
// filter what they may not see.

use App\Domain\Crm\LeadDirectory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const LISTED_BOQ = ['Asha', 'Bharat', 'Chetan', 'Divya', 'Farid', 'Gita', 'Ila'];
const LISTED_QUOTES = ['Asha', 'Bharat', 'Divya', 'Farid', 'Gita', 'Ila'];

/** Eight leads, one for each place a lead can stand in. Asha's dates lie at the edge of 11 March 2026 in India. */
function listedLeads(TestCase $test): array
{
    $studio = Desk::studio($test);
    $leads = [];
    foreach ([
        'Asha' => ['sara', 'request', 'esha', 'sent'], 'Bharat' => ['sohan', 'request', 'ekta', 'pending'], 'Chetan' => ['nobody', 'switch', null, null],
        'Divya' => ['sara', 'request', 'esha', 'accepted'], 'Farid' => ['sohan', 'request', null, 'boq'], 'Gita' => ['sara', 'request', 'esha', 'sent'],
        'Hari' => ['sara', 'none', null, null], 'Ila' => ['sohan', 'request', 'ekta', 'approved'],
    ] as $name => [$handler, $handOver, $maker, $state]) {
        $lead = $leads[$name] = Desk::lead($studio, $name.' Listed', $handler, $handOver);
        if ($maker !== null) {
            Desk::give($studio, $lead, $maker);
        }
        if ($state === null) {
            continue;
        }
        $boq = Desk::boq($studio, $lead, $maker ?? 'owner');
        if ($state !== 'boq') {
            $lead->quote = Desk::setQuote($studio, Desk::quote($studio, $boq, $maker), $state);
        }
    }
    Desk::convert($test, $studio, $leads['Divya'], $leads['Divya']->quote, 'mona', 'Divya Villa');
    DB::table('lead_boq_requests')->where('lead_id', $leads['Farid']->id)->update(['confirmed_via' => 'whatsapp']);
    DB::table('leads')->where('id', $leads['Asha']->id)->update(['boq_transferred_at' => '2026-03-10 19:00:00']);
    DB::table('boq_quotations')->where('id', $leads['Asha']->quote->id)->update(['created_at' => '2026-03-10 18:29:59']);
    DB::table('boq_quotation_deliveries')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $studio['tenant'], 'quotation_id' => $leads['Asha']->quote->id,
        'requested_by' => $studio['owner']->user->id, 'request_hash' => hash('sha256', 'link'), 'payload_hash' => hash('sha256', 'page'), 'mode' => 'link', 'status' => 'accepted',
        'token_hash' => hash('sha256', 'token'), 'encrypted_token' => Crypt::encryptString('token'), 'expires_at' => now()->addDays(15), 'dispatched_at' => now(), 'open_count' => 2,
        'last_opened_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

    return [$studio, $leads];
}

/** @return list<string> the first names on the page, sorted */
function listedOn(TestCase $test, string $path, string $rows = 'leads'): array
{
    return collect($test->get(Desk::APP.$path)->assertOk()->viewData($rows)->items())->map(fn (object $row): string => Str::before($row->name, ' '))->sort()->values()->all();
}

/** @param  array<string, list<string>>  $cases  the names expected by query */
function expectLists(TestCase $test, string $page, array $cases, string $rows = 'leads'): void
{
    $found = [];
    foreach ($cases as $query => $names) {
        $found[$query] = listedOn($test, $page.$query, $rows);
    }
    expect($found)->toBe($cases);
}

/** The number beside every saved view is the number of lines it shows. */
function expectCountsAreTrue(TestCase $test, string $page, string $parameter, string $rows = 'leads'): void
{
    $views = $test->get(Desk::APP.$page)->assertOk()->viewData('list')->views;
    foreach ($views as $key => [$label, $count]) {
        expect($test->get(Desk::APP.$page.(str_contains($page, '?') ? '&' : '?').$parameter.'='.$key)->assertOk()->viewData($rows)->total())->toBe($count, $label);
    }
}

test('BOQ Builder: every view, filter and search keeps exactly its leads', function () {
    [$studio, $leads] = listedLeads($this);
    Desk::as($this, $studio, 'owner');

    expectLists($this, '/boqs', [
        '' => LISTED_BOQ,
        // Views
        '?show=waiting' => ['Chetan', 'Farid'], '?show=building' => ['Farid'], '?show=review' => ['Bharat'], '?show=returned' => [], '?show=approved' => ['Ila'],
        '?show=sent' => ['Asha', 'Gita'], '?show=rejected' => [], '?show=final' => [], '?show=project' => ['Divya'],
        // Filters
        '?maker='.$studio['esha']->public_id => ['Asha', 'Divya', 'Gita'], '?maker=none' => ['Chetan', 'Farid'],
        '?owner='.$studio['sohan']->public_id => ['Bharat', 'Farid', 'Ila'], '?owner=none' => ['Chetan'],
        '?via=direct' => ['Chetan'], '?via=whatsapp' => ['Farid'], '?via=site_visit' => [], '?via=call' => ['Asha', 'Bharat', 'Divya', 'Gita', 'Ila'],
        // Days are days in India, in whichever order they are picked
        '?from=2026-03-11&to=2026-03-11' => ['Asha'], '?from=2026-03-12&to=2026-03-10' => ['Asha'], '?to=2026-03-10' => [], '?from=2026-03-12' => array_values(array_diff(LISTED_BOQ, ['Asha'])),
        // Search: any part of the name, the phone or the email; signs of the database stay plain text
        '?search=gita' => ['Gita'], '?search=Listed' => LISTED_BOQ, '?search='.substr($leads['Ila']->phone ?? DB::table('leads')->where('id', $leads['Ila']->id)->value('phone'), 4) => ['Ila'],
        '?search=farid-listed@client' => ['Farid'], '?search=%25' => [], '?search=_' => [], '?search='.urlencode("' OR 1=1 --") => [], '?search=Hari' => [],
        // Together
        '?show=sent&maker='.$studio['esha']->public_id.'&owner='.$studio['sara']->public_id.'&via=call&search=gita' => ['Gita'],
        '?show=sent&owner='.$studio['sohan']->public_id => [], '?show=waiting&via=whatsapp' => ['Farid'],
    ]);
    expectCountsAreTrue($this, '/boqs', 'show');
});

test('Quotations: every view, filter and search keeps exactly its leads, the newest quotation first', function () {
    [$studio] = listedLeads($this);
    Desk::as($this, $studio, 'owner');

    expectLists($this, '/quotations?lead=none', [
        '' => LISTED_QUOTES,
        '&view=building' => ['Farid'], '&view=review' => ['Bharat'], '&view=approved' => ['Ila'], '&view=sent' => ['Asha', 'Gita'], '&view=returned' => [], '&view=rejected' => [],
        '&view=final' => [], '&view=project' => ['Divya'], '&view=unstarted' => ['Chetan', 'Hari'],
        '&maker='.$studio['ekta']->public_id => ['Bharat', 'Ila'], '&maker=none' => ['Farid'], '&owner='.$studio['sara']->public_id => ['Asha', 'Divya', 'Gita'], '&owner=none' => [],
        '&opened=yes' => ['Asha'], '&opened=no' => ['Divya', 'Gita'],
        '&from=2026-03-10&to=2026-03-10' => ['Asha'], '&from=2026-03-11&to=2026-03-09' => ['Asha'], '&from=2026-03-11&to=2026-03-11' => [],
        // Without a view the search finds every lead, with one it stays inside
        '&q=hari' => ['Hari'], '&q=hari&view=sent' => [], '&q=listed&view=sent' => ['Asha', 'Gita'], '&q=%25' => [],
        '&view=sent&opened=no&owner='.$studio['sara']->public_id => ['Gita'], '&view=unstarted&owner=none' => ['Chetan'],
    ]);
    expectCountsAreTrue($this, '/quotations?lead=none', 'view');
    $order = collect($this->get(Desk::APP.'/quotations?lead=none')->viewData('leads')->items())->pluck('quote.number');
    expect($order->filter()->values()->all())->toBe($order->filter()->sortDesc()->values()->all())->and($order->last())->toBeNull();
});

test('a lead in the session opens its quotations, "All quotations" leads back to the list', function () {
    [$studio, $leads] = listedLeads($this);
    Desk::as($this, $studio, 'owner');
    $ref = DB::table('leads')->where('id', $leads['Gita']->id)->value('url_reference');

    $this->get(Desk::APP.'/quotations?lead='.$ref)->assertOk()->assertSee(Desk::APP.'/quotations?lead=none', false)->assertSee('All quotations');
    $this->get(Desk::APP.'/quotations')->assertOk()->assertViewIs('workspace.quotations.index');
    $this->get(Desk::APP.'/quotations?lead=none')->assertOk()->assertViewIs('workspace.quotations.directory')->assertSee('Asha Listed');
    $this->get(Desk::APP.'/quotations')->assertOk()->assertViewIs('workspace.quotations.directory');
});

test('who sees which lines and filters', function (string $who, array $boqs, array $quotes, bool $runs, bool $makerFilter) {
    [$studio] = listedLeads($this);
    Desk::as($this, $studio, $who);

    expect(listedOn($this, '/boqs'))->toBe($boqs)->and(listedOn($this, '/quotations?lead=none'))->toBe($quotes)
        // The leads of a colleague stay hidden, whatever is asked for.
        ->and(listedOn($this, '/boqs?search=Bharat'))->toBe(array_values(array_intersect(['Bharat'], $boqs)))
        ->and(listedOn($this, '/quotations?lead=none&q=Bharat'))->toBe(array_values(array_intersect(['Bharat'], $quotes)));
    $page = $this->get(Desk::APP.'/boqs')->assertOk();
    expect(str_contains($page->getContent(), 'class="boq-desk-assign"'))->toBe($runs)->and(str_contains($page->getContent(), 'data-maker-picks='))->toBe($runs)
        ->and(str_contains($page->getContent(), '<select name="maker">'))->toBe($makerFilter)->and(isset($page->viewData('list')->views['waiting']))->toBe($runs);
    if (! $makerFilter) {
        expect(listedOn($this, '/boqs?show=waiting&maker='.$studio['ekta']->public_id))->toBe($boqs)->and(listedOn($this, '/quotations?lead=none&maker=none'))->toBe($quotes);
    }
    expectCountsAreTrue($this, '/boqs', 'show');
    expectCountsAreTrue($this, '/quotations?lead=none', 'view');
})->with([
    'Manager' => ['mona', LISTED_BOQ, LISTED_QUOTES, true, true],
    'BOQ Lead' => ['bela', LISTED_BOQ, LISTED_QUOTES, true, true],
    'viewer' => ['vera', LISTED_BOQ, LISTED_QUOTES, false, true],
    'BOQ Maker' => ['esha', ['Asha', 'Divya', 'Gita'], ['Asha', 'Divya', 'Gita'], false, false],
    'another BOQ Maker' => ['ekta', ['Bharat', 'Ila'], ['Bharat', 'Ila'], false, false],
]);

test('a filter with a value the page does not know is refused', function (string $path, string $field) {
    $studio = Desk::studio($this);
    Desk::as($this, $studio, 'owner');

    // A wrong address goes back to a page that works; an app asking for data is told which field is wrong (BOQ Builder gives it the BOQs, without filters).
    $this->get(Desk::APP.$path)->assertRedirect();
    if (! str_starts_with($path, '/boqs')) {
        $this->getJson(Desk::APP.$path)->assertUnprocessable()->assertJsonValidationErrors($field);
    }
})->with([
    ['/boqs?show=bogus', 'show'], ['/boqs?maker=1', 'maker'], ['/boqs?owner=%27', 'owner'], ['/boqs?via=pigeon', 'via'], ['/boqs?from=2026-13-40', 'from'], ['/boqs?to=yesterday', 'to'], ['/boqs?search[]=a', 'search'],
    ['/quotations?view=waiting', 'view'], ['/quotations?opened=maybe', 'opened'], ['/quotations?from=1', 'from'],
    ['/clients?view=all', 'view'], ['/clients?owner=5', 'owner'], ['/clients?city[]=x', 'city'], ['/clients?from=x', 'from'], ['/projects?view=repeat', 'view'], ['/projects?project_type[]=x', 'project_type'],
]);

test('giving a BOQ to a Maker comes back to the same filtered list', function (string $from, string $back) {
    [$studio, $leads] = listedLeads($this);
    Desk::as($this, $studio, 'bela');
    $url = Desk::APP.'/boqs/leads/'.DB::table('leads')->where('id', $leads['Chetan']->id)->value('url_reference').'/maker';

    $this->from($from)->post($url, ['maker' => $studio['esha']->public_id])->assertRedirect($back)->assertSessionHasNoErrors();
    expect(DB::table('lead_boq_assignments')->where('lead_id', $leads['Chetan']->id)->value('maker_id'))->toBe($studio['esha']->id);
})->with([
    'the filtered list' => [Desk::APP.'/boqs?show=waiting&via=direct', Desk::APP.'/boqs?show=waiting&via=direct'], 'the plain list' => [Desk::APP.'/boqs', Desk::APP.'/boqs'],
    'another page' => [Desk::APP.'/clients', Desk::APP.'/boqs'], 'another site' => ['https://elsewhere.test/boqs?show=waiting', Desk::APP.'/boqs'],
]);

/** Four projects of three clients: Asha has two. Only Asha and Chetan are new this month, and only Bharat waits for a call. */
function listedClients(TestCase $test): array
{
    $studio = Desk::studio($test);
    Desk::plan($studio, ['project_limit' => 20]);
    $won = static function (string $name, string $handler, string $maker, string $project, ?object $client = null) use ($studio, $test): object {
        // A further job of a client is a lead of its own that already knows its client.
        $lead = $client === null ? Desk::lead($studio, $name.' Client', $handler) : Desk::inStudio($studio, fn () => app(LeadDirectory::class)->record(
            ['name' => $client->name, 'source' => 'manual', 'phone' => $client->phone, 'assignee_id' => $studio[$handler]->id], 'manual:'.Str::uuid(), $studio['owner']->user->id, clientId: (int) $client->id));
        DB::table('leads')->where('id', $lead->id)->update(['boq_transferred_at' => now()]);
        Desk::give($studio, $lead, $maker);

        return Desk::convert($test, $studio, $lead, Desk::setQuote($studio, Desk::quote($studio, Desk::boq($studio, $lead, $maker), $maker), 'accepted'), 'mona', $project);
    };
    $projects = ['Villa' => $won('Asha', 'sara', 'esha', 'Asha Villa'), 'Office' => $won('Bharat', 'sohan', 'ekta', 'Bharat Office'), 'Flat' => $won('Chetan', 'nobody', 'ekta', 'Chetan Flat')];
    $projects['Kitchen'] = $won('Asha', 'sohan', 'ekta', 'Asha Kitchen', DB::table('clients')->where('id', $projects['Villa']->client_id)->first());
    DB::table('clients')->where('id', $projects['Office']->client_id)->update(['created_at' => '2026-03-10 19:00:00', 'city' => 'Pune']);
    DB::table('clients')->where('id', $projects['Villa']->client_id)->update(['city' => 'Jaipur']);
    DB::table('projects')->where('id', $projects['Office']->id)->update(['created_at' => '2026-03-10 19:00:00', 'project_type' => 'Commercial interiors', 'property_type' => 'Office', 'city' => 'Pune']);
    DB::table('projects')->where('id', $projects['Villa']->id)->update(['project_type' => 'Residential interiors', 'property_type' => 'Villa', 'city' => 'Jaipur']);
    DB::table('lead_tasks')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $studio['tenant'], 'lead_id' => $projects['Office']->lead_id, 'assignee_id' => $studio['sohan']->id,
        'kind' => 'follow_up', 'state' => 'open', 'starts_at' => now()->addDay(), 'request_key' => hash('sha256', 'call'), 'request_fingerprint' => hash('sha256', 'call'), 'created_at' => now(), 'updated_at' => now()]);

    return [$studio, $projects];
}

test('Clients: every view, filter and search keeps exactly its clients', function () {
    [$studio, $projects] = listedClients($this);
    Desk::as($this, $studio, 'owner');

    expectLists($this, '/clients', [
        '' => ['Asha', 'Bharat', 'Chetan'],
        '?view=new' => ['Asha', 'Chetan'], '?view=follow_up' => ['Bharat'], '?view=repeat' => ['Asha'], '?status=active' => ['Asha', 'Bharat', 'Chetan'],
        '?owner='.$studio['sara']->public_id => ['Asha'], '?owner='.$studio['sohan']->public_id => ['Asha', 'Bharat'], '?owner=none' => ['Chetan'],
        '?city=Pune' => ['Bharat'], '?city=Nowhere' => [], '?from=2026-03-11&to=2026-03-11' => ['Bharat'], '?from=2026-03-11&to=2026-03-01' => ['Bharat'], '?to=2026-03-10' => [],
        '?search=client' => ['Asha', 'Bharat', 'Chetan'], '?search=bharat-client@' => ['Bharat'], '?search=%25' => [], '?view=repeat&city=Jaipur&search=asha' => ['Asha'], '?view=repeat&city=Pune' => [],
    ], 'rows');
    expectCountsAreTrue($this, '/clients', 'view', 'rows');

    $slug = DB::table('clients')->where('id', $projects['Villa']->client_id)->value('url_reference');
    $this->get(Desk::APP.'/clients?view=repeat')->assertSee('Show projects')->assertSee('2 projects')->assertSee(Desk::APP.'/projects?client='.$slug, false);
    $this->get(Desk::APP.'/clients?search=nobody')->assertSee('No clients match')->assertDontSee('No clients yet');
});

test('Projects: every filter keeps exactly its projects, and "Show projects" of a client shows that client', function () {
    [$studio, $projects] = listedClients($this);
    Desk::as($this, $studio, 'owner');
    $names = fn (string $query): array => collect($this->get(Desk::APP.'/projects'.$query)->assertOk()->viewData('rows')->items())->flatMap->projects->pluck('name')->sort()->values()->all();
    $slug = DB::table('clients')->where('id', $projects['Villa']->client_id)->value('url_reference');
    $all = ['Asha Kitchen', 'Asha Villa', 'Bharat Office', 'Chetan Flat'];
    $found = [];
    foreach ($cases = [
        '' => $all, '?client='.$slug => ['Asha Kitchen', 'Asha Villa'], '?view=new' => ['Asha Kitchen', 'Asha Villa', 'Chetan Flat'],
        '?project_type='.urlencode('Commercial interiors') => ['Bharat Office'], '?property_type=Villa' => ['Asha Villa'], '?city=Pune' => ['Bharat Office'],
        '?owner='.$studio['sohan']->public_id => ['Asha Kitchen', 'Bharat Office'], '?owner=none' => ['Chetan Flat'], '?from=2026-03-11&to=2026-03-11' => ['Bharat Office'],
        '?search=villa' => ['Asha Villa'], '?search=chetan' => ['Chetan Flat'], '?search=Asha%20Client' => ['Asha Kitchen', 'Asha Villa'], '?search=%25' => [],
        '?client='.$slug.'&owner='.$studio['sara']->public_id => ['Asha Villa'], '?client='.$slug.'&city=Pune' => [],
    ] as $query => $expected) {
        $found[$query] = $names($query);
    }
    expect($found)->toBe($cases);

    $page = $this->get(Desk::APP.'/projects?client='.$slug)->assertSee('Remove Client filter', false)->assertSee('Clear all filters');
    expect($page->viewData('list')->chips())->toBe([['label' => 'Client', 'value' => 'Asha Client', 'url' => Desk::APP.'/projects']]);
    $this->get(Desk::APP.'/projects?client=somebody-else')->assertNotFound();
});

test('Clients and Projects: a member finds and is offered only what belongs to their own leads', function (string $who, array $clients, array $followUps, array $owners) {
    [$studio] = listedClients($this);
    Desk::as($this, $studio, $who);

    $page = $this->get(Desk::APP.'/clients')->assertOk();
    expect(listedOn($this, '/clients', 'rows'))->toBe($clients)->and(listedOn($this, '/clients?view=follow_up', 'rows'))->toBe($followUps)
        ->and(array_values($page->viewData('list')->sections['Client'][1]['owner'][1]))->toBe($owners);
    expectCountsAreTrue($this, '/clients', 'view', 'rows');
    $projects = $this->get(Desk::APP.'/projects')->assertOk();
    expect($projects->viewData('list')->views[''][1])->toBe(collect($projects->viewData('rows')->items())->sum(fn (object $client): int => $client->projects->count()));
})->with([
    'Sales, one client' => ['sara', ['Asha'], [], ['Unassigned', 'Sara Sales']], 'Sales, two clients' => ['sohan', ['Asha', 'Bharat'], ['Bharat'], ['Unassigned', 'Sohan Sales']],
    'BOQ Maker' => ['esha', ['Asha'], [], ['Unassigned', 'Sara Sales']],
    'viewer' => ['vera', ['Asha', 'Bharat', 'Chetan'], ['Bharat'], ['Unassigned', 'Sara Sales', 'Sohan Sales']],
]);

test('the filters never reach into another studio', function () {
    [$one, $leads] = listedLeads($this);
    [$two] = listedClients($this);
    Desk::as($this, $two, 'owner');

    foreach (['/boqs?owner=', '/boqs?maker=', '/quotations?lead=none&owner=', '/quotations?lead=none&maker='] as $path) {
        expect(listedOn($this, $path.$one['sara']->public_id))->toBe([])->and(listedOn($this, $path.$one['esha']->public_id))->toBe([]);
    }
    expect(listedOn($this, '/boqs?search=Listed'))->toBe([])->and(listedOn($this, '/quotations?lead=none&q=Listed'))->toBe([])->and(listedOn($this, '/clients?search=Divya', 'rows'))->toBe([])
        ->and(listedOn($this, '/clients?owner='.$one['sara']->public_id, 'rows'))->toBe([])->and(listedOn($this, '/projects?owner='.$one['sara']->public_id, 'rows'))->toBe([]);
    $this->get(Desk::APP.'/quotations?lead='.DB::table('leads')->where('id', $leads['Asha']->id)->value('public_id'))->assertNotFound();
    $this->get(Desk::APP.'/projects?client='.DB::table('clients')->where('tenant_id', $one['tenant'])->value('public_id'))->assertNotFound();
});
