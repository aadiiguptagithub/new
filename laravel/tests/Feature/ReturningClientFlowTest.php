<?php

// The same person asks again (same phone or email).
//
//   Their lead is still open ........ the enquiry lands on that lead; no second lead.
//   Their lead is already won ....... a new lead under the same client, for the salesperson who knows them;
//                                     its own BOQ and quotation; when final, a second project under the same client.
//   On the new lead's page and on its BOQ page an "Existing client" note names the client, the earlier projects
//   with the quotation each was won on, and who built the BOQ last time.
//
// The first lead of these tests is Alpha Client: handled by Sara, BOQ built by Esha, won as the project "Alpha Home".

use App\Domain\Crm\BoqRequests;
use App\Domain\Crm\ConvertLead;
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

/**
 * Alpha Client's first lead, won.
 *
 * @return array{0: array<string, mixed>, 1: object, 2: object, 3: object, 4: object} studio, won lead, client, project, quotation
 */
function returningWon(TestCase $test): array
{
    [$studio, $lead, , $quote] = Desk::quoted($test, 'accepted');
    $project = Desk::convert($test, $studio, $lead, $quote, 'mona', 'Alpha Home');

    return [$studio, $lead, DB::table('clients')->where('id', $project->client_id)->first(), $project, Desk::quoteRow($quote->public_id)];
}

/** An enquiry reaching the studio, merged the way every intake (form, call, manual entry) is. */
function returningEnquiry(array $studio, array $details): object
{
    $lead = Desk::inStudio($studio, fn () => app(LeadDirectory::class)->record($details + ['name' => 'Alpha Client', 'source' => 'manual'],
        'manual:'.Str::uuid(), $studio['owner']->user->id, deduplicate: true));
    $lead->url_reference = DB::table('leads')->where('id', $lead->id)->value('url_reference');
    $lead->url = Desk::APP.'/leads/'.$lead->url_reference;
    $lead->boqUrl = Desk::APP.'/boqs/leads/'.$lead->url_reference;

    return $lead;
}

/** The contact details of an enquiry from the person behind $known (a lead or client row), written the named way. */
function returningContact(string $how, object $known): array
{
    $ten = LeadDirectory::normalizePhone($known->phone);

    return match ($how) {
        'the same phone' => ['phone' => $known->phone],
        'the phone without the country code' => ['phone' => $ten],
        'the phone with a leading zero' => ['phone' => '0'.$ten],
        'the phone written with spaces' => ['phone' => '+91 '.substr($ten, 0, 5).' '.substr($ten, 5)],
        'the same email' => ['email' => $known->email],
        'the email in capitals' => ['email' => strtoupper($known->email)],
        'the same phone and email' => ['phone' => $known->phone, 'email' => $known->email],
        'the same phone with a new email' => ['phone' => $known->phone, 'email' => 'new-address@client.test'],
        'a new phone with the same email' => ['phone' => '+917000000001', 'email' => $known->email],
    };
}

/** Turns BOQ on for the lead, has $maker build and the client accept, and $by create the project. Returns the project row. */
function returningWin(TestCase $test, array $studio, object $lead, string $maker, string $project, string $by = 'bela'): object
{
    Desk::inStudio($studio, fn () => app(BoqRequests::class)->send($lead->public_id, $studio['owner']->user->id, ['confirmed_via' => 'call', 'remark' => 'Client said yes'], 'lead_page'));
    Desk::give($studio, $lead, $maker);
    $quote = Desk::setQuote($studio, Desk::quote($studio, Desk::boq($studio, $lead, $maker), $maker), 'accepted');

    return Desk::convert($test, $studio, $lead, $quote, $by, $project);
}

/** The "Existing client" note of a page as text; null when the page has none. */
function returningNote(TestResponse $page): ?string
{
    if (preg_match('/<section class="card returning-client".*?<\/section>/s', (string) $page->getContent(), $note) !== 1) {
        return null;
    }

    return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $note[0])))));
}

dataset('ways the same person writes', ['the same phone', 'the phone without the country code', 'the phone with a leading zero', 'the phone written with spaces',
    'the same email', 'the email in capitals', 'the same phone and email', 'the same phone with a new email', 'a new phone with the same email']);

// ---------------------------------------------------------------------------------------------------------------
// 1. Which lead the enquiry lands on
// ---------------------------------------------------------------------------------------------------------------

test('while the lead is open, the same person asking again lands on that lead', function (string $how) {
    $studio = Desk::studio($this);
    $first = Desk::lead($studio, 'Alpha Client', 'sara', 'none');
    $known = DB::table('leads')->where('id', $first->id)->first();

    $again = returningEnquiry($studio, returningContact($how, $known) + ['requirements' => 'Also the study room']);

    expect((int) $again->id)->toBe((int) $first->id)
        ->and(DB::table('leads')->where('tenant_id', $studio['tenant'])->count())->toBe(1)
        ->and((int) DB::table('leads')->where('id', $first->id)->value('submission_count'))->toBe(2)
        ->and(DB::table('leads')->where('id', $first->id)->value('client_id'))->toBeNull()
        ->and(DB::table('lead_activity')->where('lead_id', $first->id)->where('kind', 'lead.resubmitted')->count())->toBe(1);

    Desk::as($this, $studio, 'sara');
    expect(returningNote($this->get($first->url)->assertOk()))->toBeNull();
})->with('ways the same person writes');

test('once the lead is won, the same person asking again becomes a new lead under the same client', function (string $how) {
    [$studio, $first, $client] = returningWon($this);
    $won = DB::table('leads')->where('id', $first->id)->first();

    $again = returningEnquiry($studio, returningContact($how, $won) + ['requirements' => 'Second home']);
    $row = DB::table('leads')->where('id', $again->id)->first();

    expect((int) $again->id)->not->toBe((int) $first->id)
        ->and((int) $row->client_id)->toBe((int) $client->id)
        // It goes to the salesperson who knows this client.
        ->and((int) $row->assignee_id)->toBe((int) $studio['sara']->id)
        // A fresh lead: open, BOQ off, nothing carried over.
        ->and(DB::table('lead_statuses')->where('id', $row->status_id)->value('stage'))->not->toBe('closed')
        ->and($row->boq_transferred_at)->toBeNull()
        ->and((int) $row->submission_count)->toBe(1)
        ->and(DB::table('boq_templates')->where('lead_id', $again->id)->count())->toBe(0)
        ->and(DB::table('lead_activity')->where('lead_id', $again->id)->where('kind', 'lead.returning_client')->count())->toBe(1)
        // The won lead and its client stay exactly as they were.
        ->and(DB::table('leads')->where('id', $first->id)->first())->toEqual($won)
        ->and(DB::table('clients')->where('tenant_id', $studio['tenant'])->count())->toBe(1)
        ->and(DB::table('leads')->where('tenant_id', $studio['tenant'])->count())->toBe(2);
})->with('ways the same person writes');

test('one more message from them goes onto the new open lead, not onto a third', function (string $how) {
    [$studio, $first, $client] = returningWon($this);
    $won = DB::table('leads')->where('id', $first->id)->first();
    $second = returningEnquiry($studio, ['phone' => $won->phone, 'email' => $won->email]);

    $third = returningEnquiry($studio, returningContact($how, $won) + ['requirements' => 'Please call after 6 pm']);

    expect((int) $third->id)->toBe((int) $second->id)
        ->and(DB::table('leads')->where('tenant_id', $studio['tenant'])->count())->toBe(2)
        ->and((int) DB::table('leads')->where('id', $second->id)->value('submission_count'))->toBe(2)
        ->and((int) DB::table('leads')->where('id', $first->id)->value('submission_count'))->toBe((int) $won->submission_count);
})->with(['the same phone', 'the same email', 'the phone written with spaces', 'the email in capitals']);

test('a stranger with another phone and email is a first-time lead', function () {
    [$studio, $first] = returningWon($this);

    $stranger = returningEnquiry($studio, ['name' => 'Beta Client', 'phone' => '+917000000009', 'email' => 'beta@client.test']);

    expect((int) $stranger->id)->not->toBe((int) $first->id)
        ->and(DB::table('leads')->where('id', $stranger->id)->value('client_id'))->toBeNull()
        ->and(DB::table('lead_activity')->where('lead_id', $stranger->id)->where('kind', 'lead.returning_client')->exists())->toBeFalse();

    Desk::as($this, $studio, 'owner');
    expect(returningNote($this->get($stranger->url)->assertOk()))->toBeNull();
    $this->get($stranger->url)->assertDontSee('Repeat client');
});

test('a contact changed on the client page after the win is recognised too', function (string $field, string $value, array $enquiry) {
    [$studio, , $client] = returningWon($this);
    DB::table('clients')->where('id', $client->id)->update([$field => $value]);

    $again = returningEnquiry($studio, $enquiry);

    expect((int) DB::table('leads')->where('id', $again->id)->value('client_id'))->toBe((int) $client->id)
        ->and((int) DB::table('leads')->where('id', $again->id)->value('assignee_id'))->toBe((int) $studio['sara']->id);
})->with([
    'a new phone' => ['phone', '+917000000321', ['phone' => '7000000321']],
    'a new email' => ['email', 'Office@Alpha.test', ['email' => 'office@alpha.test']],
]);

test('the new lead goes to whoever handles this client now', function (string $case, ?string $handler) {
    [$studio, $first] = returningWon($this);
    $won = DB::table('leads')->where('id', $first->id)->first();
    match ($case) {
        'the same salesperson' => null,
        'the won lead moved to another salesperson' => DB::table('leads')->where('id', $first->id)->update(['assignee_id' => $studio['sohan']->id]),
        'their salesperson has left' => DB::table('memberships')->where('id', $studio['sara']->id)->update(['status' => 'suspended']),
        'the won lead had no handler' => DB::table('leads')->where('id', $first->id)->update(['assignee_id' => null]),
        'a handler is named on the enquiry' => null,
    };

    $again = returningEnquiry($studio, ['phone' => $won->phone] + ($case === 'a handler is named on the enquiry' ? ['assignee_id' => $studio['sohan']->id] : []));
    $assignee = DB::table('leads')->where('id', $again->id)->value('assignee_id');

    // With nobody to give it to, the lead waits for the Owner to assign it.
    expect($assignee === null ? null : (int) $assignee)->toBe($handler === null ? null : (int) $studio[$handler]->id)
        ->and((int) DB::table('leads')->where('id', $again->id)->value('client_id'))->toBe((int) DB::table('lead_conversions')->where('lead_id', $first->id)->value('client_id'));
})->with([
    'the same salesperson' => ['the same salesperson', 'sara'],
    'the won lead moved to another salesperson' => ['the won lead moved to another salesperson', 'sohan'],
    'their salesperson has left' => ['their salesperson has left', null],
    'the won lead had no handler' => ['the won lead had no handler', null],
    'a handler is named on the enquiry' => ['a handler is named on the enquiry', 'sohan'],
]);

// ---------------------------------------------------------------------------------------------------------------
// 2. The "Existing client" note
// ---------------------------------------------------------------------------------------------------------------

test('the lead page of the new enquiry says this is an existing client, on every tab', function (string $who, string $tab) {
    [$studio, $first, , , $quote] = returningWon($this);
    $again = returningEnquiry($studio, ['phone' => DB::table('leads')->where('id', $first->id)->value('phone')]);

    Desk::as($this, $studio, $who);
    $page = $this->get($again->url.($tab === 'overview' ? '' : '?tab='.$tab))->assertOk()->assertSee('Repeat client');
    $note = returningNote($page);

    expect($note)->not->toBeNull()
        ->toContain('Existing client')
        ->toContain('Alpha Client is already a client · enquiry no. 2')
        ->toContain('Alpha Home')->toContain('Confirmed')->toContain('quotation '.$quote->number)
        ->toContain('The last BOQ for this client was built by Esha Estimator.')
        ->toContain('This enquiry is its own lead with its own BOQ and quotation. When it is final, a new project is added under the same client.')
        ->toContain('Open client');
    expect(substr_count((string) $page->getContent(), 'data-returning-client'))->toBe(1);
})->with(['sara', 'owner', 'mona'])->with(['overview', 'conversation', 'requirements', 'site_visit']);

test('the BOQ page of the new enquiry says the same, in every section, to everyone on the BOQ side', function (string $who, string $section) {
    [$studio, $first, , , $quote] = returningWon($this);
    $again = returningEnquiry($studio, ['phone' => DB::table('leads')->where('id', $first->id)->value('phone')]);
    Desk::inStudio($studio, fn () => app(BoqRequests::class)->send($again->public_id, $studio['sara']->user->id, ['confirmed_via' => 'call', 'remark' => 'Client said yes'], 'lead_page'));
    // This time the BOQ goes to the other Maker.
    Desk::give($studio, $again, 'ekta');

    Desk::as($this, $studio, $who);
    $note = returningNote($this->get($again->boqUrl.($section === 'boqs' ? '' : '/'.$section))->assertOk());

    expect($note)->not->toBeNull()
        ->toContain('Alpha Client is already a client · enquiry no. 2')
        ->toContain('Alpha Home')->toContain('quotation '.$quote->number)
        ->toContain('The last BOQ for this client was built by Esha Estimator.')
        ->toContain('Open client');
})->with(['bela', 'ekta', 'owner', 'mona', 'vera'])->with(['boqs', 'hand-over', 'requirements', 'remarks', 'site-report']);

test('"Open client" on the note opens the client for whoever reads the note', function (string $who) {
    [$studio, $first, $client] = returningWon($this);
    $again = returningEnquiry($studio, ['phone' => DB::table('leads')->where('id', $first->id)->value('phone')]);
    Desk::inStudio($studio, fn () => app(BoqRequests::class)->send($again->public_id, $studio['sara']->user->id, ['confirmed_via' => 'call', 'remark' => 'Client said yes'], 'lead_page'));
    Desk::give($studio, $again, 'ekta');

    Desk::as($this, $studio, $who);
    $page = $this->get(in_array($who, ['sara', 'owner'], true) ? $again->url : $again->boqUrl)->assertOk();
    expect(preg_match('/<section class="card returning-client".*?href="([^"]+\/clients\/[^"]+)"/s', (string) $page->getContent(), $link))->toBe(1);

    $this->followingRedirects()->get(html_entity_decode($link[1]))->assertOk()->assertSee('Alpha Client');
    $this->getJson(Desk::APP.'/clients/'.$client->public_id)->assertOk();
})->with(['sara', 'owner', 'bela', 'ekta', 'vera']);

test('a first-time lead has no such note, on its lead page or its BOQ page, before or after it is won', function () {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Alpha Client');

    Desk::as($this, $studio, 'owner');
    expect(returningNote($this->get($lead->url)->assertOk()))->toBeNull()
        ->and(returningNote($this->get($lead->boqUrl)->assertOk()))->toBeNull();
    $this->get($lead->url)->assertDontSee('Repeat client');

    Desk::give($studio, $lead, 'esha');
    $quote = Desk::setQuote($studio, Desk::quote($studio, Desk::boq($studio, $lead, 'esha'), 'esha'), 'accepted');
    Desk::convert($this, $studio, $lead, $quote, 'bela', 'Alpha Home');

    Desk::as($this, $studio, 'owner');
    expect(returningNote($this->followingRedirects()->get($lead->url)->assertOk()))->toBeNull()
        ->and(returningNote($this->get($lead->boqUrl)->assertOk()))->toBeNull();
});

test('a third job lists both earlier projects, the newest first, and the Maker of the latest one', function () {
    [$studio, $first, , , $firstQuote] = returningWon($this);
    $phone = DB::table('leads')->where('id', $first->id)->value('phone');
    $second = returningEnquiry($studio, ['phone' => $phone]);
    $secondProject = returningWin($this, $studio, $second, 'ekta', 'Beach House');
    $third = returningEnquiry($studio, ['phone' => $phone]);

    Desk::as($this, $studio, 'sara');
    $note = returningNote($this->get($third->url)->assertOk());

    expect((int) $third->id)->not->toBe((int) $second->id)
        ->and($note)->toContain('enquiry no. 3')->toContain('Alpha Home')->toContain('Beach House')
        ->toContain('quotation '.$firstQuote->number)->toContain('quotation '.DB::table('boq_quotations')->where('id', $secondProject->quotation_id)->value('number'))
        ->toContain('The last BOQ for this client was built by Ekta Estimator.')
        ->and(strpos($note, 'Beach House'))->toBeLessThan(strpos($note, 'Alpha Home'));
    // The second lead, now won, names only the project that came before it.
    $earlier = returningNote($this->followingRedirects()->get($second->url)->assertOk());
    expect($earlier)->toContain('enquiry no. 2')->toContain('Alpha Home')->not->toContain('Beach House');
});

test('with more than five earlier projects the note lists five and counts the rest', function () {
    [$studio, $first] = returningWon($this);
    Desk::plan($studio, ['project_limit' => 20]);
    $phone = DB::table('leads')->where('id', $first->id)->value('phone');
    foreach (['Job Two', 'Job Three', 'Job Four', 'Job Five', 'Job Six', 'Job Seven'] as $name) {
        returningWin($this, $studio, returningEnquiry($studio, ['phone' => $phone]), 'esha', $name);
    }
    $next = returningEnquiry($studio, ['phone' => $phone]);

    Desk::as($this, $studio, 'owner');
    $note = returningNote($this->get($next->url)->assertOk());

    expect($note)->toContain('enquiry no. 8')->toContain('and 2 more earlier projects.')
        ->toContain('Job Seven')->toContain('Job Six')->toContain('Job Five')->toContain('Job Four')->toContain('Job Three')
        ->not->toContain('Job Two')->not->toContain('Alpha Home');
});

// ---------------------------------------------------------------------------------------------------------------
// 3. The new enquiry becomes a second project under the same client
// ---------------------------------------------------------------------------------------------------------------

/** The new enquiry of Alpha Client with a final quotation, ready to become a project. */
function returningReady(TestCase $test): array
{
    [$studio, $first, $client] = returningWon($test);
    $again = returningEnquiry($studio, ['phone' => DB::table('leads')->where('id', $first->id)->value('phone')]);
    Desk::inStudio($studio, fn () => app(BoqRequests::class)->send($again->public_id, $studio['sara']->user->id, ['confirmed_via' => 'call', 'remark' => 'Client said yes'], 'lead_page'));
    Desk::give($studio, $again, 'ekta');
    $quote = Desk::setQuote($studio, Desk::quote($studio, Desk::boq($studio, $again, 'ekta'), 'ekta'), 'accepted');

    return [$studio, $again, $client, $quote];
}

function returningForm(object $lead, object $quote, array $more = []): array
{
    return $more + ['request_key' => (string) Str::uuid(), 'revision' => (int) Desk::quoteRow($quote->public_id)->revision,
        'lead_revision' => (int) DB::table('leads')->where('id', $lead->id)->value('revision'), 'project_name' => 'Second Home'];
}

test('the conversion form of a repeat enquiry offers only its own client', function (string $who) {
    [$studio, , $client, $quote] = returningReady($this);

    Desk::as($this, $studio, $who);
    $page = $this->get($quote->url.'/convert-to-project')->assertOk()
        ->assertSee('Alpha Client (existing client of this enquiry)')
        ->assertSee('This is a repeat enquiry of Alpha Client. The new project is added under the same client; no second client is created.');

    expect(preg_match('/<select name="client">(.*?)<\/select>/s', (string) $page->getContent(), $select))->toBe(1)
        ->and(substr_count($select[1], '<option'))->toBe(1)
        ->and($select[1])->toContain('value="'.$client->public_id.'"');
})->with(['owner', 'mona', 'bela']);

test('converting the repeat enquiry adds a second project under the same client', function (string $who, string $client) {
    [$studio, $again, $known, $quote] = returningReady($this);

    Desk::as($this, $studio, $who);
    $this->postJson($quote->url.'/convert-to-project', returningForm($again, $quote, $client === 'named' ? ['client' => $known->public_id] : []))
        ->assertCreated()->assertJsonPath('client', $known->public_id);

    expect(DB::table('clients')->where('tenant_id', $studio['tenant'])->count())->toBe(1)
        ->and(DB::table('projects')->where('client_id', $known->id)->orderBy('id')->pluck('name')->all())->toBe(['Alpha Home', 'Second Home'])
        ->and((int) DB::table('projects')->where('lead_id', $again->id)->value('quotation_id'))->toBe((int) $quote->id)
        // The client's own details are left as they were.
        ->and(DB::table('clients')->where('id', $known->id)->first())->toEqual($known)
        ->and(DB::table('lead_statuses')->where('id', DB::table('leads')->where('id', $again->id)->value('status_id'))->value('stage'))->toBe('closed');
})->with(['owner', 'mona', 'bela'])->with(['client left to the form' => ['left'], 'the same client named' => ['named']]);

test('the project of a repeat enquiry cannot be put under another client', function (string $who) {
    [$studio, $again, $known, $quote] = returningReady($this);
    $other = DB::table('clients')->insertGetId(['tenant_id' => $studio['tenant'], 'public_id' => (string) Str::ulid(), 'name' => 'Other Client',
        'phone' => '+917000000777', 'created_by' => $studio['owner']->user->id, 'created_at' => now(), 'updated_at' => now()]);

    Desk::as($this, $studio, $who);
    $this->postJson($quote->url.'/convert-to-project', returningForm($again, $quote, ['client' => DB::table('clients')->where('id', $other)->value('public_id')]))
        ->assertStatus(409)->assertJsonPath('message', ConvertLead::OTHER_CLIENT);

    expect(DB::table('projects')->where('tenant_id', $studio['tenant'])->pluck('name')->all())->toBe(['Alpha Home'])
        ->and(DB::table('lead_conversions')->where('lead_id', $again->id)->exists())->toBeFalse()
        ->and((int) DB::table('leads')->where('id', $again->id)->value('client_id'))->toBe((int) $known->id);
    // The right client still works afterwards.
    $this->postJson($quote->url.'/convert-to-project', returningForm($again, $quote))->assertCreated()->assertJsonPath('client', $known->public_id);
})->with(['owner', 'mona', 'bela']);

test('those who cannot create a project cannot do it for a repeat enquiry either', function (string $who) {
    [$studio, $again, , $quote] = returningReady($this);

    Desk::as($this, $studio, $who);
    $this->get($quote->url.'/convert-to-project')->assertForbidden();
    $this->postJson($quote->url.'/convert-to-project', returningForm($again, $quote))->assertForbidden();

    expect(DB::table('projects')->where('tenant_id', $studio['tenant'])->count())->toBe(1);
})->with(['sara', 'sohan', 'ekta', 'esha', 'vera', 'vik', 'lila']);

test('after the second win, each member reads the client with the projects that are theirs', function (string $who, array $projects) {
    [$studio, $again, $known, $quote] = returningReady($this);
    Desk::convert($this, $studio, $again, $quote, 'bela', 'Second Home');

    Desk::as($this, $studio, $who);
    $listed = collect($this->getJson(Desk::APP.'/projects')->assertOk()->json('data.data'))->pluck('name')->sort()->values()->all();
    expect($listed)->toBe($projects);
    if ($projects === []) {
        $this->getJson(Desk::APP.'/clients/'.$known->public_id)->assertNotFound();
    } else {
        $ofClient = collect($this->getJson(Desk::APP.'/clients/'.$known->public_id)->assertOk()->assertJsonPath('data.name', 'Alpha Client')->json('projects.data'))
            ->pluck('name')->sort()->values()->all();
        expect($ofClient)->toBe($projects);
    }
})->with([
    'Owner' => ['owner', ['Alpha Home', 'Second Home']],
    'the BOQ Lead' => ['bela', ['Alpha Home', 'Second Home']],
    'the salesperson of both leads' => ['sara', ['Alpha Home', 'Second Home']],
    'the Maker of the first job' => ['esha', ['Alpha Home']],
    'the Maker of the second job' => ['ekta', ['Second Home']],
    'a salesperson of neither' => ['sohan', []],
]);

// ---------------------------------------------------------------------------------------------------------------
// 4. "New enquiry" from the client's page
// ---------------------------------------------------------------------------------------------------------------

test('a new enquiry is started from the client page by those who handle its leads', function (string $who, int $status) {
    [$studio, $first, $client] = returningWon($this);

    Desk::as($this, $studio, $who);
    $response = $this->postJson(Desk::APP.'/clients/'.$client->public_id.'/enquiries', ['request_key' => (string) Str::uuid()])->assertStatus($status);

    $made = DB::table('leads')->where('tenant_id', $studio['tenant'])->where('id', '<>', $first->id)->get();
    expect($made)->toHaveCount($status === 201 ? 1 : 0);
    if ($status === 201) {
        $response->assertJsonPath('data.created', true)->assertJsonPath('data.id', $made[0]->public_id);
        expect((int) $made[0]->client_id)->toBe((int) $client->id)
            ->and((int) $made[0]->assignee_id)->toBe((int) $studio['sara']->id)
            ->and($made[0]->name)->toBe('Alpha Client')
            ->and($made[0]->phone)->toBe($client->phone);
    }
})->with([
    'Owner' => ['owner', 201],
    'Manager' => ['mona', 201],
    'the client\'s own salesperson' => ['sara', 201],
    'another salesperson' => ['sohan', 403],
    'the BOQ Lead' => ['bela', 403],
    'the BOQ Maker of the first job' => ['esha', 403],
    'a read-only viewer' => ['vera', 403],
    'a Site Visitor' => ['vik', 403],
]);

test('"New enquiry" opens the client\'s open enquiry instead of adding another, and adds one once that is won', function (string $who) {
    [$studio, $first, $client] = returningWon($this);
    $open = returningEnquiry($studio, ['phone' => DB::table('leads')->where('id', $first->id)->value('phone')]);
    $address = Desk::APP.'/clients/'.$client->public_id.'/enquiries';

    Desk::as($this, $studio, $who);
    $this->postJson($address, ['request_key' => (string) Str::uuid()])->assertOk()->assertJsonPath('data.created', false)->assertJsonPath('data.id', $open->public_id);
    expect(DB::table('leads')->where('tenant_id', $studio['tenant'])->count())->toBe(2);

    returningWin($this, $studio, $open, 'esha', 'Second Home');
    Desk::as($this, $studio, $who);
    $third = $this->postJson($address, ['request_key' => (string) Str::uuid()])->assertCreated()->assertJsonPath('data.created', true)->json('data.id');

    expect(DB::table('leads')->where('tenant_id', $studio['tenant'])->count())->toBe(3)
        ->and((int) DB::table('leads')->where('public_id', $third)->value('client_id'))->toBe((int) $client->id);
    // The same button pressed twice by mistake (same key) makes one lead.
    $key = (string) Str::uuid();
    returningWin($this, $studio, (object) ['public_id' => $third, 'id' => DB::table('leads')->where('public_id', $third)->value('id'), 'name' => 'Alpha Client'], 'esha', 'Third Home');
    Desk::as($this, $studio, $who);
    $fourth = $this->postJson($address, ['request_key' => $key])->assertCreated()->json('data.id');
    $this->postJson($address, ['request_key' => $key])->assertOk()->assertJsonPath('data.id', $fourth);
    expect(DB::table('leads')->where('tenant_id', $studio['tenant'])->count())->toBe(4);
})->with(['owner', 'sara']);
