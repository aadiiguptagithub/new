<?php

// The "should be fixed" faults of the test of 29 December 2026, part 4: leads of Meta and Google that must not get lost.

use App\Domain\Crm\LeadDirectory;
use App\Domain\Integrations\IntegrationCredentialVault;
use App\Domain\Integrations\Jobs\DeliverConversionEventJob;
use App\Domain\Integrations\MetaAutoSync;
use App\Domain\Integrations\MetaChecklist;
use App\Domain\Tenancy\TenantContext;
use App\Support\ChannelAlerts;
use App\Support\QueuePump;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\FakeMeta;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

beforeEach(function () {
    $this->company = $this->integrationFixture();
    $this->tenant = (int) $this->company['tenant']->id;
    DB::table('plan_versions')->where('id', $this->company['plan']->latest_version_id)->update(['conversion_api' => true]);
    $this->meta = (new FakeMeta)->form('101');
    $this->withCredentials();
    $this->signIntoPanel($this->company['user']);
});

function metafixReports(object $test, array $stages, bool $consent = false): void
{
    $test->get('http://app.atelier.test/integrations/meta_capi')->assertOk();
    $test->post('http://app.atelier.test/integrations/meta_capi/save', [
        'dataset_id' => '900000000000001', 'access_token' => 'good-token', 'currency' => 'INR', 'lead_scope' => 'provider_only', 'require_consent' => $consent ? '1' : '0',
        'match_keys' => ['lead_id', 'email', 'phone', 'external_id'], 'report_enabled' => '1', 'stage_mappings' => $stages,
    ])->assertRedirect();
}

function metafixDeliveries(object $test): array
{
    return DB::table('integration_conversion_deliveries')->where('tenant_id', $test->tenant)->orderBy('id')->pluck('status', 'destination_action')->all();
}

function metafixFetch(object $test, array $answers = [], array $more = []): void
{
    if (! DB::table('integration_connections')->where('tenant_id', $test->tenant)->where('provider', 'meta_ads')->exists()) {
        $test->meta->connect($test->tenant);
    }
    $test->meta->lead('101', 'Lead '.Str::random(6), $answers, $more);
    $test->travel(1)->minutes();
    MetaAutoSync::fromCron();
    QueuePump::run('integrations', 20);
}

function metafixReceipt(object $test, array $fields): void
{
    $connection = DB::table('integration_connections')->where('tenant_id', $test->tenant)->value('id') ?? $test->meta->connect($test->tenant)->id;
    DB::table('integration_webhook_receipts')->insert($fields + ['public_id' => (string) Str::ulid(), 'tenant_id' => $test->tenant, 'connection_id' => $connection, 'provider' => 'meta_ads',
        'external_event_id' => (string) random_int(10 ** 14, 10 ** 15), 'payload_fingerprint' => hash('sha256', Str::random()), 'received_at' => now()]);
}

// ---------------------------------------------------------------------------------------------------------------------
// The stage "New" is reported too

test('a lead of an ad is reported as new when the studio reports that stage', function (array $stages, array $expected) {
    metafixReports($this, $stages);
    metafixFetch($this);
    expect(DB::table('leads')->where('tenant_id', $this->tenant)->count())->toBe(1)
        ->and(metafixDeliveries($this))->toBe($expected);
})->with([
    'New is reported' => [['New' => 'NewLead'], ['NewLead' => 'sent']],
    'only a later stage is reported' => [['Qualified' => 'QualifiedLead'], []],
    'nothing is reported' => [[], []],
]);

test('a form Meta would refuse as too old is not reported at all', function (int $daysAgo, int $rows) {
    metafixReports($this, ['New' => 'NewLead']);
    app(TenantContext::class)->set($this->tenant);
    app(LeadDirectory::class)->record(['name' => 'Old form', 'phone' => '+919812312312', 'source' => 'meta_ads'], 'test:'.Str::uuid(), null, submittedAt: now()->subDays($daysAgo)->toImmutable());
    expect(DB::table('integration_conversion_deliveries')->where('tenant_id', $this->tenant)->count())->toBe($rows);
})->with(['of today' => [0, 1], 'five days old' => [5, 1], 'seven days old' => [7, 0], 'a month old' => [30, 0]]);

test('a lead typed in by hand is not reported to Meta', function () {
    metafixReports($this, ['New' => 'NewLead']);
    $this->postJson('http://app.atelier.test/leads', ['name' => 'By hand', 'phone' => '+919812312312', 'source' => 'manual', 'request_key' => (string) Str::uuid()])->assertSuccessful();
    QueuePump::run('integrations', 20);
    // It is listed as left out, with the reason, and nothing leaves the server.
    expect(metafixDeliveries($this))->toBe(['NewLead' => 'skipped'])->and($this->meta->events)->toBe([]);
});

test('a fault while reporting never costs the lead', function () {
    metafixReports($this, ['New' => 'NewLead']);
    DB::beforeExecuting(function (string $sql): void {
        throw_if(str_contains($sql, 'insert into `integration_conversion_deliveries`') || str_contains($sql, 'insert ignore into `integration_conversion_deliveries`'), new RuntimeException('Broken report'));
    });
    metafixFetch($this);
    expect(metafixDeliveries($this))->toBe([])->and(DB::table('leads')->where('tenant_id', $this->tenant)->count())->toBe(1);
});

// ---------------------------------------------------------------------------------------------------------------------
// Meta away: how long it is tried

test('an event is tried for some days, then it says that it was given up', function (int $try, string $status) {
    metafixReports($this, ['New' => 'NewLead']);
    $this->meta->broken = ['events' => [503, []]];
    metafixFetch($this);
    $delivery = DB::table('integration_conversion_deliveries')->where('tenant_id', $this->tenant)->first();
    expect($delivery->status)->toBe('waiting');
    $job = new DeliverConversionEventJob($this->tenant, (string) $delivery->public_id);
    expect($job->tries)->toBe(10)->and(array_sum($job->backoff()))->toBeGreaterThan(86400)->toBeLessThan(86400 * 7);
    if ($try === $job->tries) {
        $job->failed(new RuntimeException('Meta did not answer.'));
    }
    expect(DB::table('integration_conversion_deliveries')->where('id', $delivery->id)->value('status'))->toBe($status);
})->with(['in between' => [3, 'waiting'], 'the last try' => [10, 'rejected']]);

// ---------------------------------------------------------------------------------------------------------------------
// A plan without the integration

test('a plan without Meta keeps the leads at Meta and fetches them after an upgrade', function () {
    $row = $this->meta->connect($this->tenant);
    $secret = app(IntegrationCredentialVault::class)->decrypt($row->credentials_encrypted)['app_secret'] ?? null;
    if ($secret === null) {
        $secret = 'fixture-app-secret';
        $vault = app(IntegrationCredentialVault::class);
        DB::table('integration_connections')->where('id', $row->id)->update(['credentials_encrypted' => $vault->mergeAndEncrypt($vault->decrypt($row->credentials_encrypted), ['app_secret' => $secret])]);
    }
    $version = DB::table('plan_versions')->where('id', $this->company['plan']->latest_version_id);
    $version->update(['meta_integration' => false]);
    $body = json_encode(['object' => 'page', 'entry' => [['id' => '1', 'changes' => [['field' => 'leadgen', 'value' => ['leadgen_id' => '555', 'page_id' => '1', 'form_id' => '101']]]]]]);
    $this->call('POST', 'http://forms.atelier.test/webhooks/lead-intake/meta/'.$row->public_id, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret)], content: $body)
        ->assertOk()->assertJsonPath('reason', 'not_in_plan');
    metafixFetch($this);
    expect(DB::table('leads')->where('tenant_id', $this->tenant)->count())->toBe(0);

    $version->update(['meta_integration' => true]);
    $this->travel(10)->minutes();
    MetaAutoSync::fromCron();
    QueuePump::run('integrations', 20);
    expect(DB::table('leads')->where('tenant_id', $this->tenant)->count())->toBe(1);
});

// ---------------------------------------------------------------------------------------------------------------------
// A lead without phone and email

test('a form without phone and email is told in the bell', function (array $fields, string $role, bool $told) {
    metafixReceipt($this, $fields + ['status' => 'failed', 'is_test' => false]);
    $membership = DB::table('memberships')->where('tenant_id', $this->tenant)->where('user_id', $this->company['user']->id)->first(['id', 'id as membership_id', 'tenant_id', 'role', 'status', 'user_id']);
    $membership->role = $role;
    $bell = app(ChannelAlerts::class)->for($membership, $this->company['user']->id);
    expect(array_column($bell, 'tag'))->toBe($told ? ['Lead without contact'] : []);
    if ($told) {
        $this->get($bell[0]['href'])->assertOk();
    }
})->with([
    'an ad lead without contact' => [[], 'owner', true],
    'seen by a Manager' => [[], 'manager', false],
    'seen by Sales' => [[], 'sales', false],
    'a test of Meta' => [['is_test' => true], 'owner', false],
    'a lead that was made' => [['status' => 'processed'], 'owner', false],
    'two weeks ago' => [['received_at' => now()->subDays(14)], 'owner', false],
]);

// ---------------------------------------------------------------------------------------------------------------------
// Another APP_KEY

test('access sealed with another key is named on the Meta page and works again with the old key', function () {
    $row = $this->meta->connect($this->tenant);
    $foreign = (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('{"access_token":"good-token"}');
    DB::table('integration_connections')->where('id', $row->id)->update(['credentials_encrypted' => $foreign]);
    metafixFetch($this);
    $now = fn (): object => DB::table('integration_connections')->where('id', $row->id)->first();
    expect($now()->status)->toBe('needs_attention')->and($now()->last_check_message)->toBe(IntegrationCredentialVault::UNREADABLE);
    $list = app(MetaChecklist::class)->for($now());
    expect($list['ready'])->toBeFalse()->and($list['needed'][0]['now'])->toBe(IntegrationCredentialVault::UNREADABLE);
    $this->get('http://app.atelier.test/integrations/meta_ads')->assertOk()->assertSee('APP_PREVIOUS_KEYS');

    DB::table('integration_connections')->where('id', $row->id)->update(['credentials_encrypted' => $row->credentials_encrypted]);
    $this->travel(2)->hours();
    MetaAutoSync::fromCron();
    QueuePump::run('integrations', 20);
    expect($now()->status)->toBe('connected')->and(DB::table('leads')->where('tenant_id', $this->tenant)->count())->toBe(1);
});

test('only what another key sealed counts as unreadable', function (?string $sealed, bool $unreadable) {
    $sealed = match ($sealed) {
        'own' => app(IntegrationCredentialVault::class)->mergeAndEncrypt([], ['access_token' => 'x']),
        'foreign' => (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('{}'),
        default => $sealed,
    };
    expect(app(IntegrationCredentialVault::class)->unreadable($sealed))->toBe($unreadable);
})->with([[null, false], ['', false], ['own', false], ['foreign', true], ['rubbish', true]]);
