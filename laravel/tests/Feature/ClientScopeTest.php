<?php

// Who reads which clients and projects, who may change them, and who may create them from a final quotation.
//
//   Owner, Manager ............... every client and project, and they change them
//   BOQ Lead, read-only viewer ... every client and project, reading only
//   BOQ Maker .................... only those of the leads given to them
//   Sales ........................ only those of their own leads, reading only
//   Site Visitor, Visitor Lead ... none
//
// The studio of these tests has three won leads, each with its own client and project:
//   Asha Scope   -> Scope Villa   handled by Sara,   BOQ built by Esha
//   Bharat Scope -> Scope Office  handled by Sohan,  BOQ built by Ekta
//   Chetan Scope -> Scope Flat    handled by nobody, BOQ built by the Owner (given to no BOQ Maker)

use App\Domain\Crm\LeadDirectory;
use App\Domain\Identity\Panel;
use App\Support\UiCatalogue;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** key => [client, project, the lead's handler, the BOQ Maker]. */
const CLIENT_SCOPE_WORLD = [
    'asha' => ['Asha Scope', 'Scope Villa', 'sara', 'esha'],
    'bharat' => ['Bharat Scope', 'Scope Office', 'sohan', 'ekta'],
    'chetan' => ['Chetan Scope', 'Scope Flat', 'nobody', null],
];

const CLIENT_SCOPE_ALL = ['asha', 'bharat', 'chetan'];

/** member => the records of CLIENT_SCOPE_WORLD they may read. */
const CLIENT_SCOPE_READS = [
    'owner' => CLIENT_SCOPE_ALL, 'mona' => CLIENT_SCOPE_ALL, 'bela' => CLIENT_SCOPE_ALL, 'vera' => CLIENT_SCOPE_ALL,
    'esha' => ['asha'], 'ekta' => ['bharat'], 'sara' => ['asha'], 'sohan' => ['bharat'],
];

/** The built-in role of each member, as the menu knows it. */
const CLIENT_SCOPE_ROLES = ['owner' => 'owner', 'mona' => 'manager', 'bela' => 'boq_lead', 'vera' => 'viewer', 'esha' => 'estimator', 'ekta' => 'estimator',
    'sara' => 'sales', 'sohan' => 'sales', 'vik' => 'site_visitor', 'lila' => 'site_visitor_lead'];

/**
 * The studio and its three won leads.
 *
 * @return array{0: array<string, mixed>, 1: array<string, object>}
 */
function scopeWorld(TestCase $test, array $only = CLIENT_SCOPE_ALL): array
{
    $studio = Desk::studio($test);
    $world = [];
    foreach ($only as $key) {
        [$client, $project, $handler, $maker] = CLIENT_SCOPE_WORLD[$key];
        $lead = Desk::lead($studio, $client, $handler);
        if ($maker !== null) {
            Desk::give($studio, $lead, $maker);
        }
        $quote = Desk::setQuote($studio, Desk::quote($studio, Desk::boq($studio, $lead, $maker ?? 'owner'), $maker ?? 'owner'), 'accepted');
        $row = Desk::convert($test, $studio, $lead, $quote, 'mona', $project);
        $world[$key] = (object) [
            'lead' => $lead, 'quote' => $quote, 'project' => $row,
            'client' => DB::table('clients')->where('id', $row->client_id)->first(),
            'conversion' => DB::table('lead_conversions')->where('lead_id', $lead->id)->value('public_id'),
        ];
    }

    return [$studio, $world];
}

/** @return list<string> the client (0) or project (1) names of the given records, sorted */
function scopeNames(array $keys, int $column): array
{
    return collect($keys)->map(fn (string $key): string => CLIENT_SCOPE_WORLD[$key][$column])->sort()->values()->all();
}

/** @return list<string> the names a JSON list holds, sorted */
function scopeListed(TestCase $test, string $path): array
{
    return collect($test->getJson(Desk::APP.$path)->assertOk()->json('data.data'))->pluck('name')->sort()->values()->all();
}

/** @return array<string, list<string>> what the search finds for "Scope": group label => sorted titles */
function scopeFound(TestCase $test): array
{
    return collect($test->getJson(Desk::APP.'/api/v1/search?q=Scope')->assertOk()->json('groups'))
        ->mapWithKeys(fn (array $group): array => [$group['label'] => collect($group['items'])->pluck('title')->sort()->values()->all()])->all();
}

/** A clean stored document of the client, or of one of its projects. */
function scopeDocument(array $studio, object $record, string $label, bool $ofProject): string
{
    $public = (string) Str::ulid();
    DB::table('client_documents')->insert(['public_id' => $public, 'tenant_id' => $studio['tenant'], 'client_id' => $record->client->id,
        'project_id' => $ofProject ? $record->project->id : null, 'label' => $label, 'category' => 'drawings', 'extension' => 'png', 'mime' => 'image/png',
        'size_bytes' => 68, 'digest' => str_repeat('a', 64), 'state' => 'clean', 'uploaded_by' => $studio['owner']->user->id, 'scanned_at' => now(),
        'created_at' => now(), 'updated_at' => now()]);

    return $public;
}

/** A further job of an existing client, won: its own lead (handled by $handler, BOQ built by $maker) and project. */
function scopeFurtherJob(TestCase $test, array $studio, object $client, string $handler, string $maker, string $project): object
{
    $lead = Desk::inStudio($studio, fn () => app(LeadDirectory::class)->record(
        ['name' => $client->name, 'source' => 'manual', 'phone' => $client->phone, 'assignee_id' => $studio[$handler]->id],
        'manual:'.Str::uuid(), $studio['owner']->user->id, clientId: (int) $client->id,
    ));
    DB::table('leads')->where('id', $lead->id)->update(['boq_transferred_at' => now()]);
    Desk::give($studio, $lead, $maker);
    $quote = Desk::setQuote($studio, Desk::quote($studio, Desk::boq($studio, $lead, $maker), $maker), 'accepted');

    return Desk::convert($test, $studio, $lead, $quote, 'mona', $project);
}

dataset('readers', array_keys(CLIENT_SCOPE_READS));

// ---------------------------------------------------------------------------------------------------------------
// 1. Reading: lists, pages, search, the project picker, documents
// ---------------------------------------------------------------------------------------------------------------

test('the Clients and Projects lists hold exactly what the member may read', function (string $who) {
    [$studio] = scopeWorld($this);

    Desk::as($this, $studio, $who);

    expect(scopeListed($this, '/clients'))->toBe(scopeNames(CLIENT_SCOPE_READS[$who], 0))
        ->and(scopeListed($this, '/projects'))->toBe(scopeNames(CLIENT_SCOPE_READS[$who], 1))
        // A search inside the list stays inside what the member may read.
        ->and(scopeListed($this, '/clients?search=Bharat'))->toBe(in_array('bharat', CLIENT_SCOPE_READS[$who], true) ? ['Bharat Scope'] : [])
        ->and(scopeListed($this, '/projects?search=Scope'))->toBe(scopeNames(CLIENT_SCOPE_READS[$who], 1));
})->with('readers');

test('the Clients and Projects pages name only what the member may read', function (string $who) {
    [$studio] = scopeWorld($this);

    Desk::as($this, $studio, $who);
    $clients = $this->get(Desk::APP.'/clients')->assertOk();
    $projects = $this->get(Desk::APP.'/projects')->assertOk();

    foreach (CLIENT_SCOPE_WORLD as $key => [$client, $project]) {
        if (in_array($key, CLIENT_SCOPE_READS[$who], true)) {
            $clients->assertSee($client);
            $projects->assertSee($client)->assertSee($project);
        } else {
            $clients->assertDontSee($client)->assertDontSee($project);
            $projects->assertDontSee($client)->assertDontSee($project);
        }
    }
})->with('readers');

test('a client or a project opens only for a member who may read it', function (string $who) {
    [$studio, $world] = scopeWorld($this);

    Desk::as($this, $studio, $who);
    foreach ($world as $key => $record) {
        $opens = in_array($key, CLIENT_SCOPE_READS[$who], true);
        foreach (['clients' => $record->client, 'projects' => $record->project] as $kind => $row) {
            $address = Desk::APP.'/'.$kind.'/'.$row->public_id;
            $this->followingRedirects()->get($address)->assertStatus($opens ? 200 : 404);
            $this->followingRedirects()->get($address.'/edit')->assertStatus($opens ? 200 : 404);
            $data = $this->getJson($address)->assertStatus($opens ? 200 : 404);
            if ($opens) {
                $data->assertJsonPath('data.name', $row->name);
            }
        }
        // The projects of a client the member reads are only the ones they may read.
        if ($opens) {
            expect(collect($this->getJson(Desk::APP.'/clients/'.$record->client->public_id)->json('projects.data'))->pluck('name')->all())->toBe([$record->project->name]);
        }
    }
})->with('readers');

test('the search finds only the clients, projects and leads the member may read', function (string $who, array $leads) {
    [$studio] = scopeWorld($this);

    Desk::as($this, $studio, $who);
    $found = scopeFound($this);

    expect($found['Clients'] ?? [])->toBe(scopeNames(CLIENT_SCOPE_READS[$who], 0))
        ->and($found['Projects'] ?? [])->toBe(scopeNames(CLIENT_SCOPE_READS[$who], 1))
        ->and($found['Leads'] ?? [])->toBe(scopeNames($leads, 0));
})->with([
    'Owner' => ['owner', CLIENT_SCOPE_ALL],
    'Manager' => ['mona', CLIENT_SCOPE_ALL],
    'the BOQ Lead, who handles no leads' => ['bela', []],
    'a read-only viewer' => ['vera', []],
    'the BOQ Maker of Asha' => ['esha', []],
    'the BOQ Maker of Bharat' => ['ekta', []],
    'the salesperson of Asha' => ['sara', ['asha']],
    'the salesperson of Bharat' => ['sohan', ['bharat']],
]);

test('the project picker offers and takes only what the member may read', function (string $who) {
    [$studio, $world] = scopeWorld($this);

    Desk::as($this, $studio, $who);
    $picker = $this->get(Desk::APP.'/context/projects')->assertOk();

    foreach ($world as $key => $record) {
        $opens = in_array($key, CLIENT_SCOPE_READS[$who], true);
        $opens ? $picker->assertSee($record->client->name)->assertSee($record->project->name)
            : $picker->assertDontSee($record->client->name)->assertDontSee($record->project->name);
        $this->post(Desk::APP.'/context/project', ['client' => $record->client->public_id])->assertStatus($opens ? 302 : 404);
        $this->post(Desk::APP.'/context/project', ['client' => $record->client->public_id, 'project' => $record->project->public_id])->assertStatus($opens ? 302 : 404);
    }
    // A project is never taken under another client.
    $this->post(Desk::APP.'/context/project', ['client' => $world['asha']->client->public_id, 'project' => $world['bharat']->project->public_id])->assertNotFound();
})->with('readers');

test('the documents of a client and a project are listed only for a BOQ reader who may read them', function (string $who) {
    [$studio, $world] = scopeWorld($this);
    foreach ($world as $key => $record) {
        scopeDocument($studio, $record, ucfirst($key).' floor plan', ofProject: true);
        scopeDocument($studio, $record, ucfirst($key).' agreement', ofProject: false);
    }

    Desk::as($this, $studio, $who);
    $page = $this->get(Desk::APP.'/documents')->assertOk();

    foreach ($world as $key => $record) {
        $opens = in_array($key, CLIENT_SCOPE_READS[$who], true);
        foreach ([ucfirst($key).' floor plan', ucfirst($key).' agreement'] as $label) {
            $opens ? $page->assertSee($label) : $page->assertDontSee($label);
        }
        // Asking for another client's or project's documents by address finds nothing.
        $this->get(Desk::APP.'/documents?client='.$record->client->public_id)->assertStatus($opens ? 200 : 404);
        $this->get(Desk::APP.'/documents?project='.$record->project->public_id)->assertStatus($opens ? 200 : 404);
    }
})->with(['owner', 'mona', 'bela', 'vera', 'esha', 'ekta']);

test('the documents vault stays closed to Sales, who read the client and project only', function (string $who) {
    [$studio, $world] = scopeWorld($this, ['asha']);
    scopeDocument($studio, $world['asha'], 'Asha floor plan', ofProject: true);
    scopeDocument($studio, $world['asha'], 'Asha agreement', ofProject: false);

    Desk::as($this, $studio, $who);

    $this->get(Desk::APP.'/documents')->assertForbidden();
    $this->get(Desk::APP.'/documents?client='.$world['asha']->client->public_id)->assertForbidden();
    // Their own client's and project's pages open, without the documents or a way into the vault.
    if ($who === 'sara') {
        $this->get(Desk::APP.'/clients')->assertOk()->assertSee('Asha Scope')->assertDontSee('aria-label="Documents & files"', false);
        foreach (['/clients/'.$world['asha']->client->public_id, '/projects/'.$world['asha']->project->public_id] as $path) {
            $this->followingRedirects()->get(Desk::APP.$path)->assertOk()->assertSee('Asha Scope')
                ->assertDontSee('Asha floor plan')->assertDontSee('Asha agreement')->assertDontSee('Manage private documents');
        }
    }
})->with(['sara', 'sohan']);

test('Owner and Manager still read the documents on the client and project pages', function (string $who) {
    [$studio, $world] = scopeWorld($this, ['asha']);
    scopeDocument($studio, $world['asha'], 'Asha floor plan', ofProject: true);
    scopeDocument($studio, $world['asha'], 'Asha agreement', ofProject: false);

    Desk::as($this, $studio, $who);

    $this->get(Desk::APP.'/clients')->assertOk()->assertSee('aria-label="Documents & files"', false);
    $this->followingRedirects()->get(Desk::APP.'/clients/'.$world['asha']->client->public_id)->assertOk()->assertSee('Asha agreement')->assertSee('Manage private documents');
    $this->followingRedirects()->get(Desk::APP.'/projects/'.$world['asha']->project->public_id)->assertOk()->assertSee('Asha floor plan')->assertSee('Manage private documents');
})->with(['owner', 'mona']);

// ---------------------------------------------------------------------------------------------------------------
// 2. Members with no Clients or Projects at all
// ---------------------------------------------------------------------------------------------------------------

test('a Site Visitor and a Site Visitor Lead open nothing of Clients and Projects', function (string $who) {
    [$studio, $world] = scopeWorld($this, ['asha']);
    $asha = $world['asha'];

    Desk::as($this, $studio, $who);

    foreach (['/clients', '/projects', '/clients/'.$asha->client->public_id, '/projects/'.$asha->project->public_id, '/clients/'.$asha->client->public_id.'/edit',
        '/context/projects', '/documents', '/conversions/'.$asha->conversion] as $path) {
        $this->get(Desk::APP.$path)->assertForbidden();
        $this->getJson(Desk::APP.$path)->assertForbidden();
    }
    $this->post(Desk::APP.'/context/project', ['client' => $asha->client->public_id])->assertForbidden();
    $found = scopeFound($this);
    expect($found)->not->toHaveKey('Clients')->not->toHaveKey('Projects')->not->toHaveKey('Leads');
})->with(['vik', 'lila']);

test('the menu has Clients and Projects for every member who reads them, and for nobody else', function (string $who, bool $has) {
    $labels = collect(app(UiCatalogue::class)->groups(Panel::Workspace, CLIENT_SCOPE_ROLES[$who]))->flatten(1)->pluck('label');

    expect($labels->contains('Clients'))->toBe($has)->and($labels->contains('Projects'))->toBe($has);

    $studio = Desk::studio($this);
    Desk::as($this, $studio, $who);
    $page = $this->get(Desk::APP.($has ? '/clients' : '/site-visits'))->assertOk();
    foreach (['/clients', '/projects'] as $link) {
        $has ? $page->assertSee('href="'.Desk::APP.$link.'"', false) : $page->assertDontSee('href="'.Desk::APP.$link.'"', false);
    }
})->with([
    'Owner' => ['owner', true], 'Manager' => ['mona', true], 'BOQ Lead' => ['bela', true], 'read-only viewer' => ['vera', true],
    'BOQ Maker' => ['esha', true], 'Sales' => ['sara', true], 'Site Visitor' => ['vik', false], 'Site Visitor Lead' => ['lila', false],
]);

// ---------------------------------------------------------------------------------------------------------------
// 3. Changing a client or a project: Owner and Manager only
// ---------------------------------------------------------------------------------------------------------------

test('only Owner and Manager change a client or a project', function (string $who, int $status) {
    [$studio, $world] = scopeWorld($this, ['asha']);
    $asha = $world['asha'];

    Desk::as($this, $studio, $who);
    $this->patchJson(Desk::APP.'/clients/'.$asha->client->public_id, ['name' => 'Asha Renamed', 'revision' => (int) $asha->client->revision])->assertStatus($status);
    $this->patchJson(Desk::APP.'/projects/'.$asha->project->public_id, ['name' => 'Villa Renamed', 'city' => 'Prayagraj', 'revision' => (int) $asha->project->revision])->assertStatus($status);

    $saved = $status === 200;
    expect(DB::table('clients')->where('id', $asha->client->id)->value('name'))->toBe($saved ? 'Asha Renamed' : 'Asha Scope')
        ->and(DB::table('projects')->where('id', $asha->project->id)->value('name'))->toBe($saved ? 'Villa Renamed' : 'Scope Villa')
        ->and(DB::table('projects')->where('id', $asha->project->id)->value('city'))->toBe($saved ? 'Prayagraj' : $asha->project->city);
})->with([
    'Owner' => ['owner', 200],
    'Manager' => ['mona', 200],
    'the BOQ Lead' => ['bela', 403],
    'a read-only viewer' => ['vera', 403],
    'the BOQ Maker who built its BOQ' => ['esha', 403],
    'another BOQ Maker' => ['ekta', 403],
    'the salesperson whose lead it was' => ['sara', 403],
    'another salesperson' => ['sohan', 403],
    'a Site Visitor' => ['vik', 403],
    'a Site Visitor Lead' => ['lila', 403],
]);

test('nobody moves a client or a project to another studio, client or quotation by editing it', function (string $field, mixed $value) {
    [$studio, $world] = scopeWorld($this, ['asha']);
    $asha = $world['asha'];

    Desk::as($this, $studio, 'owner');
    $this->patchJson(Desk::APP.'/projects/'.$asha->project->public_id, ['name' => 'Villa Renamed', 'revision' => (int) $asha->project->revision, $field => $value])
        ->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(DB::table('projects')->where('id', $asha->project->id)->value('name'))->toBe('Scope Villa');
})->with([
    'another studio' => ['tenant_id', 1],
    'another client' => ['client_id', 1],
    'another quotation' => ['quotation_id', 1],
    'its status' => ['status', 'cancelled'],
]);

test('the edit buttons show only to Owner and Manager', function (string $who, bool $edits) {
    [$studio, $world] = scopeWorld($this, ['asha']);
    $asha = $world['asha'];

    Desk::as($this, $studio, $who);
    $list = $this->get(Desk::APP.'/clients')->assertOk()->assertSee('Asha Scope');
    $client = $this->followingRedirects()->get(Desk::APP.'/clients/'.$asha->client->public_id)->assertOk()->assertSee('Asha Scope');
    $project = $this->followingRedirects()->get(Desk::APP.'/projects/'.$asha->project->public_id)->assertOk()->assertSee('Scope Villa');
    // Asking for the edit page by address opens the same reading page for a member who cannot edit.
    $editPage = $this->followingRedirects()->get(Desk::APP.'/projects/'.$asha->project->public_id.'/edit')->assertOk();

    expect(str_contains((string) $list->getContent(), 'aria-label="Edit client"'))->toBe($edits);
    foreach ([$client, $project, $editPage] as $page) {
        $html = (string) $page->getContent();
        // The edit button and form of the record, on the lead page (Owner, Manager, Sales) or on the record's own page.
        $offered = array_filter(['data-dialog-open="edit-lead-client"', 'data-dialog-open="edit-lead-project"', 'id="edit-lead-client"', 'id="edit-lead-project"',
            'id="client-project-form"', 'id="edit-client-project"'], fn (string $mark): bool => str_contains($html, $mark));
        expect($offered !== [])->toBe($edits);
    }
})->with([
    'Owner' => ['owner', true],
    'Manager' => ['mona', true],
    'the BOQ Lead' => ['bela', false],
    'a read-only viewer' => ['vera', false],
    'the BOQ Maker who built its BOQ' => ['esha', false],
    'the salesperson whose lead it was' => ['sara', false],
]);

// ---------------------------------------------------------------------------------------------------------------
// 4. What a member reads follows the lead
// ---------------------------------------------------------------------------------------------------------------

test('when a won lead moves to another salesperson, its client and project move with it', function () {
    [$studio, $world] = scopeWorld($this, ['asha', 'bharat']);
    DB::table('leads')->where('id', $world['asha']->lead->id)->update(['assignee_id' => $studio['sohan']->id]);

    Desk::as($this, $studio, 'sohan');
    expect(scopeListed($this, '/clients'))->toBe(['Asha Scope', 'Bharat Scope'])->and(scopeListed($this, '/projects'))->toBe(['Scope Office', 'Scope Villa']);
    $this->getJson(Desk::APP.'/projects/'.$world['asha']->project->public_id)->assertOk();

    Desk::as($this, $studio, 'sara');
    expect(scopeListed($this, '/clients'))->toBe([])->and(scopeListed($this, '/projects'))->toBe([]);
    $this->getJson(Desk::APP.'/clients/'.$world['asha']->client->public_id)->assertNotFound();
    $this->getJson(Desk::APP.'/projects/'.$world['asha']->project->public_id)->assertNotFound();
    $this->get(Desk::APP.'/conversions/'.$world['asha']->conversion)->assertNotFound();
});

test('what a BOQ Maker reads follows the BOQ when it is given, moved or taken back', function (string $case, array $esha, array $ekta) {
    [$studio, $world] = scopeWorld($this);
    match ($case) {
        'as built' => null,
        'Asha moved to Ekta' => Desk::give($studio, $world['asha']->lead, 'ekta'),
        'Asha taken back' => Desk::give($studio, $world['asha']->lead, null),
        'Chetan given to Esha' => Desk::give($studio, $world['chetan']->lead, 'esha'),
        'Bharat moved to Esha' => Desk::give($studio, $world['bharat']->lead, 'esha'),
    };

    foreach (['esha' => $esha, 'ekta' => $ekta] as $who => $reads) {
        Desk::as($this, $studio, $who);
        expect(scopeListed($this, '/clients'))->toBe(scopeNames($reads, 0))->and(scopeListed($this, '/projects'))->toBe(scopeNames($reads, 1));
        foreach ($world as $key => $record) {
            $status = in_array($key, $reads, true) ? 200 : 404;
            $this->getJson(Desk::APP.'/projects/'.$record->project->public_id)->assertStatus($status);
            $this->getJson(Desk::APP.'/clients/'.$record->client->public_id)->assertStatus($status);
            $this->get(Desk::APP.'/conversions/'.$record->conversion)->assertStatus($status);
        }
    }
})->with([
    'as built' => ['as built', ['asha'], ['bharat']],
    'Asha moved to Ekta' => ['Asha moved to Ekta', [], ['asha', 'bharat']],
    'Asha taken back' => ['Asha taken back', [], ['bharat']],
    'Chetan given to Esha' => ['Chetan given to Esha', ['asha', 'chetan'], ['bharat']],
    'Bharat moved to Esha' => ['Bharat moved to Esha', ['asha', 'bharat'], []],
]);

test('a salesperson handling a new enquiry of someone else\'s client reads that client, and none of its earlier projects', function () {
    [$studio, $world] = scopeWorld($this, ['asha', 'bharat']);
    // Bharat's client asks for more work and the enquiry is given to Sara.
    Desk::inStudio($studio, fn () => app(LeadDirectory::class)->record(
        ['name' => 'Bharat Scope', 'source' => 'manual', 'phone' => $world['bharat']->client->phone, 'assignee_id' => $studio['sara']->id],
        'manual:'.Str::uuid(), $studio['owner']->user->id, clientId: (int) $world['bharat']->client->id,
    ));

    Desk::as($this, $studio, 'sara');
    expect(scopeListed($this, '/clients'))->toBe(['Asha Scope', 'Bharat Scope'])->and(scopeListed($this, '/projects'))->toBe(['Scope Villa']);
    $this->getJson(Desk::APP.'/projects/'.$world['bharat']->project->public_id)->assertNotFound();
    $client = $this->getJson(Desk::APP.'/clients/'.$world['bharat']->client->public_id)->assertOk();
    expect($client->json('projects.data'))->toBe([]);
    $this->followingRedirects()->get(Desk::APP.'/clients/'.$world['bharat']->client->public_id)->assertOk()->assertSee('Bharat Scope')->assertDontSee('Scope Office');
    $this->get(Desk::APP.'/projects')->assertOk()->assertDontSee('Scope Office');

    // Sohan, whose client it is, still reads all of it.
    Desk::as($this, $studio, 'sohan');
    expect(scopeListed($this, '/clients'))->toBe(['Bharat Scope'])->and(scopeListed($this, '/projects'))->toBe(['Scope Office']);
});

test('on a client with jobs of two salespeople, each reads the client and only the project that is theirs', function () {
    [$studio, $world] = scopeWorld($this, ['asha']);
    scopeFurtherJob($this, $studio, $world['asha']->client, 'sohan', 'ekta', 'Garden Room');

    foreach (['sara' => ['Scope Villa'], 'sohan' => ['Garden Room'], 'esha' => ['Scope Villa'], 'ekta' => ['Garden Room'],
        'owner' => ['Garden Room', 'Scope Villa'], 'bela' => ['Garden Room', 'Scope Villa']] as $who => $projects) {
        Desk::as($this, $studio, $who);
        expect(scopeListed($this, '/clients'))->toBe(['Asha Scope'])->and(scopeListed($this, '/projects'))->toBe($projects);
        // The client's own page, which for those who handle leads is the client tab of the lead page. The "Existing client"
        // note of a repeat enquiry names the earlier project on purpose, so it is read apart from the list.
        $page = $this->followingRedirects()->get(Desk::APP.'/clients/'.$world['asha']->client->public_id)->assertOk()->assertSee('Asha Scope');
        $list = (string) preg_replace('/<section class="card returning-client".*?<\/section>/s', '', (string) $page->getContent());
        foreach (['Scope Villa', 'Garden Room'] as $name) {
            expect(str_contains($list, $name))->toBe(in_array($name, $projects, true));
        }
    }
});

test('a member who both handles leads and builds BOQs reads the clients and projects of both', function (string $case, array $reads) {
    [$studio, $world] = scopeWorld($this);
    $studio['combo'] = Desk::member($studio['tenant'], 'sales', 'Combo Member', ['workspace.read', 'leads.edit', 'boq.view', 'boq.edit']);
    if (in_array($case, ['handles Chetan', 'handles Chetan and builds Bharat'], true)) {
        DB::table('leads')->where('id', $world['chetan']->lead->id)->update(['assignee_id' => $studio['combo']->id]);
    }
    if (in_array($case, ['builds Bharat', 'handles Chetan and builds Bharat'], true)) {
        Desk::give($studio, $world['bharat']->lead, 'combo');
    }

    Desk::as($this, $studio, 'combo');

    expect(scopeListed($this, '/clients'))->toBe(scopeNames($reads, 0))->and(scopeListed($this, '/projects'))->toBe(scopeNames($reads, 1));
    foreach ($world as $key => $record) {
        $this->getJson(Desk::APP.'/projects/'.$record->project->public_id)->assertStatus(in_array($key, $reads, true) ? 200 : 404);
    }
})->with([
    'neither yet' => ['neither yet', []],
    'handles Chetan' => ['handles Chetan', ['chetan']],
    'builds Bharat' => ['builds Bharat', ['bharat']],
    'handles Chetan and builds Bharat' => ['handles Chetan and builds Bharat', ['bharat', 'chetan']],
]);

test('another studio\'s clients and projects are never found', function (string $who) {
    [$studio, $world] = scopeWorld($this, ['asha']);
    [$other] = scopeWorld($this, ['bharat']);

    Desk::as($this, $other, $who);

    expect(scopeListed($this, '/clients'))->toBe(['Bharat Scope'])->and(scopeListed($this, '/projects'))->toBe(['Scope Office']);
    foreach (['/clients/'.$world['asha']->client->public_id, '/projects/'.$world['asha']->project->public_id, '/conversions/'.$world['asha']->conversion] as $path) {
        $this->getJson(Desk::APP.$path)->assertNotFound();
    }
    $this->patchJson(Desk::APP.'/clients/'.$world['asha']->client->public_id, ['name' => 'Taken', 'revision' => (int) $world['asha']->client->revision])
        ->assertStatus($who === 'owner' ? 404 : 403);
    expect(DB::table('clients')->where('id', $world['asha']->client->id)->value('name'))->toBe('Asha Scope');
})->with(['owner', 'bela', 'sohan']);

// ---------------------------------------------------------------------------------------------------------------
// 5. Creating the client and project from a final quotation
// ---------------------------------------------------------------------------------------------------------------

/** What the conversion form sends for the quotation of this lead. */
function scopeConversion(object $lead, object $quote, string $project = 'Confirmed project'): array
{
    return ['request_key' => (string) Str::uuid(), 'revision' => (int) Desk::quoteRow($quote->public_id)->revision,
        'lead_revision' => (int) DB::table('leads')->where('id', $lead->id)->value('revision'), 'project_name' => $project];
}

test('Owner, Manager and the BOQ Lead create the client and project from a final quotation, nobody else', function (string $who, bool $may) {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'accepted');

    Desk::as($this, $studio, $who);
    $this->get($quote->url.'/convert-to-project')->assertStatus($may ? 200 : 403);
    $this->postJson($quote->url.'/convert-to-project', scopeConversion($lead, $quote))->assertStatus($may ? 201 : 403);
    $this->postJson(Desk::APP.'/api/v1/quotations/'.$quote->public_id.'/conversion', scopeConversion($lead, $quote))->assertStatus($may ? 409 : 403);

    expect(DB::table('projects')->where('lead_id', $lead->id)->count())->toBe($may ? 1 : 0)
        ->and(DB::table('clients')->where('tenant_id', $studio['tenant'])->count())->toBe($may ? 1 : 0)
        ->and(DB::table('lead_conversions')->where('lead_id', $lead->id)->count())->toBe($may ? 1 : 0);
})->with([
    'Owner' => ['owner', true],
    'Manager' => ['mona', true],
    'the BOQ Lead' => ['bela', true],
    'the BOQ Maker who built the BOQ' => ['esha', false],
    'another BOQ Maker' => ['ekta', false],
    'the lead\'s salesperson' => ['sara', false],
    'another salesperson' => ['sohan', false],
    'a read-only viewer' => ['vera', false],
    'a Site Visitor' => ['vik', false],
    'a Site Visitor Lead' => ['lila', false],
]);

test('the BOQ Lead cannot create a project from a quotation the client has not finalised', function (?string $state) {
    [$studio, $lead, , $quote] = Desk::quoted($this, $state);

    Desk::as($this, $studio, 'bela');
    $response = $this->postJson($quote->url.'/convert-to-project', scopeConversion($lead, $quote));

    expect($response->status())->toBe(409)
        ->and(DB::table('projects')->where('lead_id', $lead->id)->count())->toBe(0)
        ->and(DB::table('clients')->where('tenant_id', $studio['tenant'])->count())->toBe(0);
})->with([
    'a fresh draft' => [null],
    'waiting for review' => ['pending'],
    'sent back to the maker' => ['returned'],
    'approved, not sent' => ['approved'],
    'with the client' => ['sent'],
    'refused by the client' => ['rejected'],
    'replaced by a newer version' => ['superseded'],
]);

test('the quotation page offers the conversion to those who may do it, and the result to those who may read it', function (string $who, bool $offered, int $after) {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'accepted');

    Desk::as($this, $studio, $who);
    $before = $this->followingRedirects()->get($quote->url)->assertOk();
    expect(str_contains((string) $before->getContent(), 'Convert to client &amp; project'))->toBe($offered);

    Desk::convert($this, $studio, $lead, $quote, 'bela', 'Alpha Home');
    $conversion = DB::table('lead_conversions')->where('lead_id', $lead->id)->value('public_id');

    Desk::as($this, $studio, $who);
    $this->followingRedirects()->get($quote->url)->assertOk()->assertSee('Open conversion')->assertDontSee('Convert to client &amp; project', false);
    $page = $this->followingRedirects()->get(Desk::APP.'/conversions/'.$conversion)->assertStatus($after);
    if ($after === 200) {
        $page->assertSee('Alpha Home')->assertSee('Alpha Client')->assertSee('Open client')->assertSee('Open project');
    }
})->with([
    'Owner' => ['owner', true, 200],
    'Manager' => ['mona', true, 200],
    'the BOQ Lead' => ['bela', true, 200],
    'the BOQ Maker who built the BOQ' => ['esha', false, 200],
    'a read-only viewer' => ['vera', false, 200],
]);

test('a BOQ Maker who was not given the lead opens neither its quotation nor its conversion', function () {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'accepted');

    Desk::as($this, $studio, 'ekta');
    $this->get($quote->url)->assertNotFound();
    $this->get($quote->url.'/convert-to-project')->assertForbidden();

    Desk::convert($this, $studio, $lead, $quote, 'bela', 'Alpha Home');
    Desk::as($this, $studio, 'ekta');
    $this->get($quote->url)->assertNotFound();
    $this->get(Desk::APP.'/conversions/'.DB::table('lead_conversions')->where('lead_id', $lead->id)->value('public_id'))->assertNotFound();
});

test('once the BOQ Lead has created the project, the lead\'s salesperson and BOQ Maker read it and others of their role do not', function () {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'accepted');
    $project = Desk::convert($this, $studio, $lead, $quote, 'bela', 'Alpha Home');
    $conversion = DB::table('lead_conversions')->where('lead_id', $lead->id)->first();
    $client = DB::table('clients')->where('id', $project->client_id)->first();

    expect($client->name)->toBe('Alpha Client')
        ->and((int) $project->quotation_id)->toBe((int) $quote->id)
        ->and((int) $conversion->client_id)->toBe((int) $client->id)
        // The won lead is closed, never lost.
        ->and(DB::table('lead_statuses')->where('id', DB::table('leads')->where('id', $lead->id)->value('status_id'))->value('stage'))->toBe('closed');

    foreach (['sara' => true, 'esha' => true, 'sohan' => false, 'ekta' => false, 'bela' => true, 'owner' => true] as $who => $reads) {
        Desk::as($this, $studio, $who);
        expect(scopeListed($this, '/clients'))->toBe($reads ? ['Alpha Client'] : [])->and(scopeListed($this, '/projects'))->toBe($reads ? ['Alpha Home'] : []);
        $this->followingRedirects()->get(Desk::APP.'/conversions/'.$conversion->public_id)->assertStatus($reads ? 200 : 404);
    }
});

test('the conversion page links each reader only to what they can open', function (string $who, bool $enquiry, bool $boq) {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'accepted');
    Desk::convert($this, $studio, $lead, $quote, 'bela', 'Alpha Home');

    Desk::as($this, $studio, $who);
    $page = (string) $this->followingRedirects()->get(Desk::APP.'/conversions/'.DB::table('lead_conversions')->where('lead_id', $lead->id)->value('public_id'))
        ->assertOk()->assertSee('Open client')->assertSee('Open project')->getContent();

    expect(str_contains($page, 'Open original enquiry'))->toBe($enquiry)->and(str_contains($page, 'Open source BOQ'))->toBe($boq);
})->with([
    'Owner' => ['owner', true, true],
    'Manager' => ['mona', true, true],
    'the BOQ Lead, who has no lead page' => ['bela', false, true],
    'the BOQ Maker' => ['esha', false, true],
    'the salesperson, who has no BOQ page' => ['sara', true, false],
]);

test('every button of the conversion page opens for the reader it is shown to', function (string $who, bool $boqSide) {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'accepted');
    Desk::convert($this, $studio, $lead, $quote, 'bela', 'Alpha Home');

    Desk::as($this, $studio, $who);
    $page = (string) $this->followingRedirects()->get(Desk::APP.'/conversions/'.DB::table('lead_conversions')->where('lead_id', $lead->id)->value('public_id'))
        ->assertOk()->assertSee('Open quotation')->getContent();
    preg_match_all('/<a class="button[^"]*" href="([^"]+)">([^<]+)<\/a>/', $page, $found, PREG_SET_ORDER);
    $buttons = collect($found)->filter(fn (array $link): bool => str_starts_with($link[2], 'Open '))->mapWithKeys(fn (array $link): array => [$link[2] => html_entity_decode($link[1])]);

    // The quotation is read in the BOQ module by whoever reads BOQs, and on the lead's own quotation page by its salesperson.
    expect($buttons->keys()->all())->toContain('Open client', 'Open project', 'Open quotation')
        ->and(str_contains($buttons['Open quotation'], '/leads/'))->toBe(! $boqSide)
        ->and(str_contains($buttons['Open quotation'], $quote->public_id))->toBeTrue();
    foreach ($buttons as $label => $href) {
        expect($this->followingRedirects()->get($href)->getStatusCode())->toBe(200, $who.': "'.$label.'" must open');
    }
})->with([
    'Owner' => ['owner', true],
    'Manager' => ['mona', true],
    'the BOQ Lead' => ['bela', true],
    'the BOQ Maker of the lead' => ['esha', true],
    'the read-only viewer' => ['vera', true],
    'the lead\'s salesperson, who has no BOQ page' => ['sara', false],
]);

test('the salesperson of another lead gets neither the conversion nor its quotation', function () {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'accepted');
    Desk::convert($this, $studio, $lead, $quote, 'bela', 'Alpha Home');

    Desk::as($this, $studio, 'sohan');
    $this->get(Desk::APP.'/conversions/'.DB::table('lead_conversions')->where('lead_id', $lead->id)->value('public_id'))->assertNotFound();
    $this->get(Desk::APP.'/leads/'.$lead->public_id.'/quotations/'.$quote->public_id)->assertForbidden();
    $this->get(Desk::APP.'/quotations/'.$quote->public_id)->assertForbidden();
});

test('the Projects page tells a search that found nothing apart from a studio without projects', function (string $query, string $title, bool $listed) {
    [$studio] = scopeWorld($this, ['asha']);

    Desk::as($this, $studio, 'owner');
    $page = $this->get(Desk::APP.'/projects'.$query)->assertOk();
    $listed ? $page->assertSee('Scope Villa') : $page->assertDontSee('Scope Villa')->assertSee($title);
    $page->assertDontSee($title === 'No projects match' ? 'No confirmed projects yet' : 'No projects match');
})->with([
    'no filter' => ['', 'No confirmed projects yet', true],
    'a name that starts the project name' => ['?search=Scope', 'No confirmed projects yet', true],
    'a word from the middle of the name' => ['?search=Villa', 'No confirmed projects yet', true],
    'a name nobody has' => ['?search=zzz', 'No projects match', false],
    'script text' => ['?search='.urlencode('<script>alert(1)</script>'), 'No projects match', false],
]);

test('a studio without any project keeps the first-time message on the Projects page', function () {
    $studio = Desk::studio($this);

    Desk::as($this, $studio, 'owner');
    $this->get(Desk::APP.'/projects')->assertOk()->assertSee('No confirmed projects yet')->assertDontSee('No projects match');
    $this->get(Desk::APP.'/projects?search=anything')->assertOk()->assertSee('No projects match')->assertDontSee('No confirmed projects yet');
});
