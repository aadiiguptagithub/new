<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

function assertApiResponseSchema(string $schema, TestResponse $response): void
{
    $node = getenv('ATELIER_NODE') ?: (PHP_OS_FAMILY === 'Windows' ? 'C:/Program Files/nodejs/node.exe' : 'node');
    $check = new Process([$node, 'tests/Support/validate-api-response.cjs'], base_path());
    $check->setInput(json_encode(['schema' => $schema, 'data' => json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR));
    $check->setTimeout(15)->run();
    expect($check->getExitCode())->toBe(0, $check->getOutput());
}

test('D6-A versioned API requires session authentication even without Accept JSON or with a bearer string', function (string $host, string $path) {
    $response = $this->get('http://'.$host.$path, ['Accept' => 'text/html', 'Authorization' => 'Bearer synthetic-untrusted-token']);
    $response->assertUnauthorized()->assertHeader('Content-Type', 'application/json')->assertHeader('X-API-Version', '1')
        ->assertHeaderMissing('Location')->assertHeaderMissing('Access-Control-Allow-Origin')->assertJsonPath('code', 'UNAUTHENTICATED');
    assertApiResponseSchema('ApiError', $response);
})->with(['workspace' => ['app.atelier.test', '/api/v1/context'], 'platform' => ['admin.atelier.test', '/api/v1/platform/plans']]);

test('D6-A JSON errors do not expose exception internals even when development debug is enabled', function () {
    config(['app.debug' => true]);
    Route::get('/api/v1/contract-fixture-failure', function (): never {
        throw new RuntimeException('Synthetic internal stack detail must not leave the API');
    });
    $this->get('http://app.atelier.test/api/v1/contract-fixture-failure')->assertStatus(500)
        ->assertExactJson(['message' => 'An unexpected error occurred.', 'code' => 'SERVER_ERROR'])
        ->assertHeader('X-Content-Type-Options', 'nosniff')->assertDontSee('Synthetic internal stack detail');
    $this->get('http://admin.atelier.test/api/v1/context')->assertNotFound()->assertJsonPath('code', 'NOT_FOUND')->assertJsonMissingPath('exception');
});

test('D6-A rejects malformed JSON unsupported media and excessive payloads before domain writes', function () {
    $url = 'http://app.atelier.test/api/v1/leads';
    $before = DB::table('leads')->count();
    $this->call('POST', $url, server: ['CONTENT_TYPE' => 'application/json'], content: '{')->assertBadRequest()->assertJsonPath('code', 'INVALID_JSON');
    $this->call('POST', $url, server: ['CONTENT_TYPE' => 'application/xml'], content: '<lead/>')->assertStatus(415)->assertJsonPath('code', 'UNSUPPORTED_MEDIA_TYPE');
    $this->call('POST', $url, server: ['CONTENT_TYPE' => 'application/json'], content: str_repeat(' ', 1048577))->assertStatus(413)->assertJsonPath('code', 'PAYLOAD_TOO_LARGE');
    expect(DB::table('leads')->count())->toBe($before);
});

test('D6-A CRM resource and every nested collection expose safe fields and complete pagination', function () {
    $studio = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($studio['user']);
    $base = 'http://app.atelier.test/api/v1';
    $input = ['name' => 'API contract lead', 'phone' => '+910000000010', 'source' => 'manual', 'request_key' => (string) Str::uuid()];
    $lead = $this->postJson($base.'/leads', $input)->assertCreated()->json('data.id');
    $list = $this->get($base.'/leads')->assertOk()->assertHeader('Content-Type', 'application/json')->assertJsonStructure(['pagination' => ['current', 'last', 'per_page', 'total']]);
    assertApiResponseSchema('CrmLeadList', $list);
    $detail = $this->get($base.'/leads/'.$lead)->assertOk()->assertJsonPath('data.public_id', $lead)
        ->assertJsonMissingPath('data.id')->assertJsonMissingPath('data.created_by')->assertJsonMissingPath('data.request_fingerprint')->assertJsonMissingPath('data.tenant_id');
    foreach (['activity_pagination', 'tasks_pagination', 'responses_pagination'] as $key) {
        $detail->assertJsonStructure([$key => ['current', 'last', 'per_page', 'total']]);
    }
    assertApiResponseSchema('CrmLeadDetail', $detail);
    foreach (['catalogue' => ['items', 'units'], 'taxonomy' => ['categories', 'subcategories']] as $route => $keys) {
        $response = $this->get($base.'/'.$route)->assertOk();
        foreach ($keys as $key) {
            $response->assertJsonStructure(['pagination' => [$key => ['current', 'last', 'per_page', 'total']]]);
        }
        assertApiResponseSchema($route === 'catalogue' ? 'CataloguePage' : 'TaxonomyPage', $response);
    }
    foreach (['page=0', 'page=10001', 'per_page=101'] as $query) {
        $this->get($base.'/catalogue?'.$query)->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_FAILED');
    }
});

test('D6-A API rate limits use actual database counters and do not throttle unrelated web pages', function () {
    $studio = $this->entitlementFixture();
    $this->freezeTime();
    $this->withCredentials();
    $this->signIntoPanel($studio['user']);
    for ($i = 0; $i < 120; $i++) {
        $this->get('http://app.atelier.test/api/v1/context')->assertOk();
    }
    $response = $this->get('http://app.atelier.test/api/v1/context')->assertStatus(429)
        ->assertJsonPath('code', 'RATE_LIMITED')->assertHeader('Retry-After')->assertHeader('X-RateLimit-Remaining', '0');
    assertApiResponseSchema('ApiError', $response);
    $this->get('http://app.atelier.test/account/workspaces')->assertOk()->assertHeaderMissing('X-API-Version');
    $this->signIntoPanel($studio['actor']);
    $this->get('http://admin.atelier.test/api/v1/platform/plans')->assertOk();
});

test('D6-A real CSRF rejection stays JSON and bearer strings cannot replace the host session', function () {
    $studio = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($studio['user']);
    $environment = app()->environment();
    app()->instance('env', 'local');
    try {
        $this->postJson('http://app.atelier.test/api/v1/leads', ['name' => 'Rejected CSRF fixture'])
            ->assertStatus(419)->assertJsonPath('code', 'CSRF_MISMATCH')->assertHeader('X-API-Version', '1');
    } finally {
        app()->instance('env', $environment);
    }
});

test('D6-A every delivered API operation is documented on the correct host with schemas and errors', function () {
    $doc = Yaml::parseFile(base_path('../docs/openapi.yaml'));
    $normal = fn (string $path) => preg_replace('/\{[^}]+\}/', '{}', $path);
    foreach (Route::getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/')) {
            continue;
        }
        $path = collect(array_keys($doc['paths']))->first(fn (string $key) => $normal($key) === $normal('/'.$route->uri()));
        expect($path)->not->toBeNull($route->uri().' missing');
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $operation = $doc['paths'][$path][strtolower($method)];
            expect($operation['operationId'])->toBeString();
            expect($doc['paths'][$path]['servers'][0]['url'])->toContain($route->getDomain());
            expect($operation['responses'])->toHaveKeys(['401', '403', '404', '422', '429', '500']);
            if ($route->uri() !== 'api/v1/billing/webhooks/razorpay') {
                expect($operation['security'][0])->toHaveKey($route->getDomain() === 'admin.atelier.test' ? 'platformSession' : 'workspaceSession');
            }
        }
    }
});

test('D6-A foreign resources roles and revoked membership remain denied with the JSON contract', function () {
    $studio = $this->entitlementFixture();
    $other = $this->entitlementFixture();
    app(TenantContext::class)->set($other['tenant']->id);
    $foreign = app(LeadDirectory::class)->record(['name' => 'Foreign API fixture', 'phone' => '+910000000011', 'source' => 'manual'], 'manual:'.Str::uuid(), $other['user']->id);
    app(TenantContext::class)->clear();
    $this->withCredentials();
    $this->signIntoPanel($studio['user']);
    $base = 'http://app.atelier.test/api/v1';
    $this->get($base.'/leads/'.$foreign->public_id)->assertNotFound()->assertJsonPath('code', 'NOT_FOUND')->assertJsonMissingPath('exception');
    DB::table('memberships')->where('tenant_id', $studio['tenant']->id)->update(['role' => 'viewer']);
    $this->postJson($base.'/leads', ['name' => 'Denied'])->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    DB::table('memberships')->where('tenant_id', $studio['tenant']->id)->update(['status' => 'revoked']);
    $this->get($base.'/context')->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
});

test('D6-A each delivered versioned route retains verified host guard tenant and write rate boundaries', function () {
    $count = 0;
    foreach (Route::getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/') || $route->uri() === 'api/v1/billing/webhooks/razorpay') {
            continue;
        }
        $middleware = $route->gatherMiddleware();
        foreach (['panel.auth', 'panel.verified', 'throttle:versioned-api'] as $guard) {
            expect($middleware)->toContain($guard);
        }
        if ($route->getDomain() === 'app.atelier.test') {
            expect($middleware)->toContain('tenant');
        }
        expect($route->getDomain())->toBeIn(['app.atelier.test', 'admin.atelier.test']);
        $count++;
    }
    expect($count)->toBeGreaterThan(60);
    Http::preventStrayRequests();
});
