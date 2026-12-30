<?php

test('F05 context API returns 401 without an authenticated workspace session', function () {
    $this->getJson('http://app.atelier.test/api/v1/context')->assertUnauthorized()->assertJson(['message' => 'Authentication required.']);
});

test('F04 public and platform hosts do not expose workspace context', function () {
    $this->getJson('http://forms.atelier.test/api/v1/context')->assertNotFound();
    $this->getJson('http://admin.atelier.test/api/v1/context')->assertNotFound();
});

test('panel API responses do not grant cross-origin access', function (string $url) {
    $origin = ['Origin' => 'https://other.example.test'];
    $this->getJson($url, $origin)->assertUnauthorized()->assertHeaderMissing('Access-Control-Allow-Origin');
    $this->call('OPTIONS', $url, server: [
        'HTTP_ORIGIN' => $origin['Origin'],
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
    ])->assertHeaderMissing('Access-Control-Allow-Origin');
})->with([
    'platform dashboard' => 'http://admin.atelier.test/api/v1/platform/dashboard',
    'workspace context' => 'http://app.atelier.test/api/v1/context',
]);
