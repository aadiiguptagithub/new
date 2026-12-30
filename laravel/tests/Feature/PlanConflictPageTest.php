<?php

// A rule that refuses an action (a quotation that is not final, a draft that is not approved, a stale form)
// answers a page request with a readable 409 page.
//  1. In the studio panel that page names the reason and sends the member back to the page they came from.
//     It never points to the SaaS Admin's plans page, which a studio member cannot open.
//  2. The SaaS Admin, which does have a plans page, keeps "Return to plans".
//  3. Scripts and the API keep the JSON answer.
// Every rule is checked with several cases; the expected result of each case is written out in its dataset.

use App\Domain\Crm\ConvertLead;
use App\Domain\Entitlements\Models\Plan;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\PlanCatalogue;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class, PlanCatalogue::class);

/**
 * One refused action of the studio panel: [who, method, path after the quotation URL, body, the reason shown].
 *
 * @return array{0: string, 1: string, 2: string, 3: array<string, mixed>, 4: string}
 */
function refusedStudioAction(string $case, object $quote, object $lead): array
{
    $key = (string) Str::uuid();
    $conversion = ['request_key' => $key, 'revision' => (int) $quote->revision,
        'lead_revision' => (int) DB::table('leads')->where('id', $lead->id)->value('revision'), 'project_name' => 'Confirmed project'];

    return match ($case) {
        'project from a quotation that is not final' => ['bela', 'post', '/conversion', $conversion, ConvertLead::NOT_FINAL],
        'project from the friendly address' => ['mona', 'post', '/convert-to-project', $conversion, ConvertLead::NOT_FINAL],
        'PDF of a draft that is not approved' => ['esha', 'get', '/download.pdf', [], 'This draft is not approved yet. Its PDF opens once the BOQ Lead approves it.'],
        'a yes on a quotation that was never sent' => ['owner', 'post', '/accept', ['request_key' => $key, 'revision' => (int) $quote->revision],
            'Only a quotation that has been sent to the client can be accepted or rejected.'],
        'a stale decision form' => ['owner', 'post', '/accept', ['request_key' => $key, 'revision' => (int) $quote->revision + 7],
            'This quotation changed while you were viewing it. Reload it and record the decision again.'],
        default => throw new InvalidArgumentException('Unknown refused action: '.$case),
    };
}

it('sends a studio member back to their page when a rule refuses the action', function (string $case, ?string $state): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, $state);
    [$who, $method, $path, $body, $reason] = refusedStudioAction($case, $quote, $lead);
    Desk::as($this, $studio, $who);

    $page = $this->from($quote->url)->{$method}($quote->url.$path, $body)->assertStatus(409);

    $page->assertSee($reason)
        ->assertSee('This could not be done')
        ->assertSee('href="'.$quote->url.'"', false)
        ->assertSee('Go back')
        ->assertDontSee('Return to plans')
        ->assertDontSee('Refresh this plan')
        ->assertDontSee('admin.atelier.test');
})->with([
    'project from a quotation that is not final' => ['project from a quotation that is not final', 'sent'],
    'project from the friendly address' => ['project from the friendly address', 'approved'],
    'PDF of a draft that is not approved' => ['PDF of a draft that is not approved', null],
    'a yes on a quotation that was never sent' => ['a yes on a quotation that was never sent', 'approved'],
    'a stale decision form' => ['a stale decision form', 'sent'],
]);

it('goes back to the studio home when the page the member came from is not known', function (): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'sent');
    [$who, $method, $path, $body, $reason] = refusedStudioAction('project from a quotation that is not final', $quote, $lead);
    Desk::as($this, $studio, $who);

    $this->{$method}($quote->url.$path, $body)->assertStatus(409)
        ->assertSee($reason)->assertSee('Go back')->assertSee('href="'.Desk::APP.'"', false)->assertDontSee('admin.atelier.test');
});

it('keeps the JSON answer for scripts and the API', function (string $case, ?string $state): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, $state);
    [$who, $method, $path, $body, $reason] = refusedStudioAction($case, $quote, $lead);
    Desk::as($this, $studio, $who);

    $this->{$method.'Json'}($quote->url.$path, $body)->assertStatus(409)
        ->assertExactJson(['message' => $reason, 'code' => 'PLAN_CONFLICT']);
})->with([
    'project from a quotation that is not final' => ['project from a quotation that is not final', 'sent'],
    'PDF of a draft that is not approved' => ['PDF of a draft that is not approved', null],
    'a yes on a quotation that was never sent' => ['a yes on a quotation that was never sent', 'approved'],
]);

it('keeps the plans page for the SaaS Admin', function (string $method, string $path, array $extra): void {
    $this->planActor();
    $plan = Plan::factory()->create();
    $url = 'http://admin.atelier.test/plans/'.$plan->public_id.$path;

    $this->withCredentials()->from('http://admin.atelier.test/plans/'.$plan->public_id)
        ->{$method}($url, ['request_key' => (string) Str::uuid(), 'revision' => $plan->revision + 99] + $extra)
        ->assertStatus(409)
        ->assertSee('Refresh this plan')
        ->assertSee('Return to plans')
        ->assertSee('href="http://admin.atelier.test/plans"', false)
        ->assertDontSee('This could not be done');
})->with([
    'a stale edit' => ['patch', '', ['name' => 'Stale name']],
    'a stale archive' => ['post', '/archive', []],
]);
