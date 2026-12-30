<?php

use App\Domain\Integrations\ConversionOutbox;
use App\Domain\Integrations\MetaAutoSync;
use App\Domain\Integrations\MetaChecklist;
use App\Domain\Platform\Actions\CronHealth;
use App\Domain\Tenancy\TenantContext;
use App\Support\QueuePump;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\EntitlementFixture;
use Tests\Support\FakeMeta;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** Telling Meta which leads moved forward (Conversions API): what is sent, when, and what happens when it goes wrong. */
beforeEach(function () {
    $this->company = $this->integrationFixture();
    $this->tenant = (int) $this->company['tenant']->id;
    DB::table('plan_versions')->where('id', $this->company['plan']->latest_version_id)->update(['conversion_api' => true]);
    $this->meta = (new FakeMeta)->form('101');
    $this->withCredentials();
    $this->signIntoPanel($this->company['user']);
});

function capiSave(object $test, array $input = []): TestResponse
{
    $test->get('http://app.atelier.test/integrations/meta_capi')->assertOk();

    return $test->post('http://app.atelier.test/integrations/meta_capi/save', $input + [
        'dataset_id' => '900000000000001', 'access_token' => 'good-token', 'currency' => 'INR', 'lead_scope' => 'provider_only', 'require_consent' => '1',
        'match_keys' => ['lead_id', 'email', 'phone', 'external_id', 'fbc', 'fbp'], 'report_enabled' => '1', 'stage_mappings' => ['Qualified' => 'QualifiedLead', 'Contacted' => 'ContactedLead'],
    ]);
}

function capiRow(object $test): object
{
    return DB::table('integration_connections')->where('tenant_id', $test->tenant)->where('provider', 'meta_capi')->first();
}

/** A lead of a Meta form, fetched the usual way. */
function capiMetaLead(object $test, array $answers = [], array $more = []): object
{
    if (! DB::table('integration_connections')->where('tenant_id', $test->tenant)->where('provider', 'meta_ads')->exists()) {
        $test->meta->connect($test->tenant);
    }
    $test->meta->lead('101', 'Lead '.Str::random(6), $answers, $more);
    $test->travel(1)->minutes();
    MetaAutoSync::fromCron();

    return DB::table('leads')->where('tenant_id', $test->tenant)->orderByDesc('id')->first();
}

function capiMove(object $test, object $lead, string $code = 'qualified'): void
{
    $status = DB::table('lead_statuses')->where('tenant_id', $test->tenant)->where('code', $code)->value('public_id');
    $test->patchJson('http://app.atelier.test/leads/'.$lead->public_id.'/quick-status', ['status' => $status])->assertOk();
    QueuePump::run('integrations', 20);
}

/** @return array<string, string> event name => status */
function capiEvents(object $test): array
{
    return DB::table('integration_conversion_deliveries')->where('tenant_id', $test->tenant)->orderBy('id')->pluck('status', 'destination_action')->all();
}

function capiNote(object $test): string
{
    return (string) DB::table('integration_conversion_deliveries')->where('tenant_id', $test->tenant)->orderByDesc('id')->value('diagnostics');
}

function capiCheck(object $test): array
{
    $list = app(MetaChecklist::class)->for(capiRow($test));

    return ['ready' => $list['ready'], 'headline' => $list['headline'], 'rows' => array_column([...$list['needed'], ...$list['extra']], null, 'name')];
}

// ── What is sent ────────────────────────────────────────────────────────────────────────────────────────────────────

it('tells Meta when a lead of an ad moves forward, once per stage', function () {
    capiSave($this)->assertRedirect();
    $lead = capiMetaLead($this, ['email' => 'Asha@Example.test', 'phone_number' => '098111 00001']);
    foreach (['contacted', 'qualified', 'contacted', 'qualified'] as $stage) {
        capiMove($this, $lead, $stage);
    }
    $this->get('http://app.atelier.test/integrations')->assertOk()->assertSee('Last event ');
    expect(capiEvents($this))->toBe(['ContactedLead' => 'sent', 'QualifiedLead' => 'sent'])->and($this->meta->events)->toHaveCount(2)
        ->and($this->meta->asked)->toContain('900000000000001/events');

    $event = $this->meta->events[1]['data'][0];
    expect($event['event_name'])->toBe('QualifiedLead')->and($event['action_source'])->toBe('system_generated')
        ->and($event['event_id'])->toBe($lead->public_id.':QualifiedLead')->and($event['custom_data']['event_source'])->toBe('crm')
        ->and(abs($event['event_time'] - now()->timestamp))->toBeLessThan(60)
        ->and($event['user_data']['lead_id'])->toBe((int) DB::table('integration_webhook_receipts')->where('lead_id', $lead->id)->value('external_event_id'))
        ->and($event['user_data']['em'])->toBe([hash('sha256', 'asha@example.test')])
        ->and($event['user_data']['ph'])->toBe([hash('sha256', '919811100001')])
        ->and($event['user_data']['external_id'])->toBe([hash('sha256', $lead->public_id)]);
    expect(json_encode($this->meta->events))->not->toContain('Asha@')->not->toContain('9811100001'); // Contact details only ever leave as a hash.
});

it('sends right after the change, without a cron job', function () {
    config(['queue.web_pump' => true]);
    capiSave($this);
    $lead = capiMetaLead($this);
    $this->meta->events = [];
    $status = DB::table('lead_statuses')->where('tenant_id', $this->tenant)->where('code', 'qualified')->value('public_id');
    $this->patchJson('http://app.atelier.test/leads/'.$lead->public_id.'/quick-status', ['status' => $status])->assertOk();
    expect($this->meta->events)->toHaveCount(1)->and(capiEvents($this))->toBe(['QualifiedLead' => 'sent']);
});

it('identifies the person the way Meta asks for', function (array $lead, array $settings, array $expected, array $absent) {
    capiSave($this, $settings);
    $payload = app(ConversionOutbox::class)->buildPayload(capiRow($this), json_decode(capiRow($this)->settings, true), (object) ($lead + ['public_id' => 'P', 'created_at' => '2026-12-20 10:00:00']),
        app(ConversionOutbox::class)->resolveLeadProvenance($this->tenant, (object) ($lead + ['id' => 0, 'created_at' => '2026-12-20 10:00:00'])), 'X', 'K', now()->toImmutable(), false);
    $user = $payload['data'][0]['user_data'];
    foreach ($expected as $key => $value) {
        expect($user[$key])->toBe($value, $key);
    }
    expect(array_intersect(array_keys($user), $absent))->toBe([]);
})->with([
    'Indian number without a country code' => [['phone' => '98111-00001'], [], ['ph' => [hash('sha256', '919811100001')]], ['em', 'lead_id', 'fbc']],
    'with a leading zero' => [['phone' => '09811100001'], [], ['ph' => [hash('sha256', '919811100001')]], []],
    'with +91' => [['phone' => '+91 98111 00001'], [], ['ph' => [hash('sha256', '919811100001')]], []],
    'a number from Dubai' => [['phone' => '+971 50 123 4567'], [], ['ph' => [hash('sha256', '971501234567')]], []],
    'a ten digit number of another country' => [['phone' => '5551234567'], ['country' => 'us'], ['ph' => [hash('sha256', '5551234567')]], []],
    'a lead ID with 16 digits' => [['intake' => '{"external_lead_id":"1234567890123456"}'], [], ['lead_id' => 1234567890123456], ['ph']],
    'an ID that is not Meta’s' => [['intake' => '{"external_lead_id":"9990001112"}'], [], [], ['lead_id']],
    'a click with seconds, saved by an older version' => [['intake' => '{"fbc":"fb.1.1766000000.AbC"}'], [], ['fbc' => 'fb.1.1766000000000.AbC'], []],
    'a click with milliseconds' => [['intake' => '{"fbc":"fb.1.1766000000123.AbC"}'], [], ['fbc' => 'fb.1.1766000000123.AbC'], []],
    'only the click ID' => [['intake' => '{"fbclid":"AbC"}'], [], ['fbc' => 'fb.1.1797760800000.AbC'], []],
    'matching by phone switched off' => [['phone' => '9811100001', 'email' => 'a@b.test'], ['match_keys' => ['email']], ['em' => [hash('sha256', 'a@b.test')]], ['ph', 'lead_id', 'external_id']],
]);

it('sends only what the studio allowed', function (array $settings, array $lead, string $status, ?string $why) {
    capiSave($this, $settings);
    $id = $this->postJson('http://app.atelier.test/api/v1/leads', $lead + ['name' => 'Asked', 'phone' => '+919811100001', 'request_key' => (string) Str::uuid()])->assertCreated()->json('data.id');
    capiMove($this, DB::table('leads')->where('public_id', $id)->first());
    expect(capiEvents($this))->toBe(['QualifiedLead' => $status])->and($this->meta->events)->toHaveCount($status === 'sent' ? 1 : 0);
    if ($why !== null) {
        expect(capiNote($this))->toContain($why);
    }
})->with([
    'a Meta lead' => [[], ['source' => 'meta'], 'sent', null],
    'an Instagram lead' => [[], ['source' => 'instagram'], 'sent', null],
    'a walk-in' => [[], ['source' => 'referral', 'intake' => ['contact_permission' => 'recorded']], 'skipped', 'outside Meta ads scope'],
    'a walk-in, all leads allowed' => [['lead_scope' => 'all_leads'], ['source' => 'referral', 'intake' => ['contact_permission' => 'recorded']], 'sent', null],
    'no consent' => [['lead_scope' => 'all_leads'], ['source' => 'referral'], 'skipped', 'consent is unknown'],
    'no consent, not required' => [['lead_scope' => 'all_leads', 'require_consent' => '0'], ['source' => 'referral'], 'sent', null],
    'chosen source' => [['lead_scope' => 'selected_sources', 'selected_sources' => ['referral'], 'require_consent' => '0'], ['source' => 'referral'], 'sent', null],
    'source not chosen' => [['lead_scope' => 'selected_sources', 'selected_sources' => ['referral'], 'require_consent' => '0'], ['source' => 'meta'], 'skipped', 'not selected'],
]);

it('says nothing about a stage without an event, or with a plan that does not include it', function (string $case) {
    capiSave($this);
    $lead = capiMetaLead($this);
    if ($case === 'plan') {
        DB::table('plan_versions')->where('id', $this->company['plan']->latest_version_id)->update(['conversion_api' => false]);
    }
    capiMove($this, $lead, $case === 'plan' ? 'qualified' : 'site_visit_scheduled');
    expect(capiEvents($this))->toBe([])->and($this->meta->events)->toBe([]);
})->with(['stage', 'plan']);

// ── When it goes wrong ──────────────────────────────────────────────────────────────────────────────────────────────

it('keeps events while the token is refused and sends them after a new one', function (int $code, int $http) {
    capiSave($this);
    $lead = capiMetaLead($this);
    $this->meta->broken = ['events' => [$http, FakeMeta::error($code, 'Error validating access token')]];
    capiMove($this, $lead, 'contacted');
    capiMove($this, $lead, 'qualified'); // The second one is not even tried.
    expect(capiEvents($this))->toBe(['ContactedLead' => 'waiting', 'QualifiedLead' => 'waiting'])->and(capiRow($this)->status)->toBe('needs_attention');

    $list = capiCheck($this);
    expect($list['ready'])->toBeFalse()->and($list['rows']['Access token']['state'])->toBe('warn')->and($list['rows']['Events sent']['now'])->toContain('2 waiting');
    $this->get('http://app.atelier.test/integrations/meta_capi')->assertOk()->assertSee('Meta is not told about your leads');

    // Changing anything else does not hide the problem.
    capiSave($this, ['access_token' => '', 'currency' => 'USD']);
    expect(capiRow($this)->status)->toBe('needs_attention')->and(capiCheck($this)['rows']['Access token']['state'])->toBe('warn');

    $this->meta->broken = [];
    capiSave($this, ['access_token' => 'second-token']);
    QueuePump::run('integrations', 20);
    expect(capiRow($this)->status)->toBe('connected')->and(capiEvents($this))->toBe(['ContactedLead' => 'sent', 'QualifiedLead' => 'sent'])->and($this->meta->events)->toHaveCount(2)
        ->and(capiCheck($this)['ready'])->toBeTrue();
})->with(['expired token' => [190, 400], 'no permission for the dataset' => [200, 403], 'dataset not shared' => [10, 400]]);

it('does not send what Meta no longer takes', function (int $days, string $status) {
    capiSave($this);
    $lead = capiMetaLead($this);
    $this->meta->broken = ['events' => [400, FakeMeta::error(190)]];
    capiMove($this, $lead);
    $this->travel($days)->days();
    $this->meta->broken = [];
    DB::table('integration_connections')->where('id', capiRow($this)->id)->update(['status' => 'connected']);
    ConversionOutbox::releaseWaiting((int) capiRow($this)->id);
    QueuePump::run('integrations', 20);
    expect(capiEvents($this))->toBe(['QualifiedLead' => $status])->and($this->meta->events)->toHaveCount($status === 'sent' ? 1 : 0);
    if ($status === 'skipped') {
        expect(capiNote($this))->toContain('last 7 days');
    }
})->with(['after six days' => [6, 'sent'], 'after eight days' => [8, 'skipped']]);

it('keeps the reason of Meta and lets the studio try again', function () {
    capiSave($this);
    $lead = capiMetaLead($this);
    $this->meta->broken = ['events' => [400, FakeMeta::error(100, 'Invalid parameter: event_name')]];
    capiMove($this, $lead);
    expect(capiEvents($this))->toBe(['QualifiedLead' => 'rejected'])->and(capiNote($this))->toContain('Invalid parameter: event_name')->and(capiRow($this)->status)->toBe('connected')
        ->and(capiCheck($this)['rows']['Events sent']['state'])->toBe('warn');

    $this->meta->broken = [];
    $this->post('http://app.atelier.test/integrations/conversions/retry', ['connection_id' => capiRow($this)->public_id])->assertRedirect();
    QueuePump::run('integrations', 20);
    expect(capiEvents($this))->toBe(['QualifiedLead' => 'sent'])->and($this->meta->events)->toHaveCount(1);
});

it('tries again by itself when Meta is busy or away', function (array|string $trouble) {
    capiSave($this);
    $lead = capiMetaLead($this);
    $this->meta->broken = ['events' => $trouble];
    capiMove($this, $lead);
    // It says so, but "rejected" would mean that nobody tries any more.
    expect(capiEvents($this))->toBe(['QualifiedLead' => 'waiting'])->and(capiNote($this))->toContain('It is sent again by itself.')->and(capiRow($this)->status)->toBe('connected');
    $this->meta->broken = [];
    $this->travel(20)->seconds();
    QueuePump::run('integrations', 20);
    expect(capiEvents($this))->toBe(['QualifiedLead' => 'sent'])->and($this->meta->events)->toHaveCount(1);
})->with(['busy' => [[429, FakeMeta::error(80004, 'Too many calls')]], 'broken' => [[503, []]], 'no answer' => ['away']]);

it('sends nothing while reporting is paused, not even later', function () {
    capiSave($this);
    $lead = capiMetaLead($this);
    $this->post('http://app.atelier.test/integrations/meta_capi/'.capiRow($this)->public_id.'/toggle')->assertRedirect();
    expect(capiRow($this)->status)->toBe('paused')->and(capiCheck($this)['rows']['Reporting']['now'])->toBe('Paused.');
    capiMove($this, $lead);
    expect(capiEvents($this))->toBe([]);
    $this->post('http://app.atelier.test/integrations/meta_capi/'.capiRow($this)->public_id.'/toggle')->assertRedirect();
    expect(capiRow($this)->status)->toBe('connected');
});

// ── Setting it up ───────────────────────────────────────────────────────────────────────────────────────────────────

it('does not switch on with a part missing, and says which', function (array $input, string $missing) {
    capiSave($this, $input)->assertRedirect();
    expect(capiRow($this)->status)->toBe('paused');
    $this->post('http://app.atelier.test/integrations/meta_capi/'.capiRow($this)->public_id.'/toggle')->assertRedirect();
    $this->get('http://app.atelier.test/integrations/meta_capi')->assertOk()->assertSee('Save '.$missing.' first.');
    expect(capiRow($this)->status)->toBe('paused');
})->with([
    'no token' => [['access_token' => ''], 'an access token'],
    'no stage' => [['stage_mappings' => ['Qualified' => '']], 'at least one stage'],
]);

it('tests the connection without inventing a lead at Meta', function (string $code, array $broken, string $status, string $says, int $sent) {
    capiSave($this, ['test_event_code' => $code]);
    $this->meta->broken = $broken;
    $this->post('http://app.atelier.test/integrations/meta_capi/'.capiRow($this)->public_id.'/test')->assertRedirect();
    $test = DB::table('integration_conversion_deliveries')->where('tenant_id', $this->tenant)->sole();
    expect($test->status)->toBe($status)->and($test->diagnostics)->toContain($says)->and((bool) $test->is_test)->toBeTrue()->and($this->meta->events)->toHaveCount($sent);
    if ($sent === 1) {
        expect($this->meta->events[0]['test_event_code'])->toBe($code);
    }
})->with([
    'with the test code' => ['TEST123', [], 'validated', 'Meta accepted 1 event(s) (Test Events)', 1],
    'without the test code' => ['', [], 'validated', 'Checked without sending', 0],
    'token refused' => ['TEST123', ['events' => [400, FakeMeta::error(190, 'Session has expired')]], 'rejected', 'token', 0],
    'token refused, without the code' => ['', ['900000000000001' => [400, FakeMeta::error(190, 'Session has expired')]], 'rejected', 'token', 0],
]);

it('never puts the test code on a real event', function () {
    capiSave($this, ['test_event_code' => 'TEST123']);
    capiMove($this, capiMetaLead($this));
    expect($this->meta->events)->toHaveCount(1)->and($this->meta->events[0])->not->toHaveKey('test_event_code');
});

it('repairs the connection when a test works again', function () {
    capiSave($this, ['test_event_code' => 'TEST123']);
    $lead = capiMetaLead($this);
    $this->meta->broken = ['events' => [400, FakeMeta::error(190)]];
    capiMove($this, $lead);
    expect(capiRow($this)->status)->toBe('needs_attention');
    $this->meta->broken = []; // Repaired in Meta, for example the system user got the dataset back.
    $this->post('http://app.atelier.test/integrations/meta_capi/'.capiRow($this)->public_id.'/test')->assertRedirect();
    QueuePump::run('integrations', 20);
    expect(capiRow($this)->status)->toBe('connected')->and(capiEvents($this)['QualifiedLead'])->toBe('sent');
});

it('stays paused after a failed and a good test', function () {
    capiSave($this, ['test_event_code' => 'TEST123', 'report_enabled' => '0']);
    foreach ([['events' => [400, FakeMeta::error(190)]], []] as $broken) {
        $this->meta->broken = $broken;
        $this->post('http://app.atelier.test/integrations/meta_capi/'.capiRow($this)->public_id.'/test')->assertRedirect();
        expect(capiRow($this)->status)->toBe('paused')->and(capiCheck($this)['rows']['Access token']['state'])->toBe($broken === [] ? 'ok' : 'warn');
    }
});

it('explains every missing part of the Conversions API', function (Closure $prepare, string $row, string $state, string $now, string $headline) {
    $prepare($this);
    $list = capiCheck($this);
    expect($list['rows'][$row]['state'])->toBe($state)->and($list['rows'][$row]['now'])->toContain($now)->and($list['headline'])->toContain($headline)
        ->and($list['rows'][$row]['without'])->not->toBe('');
    $this->get('http://app.atelier.test/integrations/meta_capi')->assertOk()->assertSee($list['rows'][$row]['now'])->assertSee('Without it:')->assertSee($list['headline']);
})->with([
    'nothing saved' => [fn (object $test) => $test->get('http://app.atelier.test/integrations/meta_capi'), 'Dataset ID', 'todo', 'Not added yet.', 'Meta is not told about your leads: dataset ID'],
    'no token' => [fn (object $test) => capiSave($test, ['access_token' => '']), 'Access token', 'todo', 'Not added yet.', 'access token'],
    'no stage' => [fn (object $test) => capiSave($test, ['stage_mappings' => []]), 'Stages to report', 'todo', 'No stage has an event name.', 'stages to report'],
    'paused' => [fn (object $test) => capiSave($test, ['report_enabled' => '0']), 'Reporting', 'todo', 'Paused.', 'reporting'],
    'all there' => [fn (object $test) => capiSave($test), 'Reporting', 'ok', 'On.', 'Meta hears about every lead that moves forward.'],
    'no test code' => [fn (object $test) => capiSave($test), 'Test event code', 'off', 'Not added.', 'Meta hears'],
    'Lead Ads not connected' => [fn (object $test) => capiSave($test), 'Meta Lead Ads', 'off', 'Not connected.', 'Meta hears'],
    'after an event' => [function (object $test) {
        capiSave($test);
        capiMove($test, capiMetaLead($test));
    }, 'Events sent', 'ok', '1 in the last 30 days', 'Meta hears'],
]);

it('says when the plan does not include it', function () {
    capiSave($this);
    DB::table('plan_versions')->where('id', $this->company['plan']->latest_version_id)->update(['conversion_api' => false]);
    app(TenantContext::class)->clear();
    CronHealth::beat();
    expect(capiCheck($this)['rows']['Your plan']['state'])->toBe('todo')->and(capiCheck($this)['ready'])->toBeFalse();
});

it('keeps the events of two studios apart', function () {
    capiSave($this);
    $lead = capiMetaLead($this);
    $other = $this->integrationFixture();
    $theirs = DB::table('integration_connections')->insertGetId(['public_id' => (string) Str::ulid(), 'tenant_id' => $other['tenant']->id, 'provider' => 'meta_capi', 'name' => 'Other', 'status' => 'connected',
        'external_account_id' => '911', 'settings' => json_encode(['stage_mappings' => ['Qualified' => 'QualifiedLead']]), 'created_at' => now(), 'updated_at' => now()]);
    capiMove($this, $lead);
    expect(DB::table('integration_conversion_deliveries')->where('connection_id', $theirs)->count())->toBe(0)->and(implode(' ', $this->meta->asked))->not->toContain('911');
    $public = DB::table('integration_connections')->where('id', $theirs)->value('public_id');
    $this->post('http://app.atelier.test/integrations/meta_capi/'.$public.'/toggle')->assertNotFound();
    $this->post('http://app.atelier.test/integrations/meta_capi/'.$public.'/test')->assertNotFound();
});
