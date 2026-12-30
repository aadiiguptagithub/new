<?php

// Phase 5 · a BOQ Maker reads BOQ and quotation data only of the leads given to them, everywhere.
// The BOQ pages themselves are covered in LeadMemberBoqTest and BoqDeskAssignTest. This file covers the
// other doors to the same data: the workspace search, the cost reports, the Projects list and the AI assistant.
//   Three leads, each with a BOQ and a quotation sent to the client:
//     Alpha is given to Esha, Beta to Ekta, Gamma still waits for a BOQ Maker.
//   Whoever runs the BOQ desk (Owner, Manager, BOQ Lead) reads all three.

use App\Domain\Crm\ConvertLead;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const SCOPE_LEADS = ['Alpha', 'Beta', 'Gamma'];

/** Who reads which lead's BOQ data. */
const SCOPE_READS = [
    'owner' => ['Alpha', 'Beta', 'Gamma'],
    'mona' => ['Alpha', 'Beta', 'Gamma'],
    'bela' => ['Alpha', 'Beta', 'Gamma'],
    'esha' => ['Alpha'],
    'ekta' => ['Beta'],
];

/** @return array<string, mixed> the studio with its three quoted leads under 'cases' */
function scopeStudio(TestCase $test): array
{
    $studio = Desk::studio($test);
    foreach (['Alpha' => ['esha', '100'], 'Beta' => ['ekta', '250'], 'Gamma' => [null, '400']] as $name => [$maker, $rate]) {
        $lead = Desk::lead($studio, $name.' Scopecase');
        $boq = Desk::boq($studio, $lead, 'owner', $rate);
        $quote = Desk::setQuote($studio, Desk::quote($studio, $boq), 'sent');
        if ($maker !== null) {
            Desk::give($studio, $lead, $maker);
        }
        $studio['cases'][$name] = ['lead' => $lead, 'boq' => $boq, 'quote' => $quote];
    }

    return $studio;
}

/** @return list<string> the leads (Alpha, Beta, Gamma) whose BOQ the search offers this member */
function scopeSearched(TestCase $test, string $term = 'Scopecase'): array
{
    $groups = collect($test->getJson(Desk::APP.'/api/v1/search?q='.urlencode($term))->assertOk()->json('groups'))->keyBy('label');
    $found = [];
    foreach ($groups['BOQs']['items'] ?? [] as $item) {
        $found[] = Str::before($item['title'], ' Scopecase');
        // Whatever the search offers must open.
        $test->get($item['url'])->assertOk();
    }
    sort($found);

    return $found;
}

/** Makes the lead a project: the client said yes and a Manager created the project. */
function scopeProject(array $studio, string $name): void
{
    $case = $studio['cases'][$name];
    $final = Desk::setQuote($studio, $case['quote'], 'accepted');
    Desk::inStudio($studio, fn () => app(ConvertLead::class)->convert($studio['mona']->user, $final->public_id, [
        'request_key' => (string) Str::uuid(), 'revision' => (int) $final->revision,
        'lead_revision' => (int) DB::table('leads')->where('id', $case['lead']->id)->value('revision'), 'project_name' => $name.' residence',
    ]));
}

/** Switches the studio's AI assistant on with a stand-in provider that records what the server sends out. */
function scopeAssistant(TestCase $test, array $studio, ?string &$sent): void
{
    Desk::as($test, $studio, 'owner');
    $test->postJson(Desk::APP.'/settings/ai-connect', [
        'provider' => 'dl_deepseek', 'base_url' => 'https://api.dl.new/v1', 'model' => 'deepseek/deepseek-v4.1-flash-1017',
        'api_key' => 'dl_sk_standInKeyForTests000000000', 'enabled' => true, 'share_client_data' => true,
    ])->assertOk();
    Http::fake(['https://api.dl.new/v1/chat/completions' => function (OutgoingRequest $request) use (&$sent) {
        $sent = (string) ($request->data()['messages'][0]['content'] ?? '');

        return Http::response(['choices' => [['message' => ['content' => 'Here is the summary.']]]]);
    }]);
}

/** @return array<string, mixed> the studio data the assistant was given for this member's question */
function scopeAsked(TestCase $test, ?string &$sent, ?string $path = null): array
{
    $sent = null;
    $test->postJson(Desk::APP.'/api/v1/ai/ask', ['prompt' => 'Summarize my quotations'] + ($path === null ? [] : ['current_path' => $path]))->assertOk();
    expect($sent)->toBeString();

    // The data stands between two marks that are new for every question.
    expect(preg_match('/<<<(DATA-\w+)\n(.*)\n\1>>>/s', Str::afterLast($sent, 'AUTHORIZED_PANEL_CONTEXT_JSON:'), $found))->toBe(1);

    return json_decode($found[2], true, flags: JSON_THROW_ON_ERROR);
}

// ---------------------------------------------------------------------------------------------------------------
// 1. Workspace search
// ---------------------------------------------------------------------------------------------------------------

test('the workspace search offers a BOQ only to members who may open it', function (string $who, array $found) {
    $studio = scopeStudio($this);
    Desk::as($this, $studio, $who);

    expect(scopeSearched($this))->toBe($found);
    foreach (SCOPE_LEADS as $name) {
        expect(scopeSearched($this, $name.' Scopecase BOQ'))->toBe(in_array($name, $found, true) ? [$name] : []);
    }
})->with([
    'the Owner' => ['owner', ['Alpha', 'Beta', 'Gamma']],
    'a Manager' => ['mona', ['Alpha', 'Beta', 'Gamma']],
    'the BOQ Lead' => ['bela', ['Alpha', 'Beta', 'Gamma']],
    'the BOQ Maker of Alpha' => ['esha', ['Alpha']],
    'the BOQ Maker of Beta' => ['ekta', ['Beta']],
    'a Viewer, who edits no BOQ' => ['vera', []],
    'the lead\'s Sales member' => ['sara', []],
    'another Sales member' => ['sohan', []],
    'a Site Visitor' => ['vik', []],
    'a Site Visitor Lead' => ['lila', []],
]);

test('the search follows the BOQ when it is given, moved or taken back', function (string $case, array $esha, array $ekta) {
    $studio = scopeStudio($this);
    $alpha = $studio['cases']['Alpha']['lead'];
    $gamma = $studio['cases']['Gamma']['lead'];
    match ($case) {
        'Alpha moved to Ekta' => Desk::give($studio, $alpha, 'ekta'),
        'Alpha taken back' => Desk::give($studio, $alpha, null),
        'Gamma given to Esha' => Desk::give($studio, $gamma, 'esha'),
        'Gamma given to Ekta' => Desk::give($studio, $gamma, 'ekta'),
        'Alpha moved to Ekta and back' => [Desk::give($studio, $alpha, 'ekta'), Desk::give($studio, $alpha, 'esha')],
        'Alpha given to a Manager' => Desk::give($studio, $alpha, 'mona'),
        'Ekta suspended' => DB::table('memberships')->where('id', $studio['ekta']->id)->update(['status' => 'suspended']),
        'nothing changed' => null,
    };

    Desk::as($this, $studio, 'esha');
    expect(scopeSearched($this))->toBe($esha);
    if ($case !== 'Ekta suspended') {
        Desk::as($this, $studio, 'ekta');
        expect(scopeSearched($this))->toBe($ekta);
    }
    Desk::as($this, $studio, 'bela');
    expect(scopeSearched($this))->toBe(['Alpha', 'Beta', 'Gamma']);
})->with([
    'nothing changed' => ['nothing changed', ['Alpha'], ['Beta']],
    'Alpha moved to Ekta' => ['Alpha moved to Ekta', [], ['Alpha', 'Beta']],
    'Alpha taken back' => ['Alpha taken back', [], ['Beta']],
    'Gamma given to Esha' => ['Gamma given to Esha', ['Alpha', 'Gamma'], ['Beta']],
    'Gamma given to Ekta' => ['Gamma given to Ekta', ['Alpha'], ['Beta', 'Gamma']],
    'Alpha moved to Ekta and back' => ['Alpha moved to Ekta and back', ['Alpha'], ['Beta']],
    'Alpha given to a Manager' => ['Alpha given to a Manager', [], ['Beta']],
    'the other Maker suspended' => ['Ekta suspended', ['Alpha'], []],
]);

test('the search never offers the BOQ of another studio', function (string $who) {
    $studio = scopeStudio($this);
    $other = scopeStudio($this);

    Desk::as($this, $other, $who);
    $mine = scopeSearched($this);
    Desk::as($this, $studio, $who);
    expect(scopeSearched($this))->toBe($mine);
    foreach ($other['cases'] as $case) {
        $this->get(Desk::APP.'/boqs/'.$case['boq']['scope'])->assertNotFound();
    }
})->with(['owner', 'bela', 'esha', 'ekta']);

// ---------------------------------------------------------------------------------------------------------------
// 2. Cost reports
// ---------------------------------------------------------------------------------------------------------------

test('the cost reports list only the BOQs and quotations the member may read', function (string $who) {
    $studio = scopeStudio($this);
    Desk::as($this, $studio, $who);
    $page = $this->get(Desk::APP.'/reports/cost-margins')->assertOk();

    foreach ($studio['cases'] as $name => $case) {
        $reads = in_array($name, SCOPE_READS[$who], true);
        $reads ? $page->assertSee($name.' Scopecase') : $page->assertDontSee($name.' Scopecase');
        $reads ? $page->assertSee($case['quote']->number) : $page->assertDontSee($case['quote']->number);
        $this->get(Desk::APP.'/reports/cost-margins?quotation='.$case['quote']->public_id)->assertStatus($reads ? 200 : 404);
        $this->get(Desk::APP.'/reports/cost-margins?scope='.$case['boq']['scope'])->assertStatus($reads ? 200 : 404);
        $this->get(Desk::APP.'/cost-reports?quotation='.$case['quote']->public_id)->assertStatus($reads ? 200 : 404);
    }
})->with(array_keys(SCOPE_READS));

test('a member without a BOQ seat never opens the cost reports', function (string $who) {
    $studio = scopeStudio($this);
    Desk::as($this, $studio, $who);

    $this->get(Desk::APP.'/reports/cost-margins')->assertForbidden();
    foreach ($studio['cases'] as $case) {
        $this->get(Desk::APP.'/reports/cost-margins?quotation='.$case['quote']->public_id)->assertForbidden();
        $this->get(Desk::APP.'/reports/cost-margins?scope='.$case['boq']['scope'])->assertForbidden();
    }
})->with(['vera', 'sara', 'sohan', 'vik', 'lila']);

test('the cost report of a quotation follows the BOQ when it changes hands', function (string $case, int $esha, int $ekta) {
    $studio = scopeStudio($this);
    $alpha = $studio['cases']['Alpha'];
    match ($case) {
        'moved to Ekta' => Desk::give($studio, $alpha['lead'], 'ekta'),
        'taken back' => Desk::give($studio, $alpha['lead'], null),
        'still with Esha' => null,
    };
    $url = Desk::APP.'/reports/cost-margins?quotation='.$alpha['quote']->public_id;

    Desk::as($this, $studio, 'esha');
    $this->get($url)->assertStatus($esha);
    Desk::as($this, $studio, 'ekta');
    $this->get($url)->assertStatus($ekta);
    Desk::as($this, $studio, 'bela');
    $this->get($url)->assertOk();
})->with([
    'still with Esha' => ['still with Esha', 200, 404],
    'moved to Ekta' => ['moved to Ekta', 404, 200],
    'taken back' => ['taken back', 404, 404],
]);

// ---------------------------------------------------------------------------------------------------------------
// 3. Projects list
// ---------------------------------------------------------------------------------------------------------------

test('the Projects list shows a BOQ Maker only the projects of the leads given to them, each with its BOQ link', function (string $who, array $linked) {
    $studio = scopeStudio($this);
    scopeProject($studio, 'Alpha');
    scopeProject($studio, 'Beta');
    Desk::as($this, $studio, $who);
    $page = $this->get(Desk::APP.'/projects')->assertOk();

    expect(substr_count($page->getContent(), 'Open BOQ'))->toBe(count($linked));
    foreach (['Alpha', 'Beta'] as $name) {
        $case = $studio['cases'][$name];
        $shown = in_array($name, $linked, true);
        $shown ? $page->assertSee($name.' residence')->assertSee($case['quote']->number) : $page->assertDontSee($name.' residence')->assertDontSee($case['quote']->number);
        $this->get(Desk::APP.'/boqs/'.$case['boq']['scope'])->assertStatus($shown ? 200 : 404);
    }
    // The same list as data names the same projects and carries nothing of their BOQ or quotation, for anyone.
    $data = $this->getJson(Desk::APP.'/projects')->assertOk();
    expect(collect($data->json('data.data'))->pluck('name')->sort()->values()->all())->toBe(array_map(fn (string $name): string => $name.' residence', $linked));
    foreach (['Alpha', 'Beta'] as $name) {
        expect($data->getContent())->not->toContain($studio['cases'][$name]['quote']->number)->not->toContain($studio['cases'][$name]['boq']['scope']);
    }
})->with([
    'the Owner' => ['owner', ['Alpha', 'Beta']],
    'a Manager' => ['mona', ['Alpha', 'Beta']],
    'the BOQ Lead' => ['bela', ['Alpha', 'Beta']],
    'a Viewer' => ['vera', ['Alpha', 'Beta']],
    'the BOQ Maker of Alpha' => ['esha', ['Alpha']],
    'the BOQ Maker of Beta' => ['ekta', ['Beta']],
]);

// ---------------------------------------------------------------------------------------------------------------
// 4. AI assistant
// ---------------------------------------------------------------------------------------------------------------

test('the AI assistant is told only about the BOQs and quotations the member may read', function (string $who) {
    $studio = scopeStudio($this);
    scopeAssistant($this, $studio, $sent);
    Desk::as($this, $studio, $who);
    $told = scopeAsked($this, $sent);
    $reads = SCOPE_READS[$who];

    expect($told['counts']['active_boqs'])->toBe(count($reads))
        ->and($told['counts']['saved_quotations'])->toBe(count($reads))
        ->and(collect($told['recent_quotations'])->pluck('number')->sort()->values()->all())
        ->toBe(collect($reads)->map(fn (string $name) => $studio['cases'][$name]['quote']->number)->sort()->values()->all());
    foreach (SCOPE_LEADS as $name) {
        $mentioned = str_contains($sent, $name.' Scopecase') || str_contains($sent, $studio['cases'][$name]['quote']->number);
        expect($mentioned)->toBe(in_array($name, $reads, true));
    }
})->with(array_keys(SCOPE_READS));

test('the AI assistant reads the open quotation or BOQ only for a member who may open that page', function (string $who, string $page) {
    $studio = scopeStudio($this);
    scopeAssistant($this, $studio, $sent);
    Desk::as($this, $studio, $who);

    foreach ($studio['cases'] as $name => $case) {
        $told = scopeAsked($this, $sent, $page === 'quotation' ? '/quotations/'.$case['quote']->public_id : '/boqs/'.$case['boq']['scope']);
        if (in_array($name, SCOPE_READS[$who], true)) {
            expect($told['focused_record']['type'])->toBe($page === 'quotation' ? 'quotation' : 'boq_workspace');
            $page === 'quotation'
                ? expect($told['focused_record']['number'])->toBe($case['quote']->number)
                : expect($told['focused_record']['boq_name'])->toBe($name.' Scopecase BOQ');
        } else {
            expect($told)->not->toHaveKey('focused_record')
                ->and($sent)->not->toContain($name.' Scopecase')->not->toContain($case['quote']->number);
        }
    }
})->with(array_keys(SCOPE_READS))->with(['quotation', 'BOQ']);

test('the approved value the AI assistant quotes counts only the quotations the member may read', function (string $who, string $value) {
    $studio = scopeStudio($this);
    foreach (['Alpha', 'Beta'] as $name) {
        Desk::setQuote($studio, $studio['cases'][$name]['quote'], 'accepted');
    }
    scopeAssistant($this, $studio, $sent);
    Desk::as($this, $studio, $who);

    expect(scopeAsked($this, $sent)['approved_quotations_value_inr'])->toBe($value);
})->with([
    'the Owner: Alpha and Beta' => ['owner', '₹4,130.00'],
    'the BOQ Lead: Alpha and Beta' => ['bela', '₹4,130.00'],
    'the BOQ Maker of Alpha' => ['esha', '₹1,180.00'],
    'the BOQ Maker of Beta' => ['ekta', '₹2,950.00'],
]);

test('the AI assistant tells a member without a BOQ seat nothing about BOQs or quotations', function (string $who) {
    $studio = scopeStudio($this);
    scopeAssistant($this, $studio, $sent);
    Desk::as($this, $studio, $who);

    foreach ([null, '/quotations/'.$studio['cases']['Alpha']['quote']->public_id, '/boqs/'.$studio['cases']['Alpha']['boq']['scope']] as $path) {
        $told = scopeAsked($this, $sent, $path);
        expect($told)->not->toHaveKey('recent_quotations')->not->toHaveKey('approved_quotations_value_inr')->not->toHaveKey('focused_record')
            ->and($told['counts'])->not->toHaveKey('active_boqs')->not->toHaveKey('saved_quotations');
        foreach ($studio['cases'] as $case) {
            expect($sent)->not->toContain($case['quote']->number);
        }
    }
})->with(['vera', 'sara', 'sohan', 'vik', 'lila']);
