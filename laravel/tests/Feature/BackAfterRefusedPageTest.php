<?php

// "Back" after a refused page leads to the last page the person saw, never to a picture, style sheet or JSON call.
//  1. A page (document, or the panel's in-place page load) becomes the previous page.
//  2. What a browser loads for a page (image, style, script, font...) and JSON calls never do.
//  3. A mistyped filter in the address therefore returns to the last page with the reason, on every list that refuses one.
// Every rule is checked with several cases.

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const BACK_APP = 'http://app.atelier.test';

beforeEach(function () {
    $this->withCredentials();
    $this->withoutMiddleware(ThrottleRequests::class);
    $this->signIntoPanel($this->entitlementFixture()['user']);
});

dataset('parts of a page', [
    // what the browser asks for => [address, request headers]
    'the favicon, as an image' => ['/brand-asset/favicon', ['Sec-Fetch-Dest' => 'image', 'Accept' => 'image/avif,image/webp,*/*']],
    'the logo, as an image' => ['/brand-asset/logo', ['Sec-Fetch-Dest' => 'image']],
    'the favicon from a browser without Sec-Fetch-Dest' => ['/brand-asset/favicon', ['Accept' => 'image/webp,image/apng,image/*,*/*;q=0.8']],
    'a style sheet' => ['/brand-asset/favicon', ['Sec-Fetch-Dest' => 'style', 'Accept' => 'text/css,*/*;q=0.1']],
    'a script' => ['/brand-asset/favicon', ['Sec-Fetch-Dest' => 'script']],
    'a font' => ['/brand-asset/favicon', ['Sec-Fetch-Dest' => 'font']],
    'the bell feed, as JSON' => ['/notifications/feed', ['Accept' => 'application/json', 'Sec-Fetch-Dest' => 'empty']],
    'a JSON call marked as XHR' => ['/notifications/feed', ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => '*/*']],
]);

it('goes back to the last page after a mistyped filter, whatever the page loaded in between', function (string $part, array $headers) {
    $this->get(BACK_APP.'/leads', ['Sec-Fetch-Dest' => 'document'])->assertOk();
    $this->get(BACK_APP.$part, $headers);

    $this->get(BACK_APP.'/leads?view=zzz', ['Sec-Fetch-Dest' => 'document'])->assertRedirect(BACK_APP.'/leads');
})->with('parts of a page');

dataset('pages', [
    'a document the person opened' => [['Sec-Fetch-Dest' => 'document', 'Accept' => 'text/html,application/xhtml+xml']],
    "the panel's in-place page load" => [['Sec-Fetch-Dest' => 'empty', 'Accept' => 'text/html']],
    'a browser that sends no fetch headers' => [['Accept' => 'text/html,*/*']],
    'no headers at all' => [[]],
]);

it('keeps remembering a real page as the previous page', function (array $headers) {
    $this->get(BACK_APP.'/leads', ['Sec-Fetch-Dest' => 'document'])->assertOk();
    $this->get(BACK_APP.'/follow-ups', $headers)->assertOk();

    $this->get(BACK_APP.'/leads?view=zzz', ['Sec-Fetch-Dest' => 'document'])->assertRedirect(BACK_APP.'/follow-ups');
})->with('pages');

dataset('mistyped addresses', [
    'an unknown leads view' => ['/leads', '/leads?view=zzz'],
    'an unknown lead source' => ['/leads', '/leads?source=nope'],
    'an unknown follow-up due filter' => ['/follow-ups', '/follow-ups?due=zzz'],
    'an unknown follow-up view' => ['/follow-ups', '/follow-ups?view=zzz'],
    'an unknown worked-leads export' => ['/worked-leads', '/worked-leads?export=xls'],
]);

it('returns a mistyped address to the page it belongs to after the favicon was loaded', function (string $page, string $mistyped) {
    $this->get(BACK_APP.$page, ['Sec-Fetch-Dest' => 'document'])->assertOk();
    $this->get(BACK_APP.'/brand-asset/favicon', ['Sec-Fetch-Dest' => 'image']);

    $this->get(BACK_APP.$mistyped, ['Sec-Fetch-Dest' => 'document'])->assertRedirect(BACK_APP.$page);
    $this->get(BACK_APP.$page, ['Sec-Fetch-Dest' => 'document'])->assertOk();
})->with('mistyped addresses');

it('still answers the parts of a page themselves', function () {
    // No favicon was uploaded in this studio: the address answers (found or not found), it never fails.
    expect($this->get(BACK_APP.'/brand-asset/favicon', ['Sec-Fetch-Dest' => 'image'])->getStatusCode())->toBeIn([200, 302, 404]);
    $this->getJson(BACK_APP.'/notifications/feed')->assertOk();
});
