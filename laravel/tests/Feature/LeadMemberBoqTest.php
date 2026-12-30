<?php

// Who works on a BOQ, by seat. The BOQ desk builds; Sales asks for a BOQ and reads the quotations sent
// to its own clients, and does not build, price or send one itself.
//   Sales, Site Visitor, Site Visitor Lead: every BOQ and quotation-building address is closed, own lead or not.
//   BOQ Maker (Estimator): the leads given to them, plus the template and rate library.
//   Owner, Manager, BOQ Lead: every BOQ of the studio.   Viewer: reads every BOQ, changes none.
//   Plan limits count the whole studio, also for a Maker who sees only a part of it.

use App\Domain\Boq\BoqWorkspace;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/**
 * Alpha: Sara's lead, BOQ by Esha, quotation with the client. Beta: Sohan's lead, on the desk with a BOQ
 * the Owner made, given to nobody.
 *
 * @return array<string, mixed>
 */
function memberBoqStudio(TestCase $test): array
{
    [$studio, $alpha, $alphaBoq, $alphaQuote] = Desk::quoted($test, 'sent');
    $beta = Desk::lead($studio, 'Beta Client', 'sohan');
    $betaBoq = Desk::boq($studio, $beta, 'owner');
    $betaQuote = Desk::setQuote($studio, Desk::quote($studio, $betaBoq, 'owner'), 'sent');
    $version = fn (array $boq): string => Desk::inStudio($studio, fn () => app(BoqWorkspace::class)->mutate($studio['owner']->user, $boq['scope'], 'snapshot',
        ['revision' => (int) DB::table('boq_templates')->where('public_id', $boq['scope'])->value('revision'), 'request_key' => (string) Str::uuid()])['version']);

    return ['studio' => $studio,
        'own' => ['lead' => $alpha, 'boq' => $alphaBoq, 'quote' => $alphaQuote, 'version' => $version($alphaBoq)],
        'other' => ['lead' => $beta, 'boq' => $betaBoq, 'quote' => $betaQuote, 'version' => $version($betaBoq)]];
}

/** Every address that builds, prices or sends: [method, path, body]. */
function memberBoqAddress(string $name, array $on): array
{
    $scope = $on['boq']['scope'];
    $lead = $on['lead']->public_id;
    $quote = $on['quote']->public_id;
    $key = ['request_key' => (string) Str::uuid()];
    $revision = (int) DB::table('boq_templates')->where('public_id', $scope)->value('revision');

    return match ($name) {
        'BOQ list' => ['get', '/boqs', []],
        'BOQ page' => ['get', '/boqs/'.$scope, []],
        'BOQ as data' => ['get', '/api/v1/boqs/'.$scope, []],
        'BOQ export' => ['get', '/boqs/'.$scope.'/export.csv', []],
        'BOQs of the lead' => ['get', '/boqs/leads/'.$lead, []],
        'open the lead on the desk' => ['post', '/boqs/open-lead', ['lead' => $lead]],
        'start a BOQ' => ['post', '/leads/'.$lead.'/boq', ['name' => 'Sales BOQ'] + $key],
        'BOQ settings' => ['post', '/api/v1/boqs/'.$scope.'/settings', ['revision' => $revision, 'budget' => '1', 'additional_charge' => '0', 'charge_tax_percent' => '18', 'charge_label' => 'Fee'] + $key],
        'add a room' => ['post', '/api/v1/boq-templates/'.$scope.'/group', ['name' => 'Sneaky room', 'type' => 'room', 'revision' => $revision] + $key],
        'price a line' => ['post', '/api/v1/boqs/'.$scope.'/price-line', ['line' => $on['boq']['line'], 'material_rate' => '1', 'revision' => $revision] + $key],
        'save a BOQ version' => ['post', '/api/v1/boqs/'.$scope.'/snapshot', ['revision' => $revision] + $key],
        'prepare a quotation' => ['post', '/api/v1/boqs/'.$scope.'/prepare-quotation', ['revision' => $revision] + $key],
        'quotation from a version' => ['post', '/api/v1/quotations', ['version' => $on['version']] + $key],
        'archive the BOQ' => ['post', '/api/v1/boq-templates/'.$scope.'/update', ['name' => 'Gone', 'status' => 'archived', 'revision' => $revision] + $key],
        'quotation list' => ['get', '/quotations', []],
        'quotation page of the desk' => ['get', '/quotations/'.$quote, []],
        'quotation PDF' => ['get', '/quotations/'.$quote.'/download.pdf', []],
        'mark as sent' => ['post', '/quotations/'.$quote.'/mark-sent', ['channel' => 'manual'] + $key],
        'share' => ['post', '/quotations/'.$quote.'/share', ['channel' => 'whatsapp', 'include' => 'weblink', 'phone' => '9876543210']],
        'make a web link' => ['post', '/api/v1/quotations/'.$quote.'/delivery/link', ['revision' => (int) $on['quote']->revision] + $key],
        'ask for review' => ['post', '/quotations/'.$quote.'/review/request', ['revision' => (int) $on['quote']->revision] + $key],
        'approve' => ['post', '/quotations/'.$quote.'/review/approve', ['revision' => (int) $on['quote']->revision] + $key],
        'template library' => ['get', '/boq-templates', []],
        'new template' => ['post', '/api/v1/boq-templates', ['name' => 'My template', 'kind' => 'template', 'type' => 'project'] + $key],
        'rate library' => ['get', '/rate-catalogue', []],
        'categories' => ['get', '/taxonomy', []],
    };
}

/** What a refused member must not have changed. */
function memberBoqFootprint(array $studio): array
{
    $tenant = $studio['tenant'];

    return [
        'boqs' => DB::table('boq_templates')->where('tenant_id', $tenant)->orderBy('id')->get(['id', 'revision', 'status', 'budget_minor'])->toJson(),
        'groups' => DB::table('boq_template_groups')->where('tenant_id', $tenant)->count(),
        'versions' => DB::table('boq_workspace_versions')->where('tenant_id', $tenant)->count(),
        'quotations' => DB::table('boq_quotations')->where('tenant_id', $tenant)->orderBy('id')->get(['id', 'revision', 'status', 'review_state'])->toJson(),
        'deliveries' => DB::table('boq_quotation_deliveries')->where('tenant_id', $tenant)->count(),
    ];
}

const MEMBER_BOQ_ADDRESSES = ['BOQ list', 'BOQ page', 'BOQ as data', 'BOQ export', 'BOQs of the lead', 'open the lead on the desk', 'start a BOQ', 'BOQ settings', 'add a room',
    'price a line', 'save a BOQ version', 'prepare a quotation', 'quotation from a version', 'archive the BOQ', 'quotation list', 'quotation page of the desk', 'quotation PDF',
    'mark as sent', 'share', 'make a web link', 'ask for review', 'approve', 'template library', 'new template', 'rate library', 'categories'];

it('keeps a member without a BOQ seat out of every building address', function (string $who, string $whose, string $address): void {
    $world = memberBoqStudio($this);
    $studio = $world['studio'];
    Desk::fakeSending();
    $before = memberBoqFootprint($studio);
    [$method, $path, $body] = memberBoqAddress($address, $world[$whose]);
    Desk::as($this, $studio, $who);

    $this->json($method, Desk::APP.$path, $body)->assertForbidden();

    expect(memberBoqFootprint($studio))->toBe($before);
})->with([
    'Sales' => ['sara'], 'Site Visitor' => ['vik'], 'Site Visitor Lead' => ['lila'],
])->with([
    'own lead' => ['own'], "another member's lead" => ['other'],
])->with(MEMBER_BOQ_ADDRESSES);

it('gives Sales the quotations sent to its own clients to read, and nobody else\'s', function (): void {
    $world = memberBoqStudio($this);
    $studio = $world['studio'];
    Desk::as($this, $studio, 'sara');

    $this->get(Desk::APP.'/leads/'.$world['own']['lead']->url_reference)->assertOk()->assertSee('Quotations sent to the client')->assertSee($world['own']['quote']->number);
    $this->get(Desk::leadQuoteUrl($world['own']['lead'], $world['own']['quote']))->assertOk()->assertSee($world['own']['quote']->number);
    // Sohan's lead and its quotation are not Sara's to open.
    $this->get(Desk::leadQuoteUrl($world['other']['lead'], $world['other']['quote']))->assertForbidden();
    // A quotation address under the wrong lead finds nothing.
    $this->get(Desk::leadQuoteUrl($world['own']['lead'], $world['other']['quote']))->assertNotFound();
});

it('opens the BOQ desk by seat', function (string $who, array $sees, bool $library, bool $builds): void {
    $world = memberBoqStudio($this);
    $studio = $world['studio'];
    Desk::as($this, $studio, $who);

    $list = $this->get(Desk::APP.'/boqs')->assertOk();
    foreach (['own' => 'Alpha Client', 'other' => 'Beta Client'] as $whose => $name) {
        $open = in_array($whose, $sees, true);
        $open ? $list->assertSee($name) : $list->assertDontSee($name);
        $this->get(Desk::APP.'/boqs/'.$world[$whose]['boq']['scope'])->assertStatus($open ? 200 : 404);
        $this->get(Desk::APP.'/boqs/'.$world[$whose]['boq']['scope'].'/export.csv')->assertStatus($open ? 200 : 404);
        $this->get(Desk::APP.'/quotations/'.$world[$whose]['quote']->public_id)->assertStatus($open ? 200 : 404);
        // Adding a room: only a member who builds, and only on a BOQ they may open.
        $revision = (int) DB::table('boq_templates')->where('public_id', $world[$whose]['boq']['scope'])->value('revision');
        $this->postJson(Desk::APP.'/api/v1/boq-templates/'.$world[$whose]['boq']['scope'].'/group', ['name' => 'Balcony', 'type' => 'room', 'revision' => $revision, 'request_key' => (string) Str::uuid()])
            ->assertStatus(! $builds ? 403 : ($open ? 200 : 404));
    }
    $this->get(Desk::APP.'/boq-templates')->assertStatus($library ? 200 : 403);
    $this->get(Desk::APP.'/rate-catalogue')->assertStatus($library ? 200 : 403);
    $this->postJson(Desk::APP.'/api/v1/boq-templates', ['name' => 'Starter rooms', 'kind' => 'template', 'type' => 'project', 'request_key' => (string) Str::uuid()])
        ->assertStatus($builds ? 201 : 403);
})->with([
    'Owner' => ['owner', ['own', 'other'], true, true],
    'Manager' => ['mona', ['own', 'other'], true, true],
    'BOQ Lead' => ['bela', ['own', 'other'], true, true],
    'the Maker of Alpha' => ['esha', ['own'], true, true],
    'a Maker with no lead' => ['ekta', [], true, true],
    'Viewer' => ['vera', ['own', 'other'], true, false],
]);

it('moves a Maker\'s view with the BOQ', function (): void {
    $world = memberBoqStudio($this);
    $studio = $world['studio'];
    $scope = $world['other']['boq']['scope'];
    Desk::as($this, $studio, 'ekta');
    $this->get(Desk::APP.'/boqs/'.$scope)->assertNotFound();

    Desk::give($studio, $world['other']['lead'], 'ekta');
    Desk::as($this, $studio, 'ekta');
    $this->get(Desk::APP.'/boqs')->assertOk()->assertSee('Beta Client')->assertDontSee('Alpha Client');
    $this->get(Desk::APP.'/boqs/'.$scope)->assertOk();

    Desk::give($studio, $world['other']['lead'], 'esha');
    Desk::as($this, $studio, 'ekta');
    $this->get(Desk::APP.'/boqs/'.$scope)->assertNotFound();
    Desk::as($this, $studio, 'esha');
    $this->get(Desk::APP.'/boqs/'.$scope)->assertOk();
});

it('counts the whole studio against the plan for a Maker who sees only a part of it', function (): void {
    [$studio, , $boq, $quote] = Desk::quoted($this, 'sent');
    $beta = Desk::lead($studio, 'Beta Client');
    Desk::give($studio, $beta, 'ekta');
    $betaBoq = Desk::boq($studio, $beta, 'ekta');
    $gamma = Desk::lead($studio, 'Gamma Client');
    Desk::give($studio, $gamma, 'ekta');
    // The studio has used its one quotation and both its BOQs. Ekta sees one BOQ and no quotation.
    Desk::plan($studio, ['quotation_limit' => 1, 'boq_limit' => 2]);
    Desk::as($this, $studio, 'ekta');
    $this->get(Desk::APP.'/quotations')->assertOk()->assertDontSee($quote->number);

    $this->postJson(Desk::APP.'/api/v1/boqs/'.$betaBoq['scope'].'/prepare-quotation', ['revision' => 4, 'request_key' => (string) Str::uuid()])
        ->assertUnprocessable()->assertJsonValidationErrors('version');
    $this->postJson(Desk::APP.'/leads/'.$gamma->public_id.'/boq', ['name' => 'Third BOQ', 'request_key' => (string) Str::uuid()])
        ->assertUnprocessable()->assertJsonValidationErrors('name');

    expect(DB::table('boq_quotations')->where('tenant_id', $studio['tenant'])->count())->toBe(1)
        ->and(DB::table('boq_templates')->where('tenant_id', $studio['tenant'])->where('kind', 'scope')->count())->toBe(2);

    // A new version of the quotation the studio already has is not a second quotation.
    Desk::editBoq($studio, $boq);
    Desk::as($this, $studio, 'esha');
    $next = $this->postJson(Desk::APP.'/api/v1/boqs/'.$boq['scope'].'/prepare-quotation', ['revision' => (int) DB::table('boq_templates')->where('public_id', $boq['scope'])->value('revision'), 'request_key' => (string) Str::uuid()])
        ->assertOk()->json('quotation');
    expect((int) DB::table('boq_quotations')->where('public_id', $next)->value('edition'))->toBe(2);
});
