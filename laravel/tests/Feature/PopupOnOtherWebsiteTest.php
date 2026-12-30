<?php

// The popup form (popup.js) on a studio's own website.
//  1. Only a website on the form's list of allowed websites may send through the popup; the form's own host always may.
//  2. A website that is not on the list gets 403 without CORS headers, so its browser hides the answer from the script:
//     the popup must then offer the hosted form (new tab + a link), never a bare "Failed to fetch".
//  3. Nothing a refused website sends becomes a lead.
// Every rule is checked with several cases; the expected result of each case is written out in its dataset.

use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class);

const POPUP_FORMS = 'http://forms.atelier.test';

/**
 * A studio with one published enquiry form and its list of allowed websites.
 *
 * @param  list<string>  $origins
 * @return array{tenant: int, form: string}
 */
function popupStudio(TestCase $test, array $origins): array
{
    $fixture = (fn () => $this->integrationFixture())->call($test);
    $tenant = (int) $fixture['tenant']->id;
    $test->withoutMiddleware(ThrottleRequests::class);
    Http::preventStrayRequests();
    app(TenantContext::class)->set($tenant);
    $form = app(LeadForms::class)->publish([
        'kind' => 'lead', 'title' => 'Kitchen enquiry', 'origins' => $origins, 'theme' => 'orange',
        'fields' => app(LeadFormSchema::class)->fields('City | text'),
    ]);
    app(TenantContext::class)->clear();

    return ['tenant' => $tenant, 'form' => $form->public_id];
}

dataset('websites', [
    // case => [the form's list, the website that asks, may it send?]
    'a website on the list' => [['https://studio.example.com'], 'https://studio.example.com', true],
    'the second website on the list' => [['https://studio.example.com', 'https://www.studio.example.com'], 'https://www.studio.example.com', true],
    'the form\'s own host, list empty' => [[], POPUP_FORMS, true],
    'the form\'s own host, list filled' => [['https://studio.example.com'], POPUP_FORMS, true],
    'a website that is not on the list' => [['https://studio.example.com'], 'https://other.example.com', false],
    'any website while the list is empty' => [[], 'https://studio.example.com', false],
    'the listed name over http' => [['https://studio.example.com'], 'http://studio.example.com', false],
    'the listed name with another port' => [['https://studio.example.com'], 'https://studio.example.com:8443', false],
    'a sub-domain of a listed website' => [['https://studio.example.com'], 'https://shop.studio.example.com', false],
]);

it('answers the browser\'s preflight only for an allowed website', function (array $list, string $website, bool $allowed) {
    $studio = popupStudio($this, $list);

    $answer = $this->call('OPTIONS', POPUP_FORMS.'/widget/'.$studio['form'], server: [
        'HTTP_ORIGIN' => $website, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST', 'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type,accept',
    ]);

    $answer->assertStatus($allowed ? 204 : 403);
    expect($answer->headers->get('Access-Control-Allow-Origin'))->toBe($allowed ? $website : null);
})->with('websites');

it('takes the popup\'s enquiry only from an allowed website', function (array $list, string $website, bool $allowed) {
    $studio = popupStudio($this, $list);

    $answer = $this->withHeaders(['Origin' => $website])->postJson(POPUP_FORMS.'/widget/'.$studio['form'], [
        'name' => 'Meera Shah', 'phone' => '+919811100001', 'consent' => '1', 'request_key' => (string) Str::uuid(),
        'page_url' => $website.'/kitchens', 'answers' => ['field_1' => 'Jaipur'],
    ]);

    $answer->assertStatus($allowed ? 201 : 403);
    // Without this header the browser hides the answer from the popup script, which is why the popup has its own way out.
    expect($answer->headers->get('Access-Control-Allow-Origin'))->toBe($allowed ? $website : null)
        ->and(DB::table('leads')->where('tenant_id', $studio['tenant'])->count())->toBe($allowed ? 1 : 0);
})->with('websites');

it('offers the hosted form when the popup cannot send from the page', function (string $part) {
    $studio = popupStudio($this, []);

    $script = $this->get(POPUP_FORMS.'/widget/'.$studio['form'].'/popup.js')->assertOk()->getContent();

    expect($script)->toContain($part)->not->toContain("window.open(cfg.hostedUrl, '_blank', 'noopener');\n                    close();");
})->with([
    'a refusal the script can read (403)' => ["if (res.status === 403) {\n                    offerHosted();"],
    'a refusal the browser hides (failed fetch)' => ["if (err instanceof TypeError) {\n                    offerHosted();"],
    'the new tab' => ["window.open(link, '_blank', 'noopener');"],
    'the link that stays in the popup' => ["a.textContent = 'Open the enquiry form';"],
    'the page the visitor came from' => ["hosted.searchParams.set('page_url', window.location.href.slice(0, 1200));"],
    'the message' => ["alertEl.textContent = 'Your enquiry could not be sent from this page. ';"],
]);

// ── What the popup script really sends ──────────────────────────────────────────────────────────────────────────────
//  4. The script keeps its saved attribution in the browser with an expiry date of its own ("_exp", a number). That
//     bookkeeping must never get an enquiry refused ("The attribution._exp field must be a string."), and is not saved.

dataset('popup attributions', [
    // case => [attribution as sent, HTTP status, leads created, text the lead's intake must hold]
    'only the store\'s expiry date' => [['_exp' => 1806211200000], 201, 1, null],
    'expiry date with ad parameters' => [['_exp' => 1806211200000, 'utm_source' => 'google', 'utm_medium' => 'cpc', 'gclid' => 'CjwKCAjw-abc123'], 201, 1, 'CjwKCAjw-abc123'],
    'expiry date with landing page and referrer' => [['_exp' => 1806211200000, 'landing_page' => 'https://studio.example.com/kitchens?utm_source=google', 'referrer' => 'https://www.google.com/'], 201, 1, 'studio.example.com'],
    'expiry date sent as text' => [['_exp' => '1806211200000', 'utm_campaign' => 'diwali'], 201, 1, 'diwali'],
    'another bookkeeping key' => [['_exp' => 1806211200000, '_seen' => 3, 'fbclid' => 'IwAR0abc'], 201, 1, 'IwAR0abc'],
    'no attribution at all' => [null, 201, 1, null],
    'an empty attribution' => [[], 201, 1, null],
    'a real parameter that is not text' => [['_exp' => 1806211200000, 'utm_source' => ['google']], 422, 0, null],
]);

it('takes an enquiry as the popup script sends it', function (?array $attribution, int $status, int $leads, ?string $kept) {
    $studio = popupStudio($this, ['https://studio.example.com']);

    $this->withHeaders(['Origin' => 'https://studio.example.com'])->postJson(POPUP_FORMS.'/widget/'.$studio['form'], array_filter([
        'name' => 'Meera Shah', 'phone' => '98111 00001', 'email' => null, 'consent' => '1', 'request_key' => (string) Str::uuid(),
        '_rendered_at' => now()->timestamp - 30, 'page_url' => 'https://studio.example.com/kitchens', 'page_title' => 'Kitchens',
        'landing_page' => 'https://studio.example.com/kitchens', 'referrer' => '', 'attribution' => $attribution, 'answers' => ['field_1' => 'Jaipur'],
    ], static fn (mixed $value): bool => $value !== null))->assertStatus($status);

    $saved = DB::table('leads')->where('tenant_id', $studio['tenant'])->get();
    expect($saved)->toHaveCount($leads);
    if ($leads === 1) {
        expect((string) $saved[0]->intake)->not->toContain('_exp')->not->toContain('1806211200000');
        if ($kept !== null) {
            expect((string) $saved[0]->intake)->toContain($kept);
        }
    }
})->with('popup attributions');

it('does not send the browser store\'s expiry date with an enquiry', function (string $part) {
    $studio = popupStudio($this, []);

    expect($this->get(POPUP_FORMS.'/widget/'.$studio['form'].'/popup.js')->assertOk()->getContent())
        ->toContain($part)->not->toContain('attribution: pageAttr,');
})->with([
    'the copy without it' => ['delete sentAttr._exp;'],
    'what is sent' => ['attribution: sentAttr,'],
]);
