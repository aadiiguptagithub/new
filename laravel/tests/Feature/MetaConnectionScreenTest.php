<?php

use App\Domain\Integrations\IntegrationCredentialVault;
use App\Domain\Integrations\MetaAutoSync;
use App\Domain\Integrations\MetaChecklist;
use App\Domain\Integrations\MetaPages;
use App\Domain\Integrations\MetaSyncState;
use App\Domain\Platform\Actions\CronHealth;
use App\Support\QueuePump;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\EntitlementFixture;
use Tests\Support\FakeMeta;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** The Meta Lead Ads screen: connecting, what it says is missing, its switches, and the setup guide. */
beforeEach(function () {
    config(['queue.web_pump' => true]); // As on a real server.
    $this->company = $this->integrationFixture();
    $this->tenant = (int) $this->company['tenant']->id;
    $this->meta = (new FakeMeta)->form('101')->form('102');
    $this->withCredentials();
    $this->signIntoPanel($this->company['user']);
});

const META_SCREEN = 'http://app.atelier.test/integrations/meta_ads';

function screenRow(object $test): object
{
    return DB::table('integration_connections')->where('tenant_id', $test->tenant)->where('provider', 'meta_ads')->first();
}

/** Presses a button of the screen and lets the work that it starts finish. */
function screenPress(object $test, string $path, array $input = [], string $method = 'post'): TestResponse
{
    $answer = $test->{$method}(META_SCREEN.str_replace('{id}', screenRow($test)->public_id, $path), $input);
    QueuePump::run('integrations', 20);

    return $answer;
}

function screenSave(object $test, string $token = 'good-token', array $more = []): TestResponse
{
    $test->get(META_SCREEN)->assertOk();

    return screenPress($test, '/save', $more + ['save_mode' => 'access_token', 'access_token' => $token]);
}

function screenNames(object $test): array
{
    return DB::table('leads')->where('tenant_id', $test->tenant)->orderBy('name')->pluck('name')->all();
}

function screenList(object $test): array
{
    $list = app(MetaChecklist::class)->for(screenRow($test));

    return ['ready' => $list['ready'], 'headline' => $list['headline'], 'rows' => array_column([...$list['needed'], ...$list['extra']], null, 'name')];
}

function screenSecrets(object $test): array
{
    return app(IntegrationCredentialVault::class)->decrypt(screenRow($test)->credentials_encrypted);
}

/** What Meta posts when somebody fills in a form. */
function screenAnnounce(object $test, string $lead, string $secret, string $page = '500', string $form = '101'): TestResponse
{
    $body = json_encode(['object' => 'page', 'entry' => [['id' => $page, 'changes' => [['field' => 'leadgen', 'value' => ['page_id' => $page, 'form_id' => $form, 'leadgen_id' => $lead]]]]]]);
    $answer = $test->call('POST', 'http://forms.atelier.test/webhooks/lead-intake/meta/'.screenRow($test)->public_id, [], [], [],
        ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret)], $body);
    QueuePump::run('integrations', 20);

    return $answer;
}

// ── Connecting ──────────────────────────────────────────────────────────────────────────────────────────────────────

it('needs nothing but a token: pages, forms and leads follow by themselves', function () {
    $this->meta->lead('101', 'Of Today');
    screenSave($this)->assertRedirect(META_SCREEN);
    expect(screenRow($this)->status)->toBe('connected')->and(screenSecrets($this)['access_token'])->toBe('good-token')
        ->and(array_map(strval(...), array_keys(MetaPages::of(screenRow($this))['500']['forms'])))->toBe(['101', '102'])
        ->and(screenNames($this))->toBe(['Of Today']);
    $list = screenList($this);
    expect($list['ready'])->toBeTrue()->and($list['headline'])->toStartWith('New leads come in by themselves');
    $this->get(META_SCREEN)->assertOk()->assertSee('What is connected')->assertSee($list['headline'])->assertSee('Works, owned by CRM user.')->assertDontSee('good-token');
});

it('does not save a token that does not work', function (array|string $trouble, bool $before) {
    if ($before) {
        screenSave($this);
    }
    $this->meta->broken = ['me' => $trouble];
    screenSave($this, 'wrong-token')->assertRedirect();
    expect(screenSecrets($this)['access_token'] ?? null)->toBe($before ? 'good-token' : null)->and(screenRow($this)->status)->toBe($before ? 'connected' : 'not_configured');
    $this->meta->broken = [];

    // The connection that worked goes on working.
    $this->meta->lead('101', 'Next One');
    $this->travel(1)->minutes();
    MetaAutoSync::fromCron();
    expect(screenNames($this))->toBe($before ? ['Next One'] : []);
})->with(['refused' => [[400, FakeMeta::error(190, 'Invalid OAuth access token')]], 'no answer' => ['away'], 'busy' => [[429, FakeMeta::error(4)]]])->with(['a first token' => false, 'a second token' => true]);

it('tells why a token was not saved', function () {
    $this->get(META_SCREEN)->assertOk();
    $this->meta->broken = ['me' => [400, FakeMeta::error(190, 'Invalid OAuth access token')]];
    $this->followingRedirects()->post(META_SCREEN.'/save', ['save_mode' => 'access_token', 'access_token' => 'wrong-token'])->assertOk()->assertSee('This access token was not saved.');
});

it('starts again with a new token and brings the leads of the outage', function () {
    screenSave($this);
    MetaAutoSync::fromCron();
    $this->meta->tokens = ['new-token'];
    $this->travel(1)->minutes();
    $this->meta->lead('101', 'During The Outage');
    MetaAutoSync::fromCron();
    expect(screenRow($this)->status)->toBe('needs_attention')->and(screenNames($this))->toBe([])->and(screenList($this)['rows']['Access token']['state'])->toBe('warn');
    $this->get('http://app.atelier.test/dashboard')->assertOk()->assertSee('needs a new sign-in');

    // Neither the app data nor a sample test hides what is wrong.
    screenPress($this, '/save', ['save_mode' => 'app_webhook', 'app_id' => '9001', 'app_secret' => 'app-secret']);
    screenPress($this, '/{id}/test');
    expect(screenRow($this)->status)->toBe('needs_attention')->and(screenList($this)['rows']['Access token']['now'])->not->toContain('sample');

    $this->travel(30)->hours();
    $this->signIntoPanel($this->company['user']);
    screenSave($this, 'new-token');
    expect(screenRow($this)->status)->toBe('connected');
    MetaAutoSync::fromCron(); // The very next check, not only the leads of the last 24 hours.
    expect(screenNames($this))->toContain('During The Outage');
    $this->get('http://app.atelier.test/dashboard')->assertOk()->assertDontSee('needs a new sign-in');
});

it('connects without an App Secret, and saving the app data without one switches nothing off', function () {
    screenSave($this);
    screenPress($this, '/save', ['save_mode' => 'app_webhook', 'app_id' => '9001', 'app_secret' => ''])->assertRedirect();
    expect(screenRow($this)->status)->toBe('connected')->and(screenList($this)['ready'])->toBeTrue();
});

it('stays paused while the token is only checked, and Resume brings the leads in', function () {
    screenSave($this);
    screenPress($this, '/{id}/toggle');
    $this->meta->lead('101', 'While Paused');
    screenPress($this, '/{id}/check');
    expect(screenRow($this)->status)->toBe('paused')->and(screenNames($this))->toBe([])->and(screenList($this)['headline'])->toContain('Paused');
    $this->get(META_SCREEN)->assertOk()->assertSee('Resume');
    screenPress($this, '/{id}/toggle');
    expect(screenRow($this)->status)->toBe('connected')->and(screenNames($this))->toBe(['While Paused']);
});

it('connects again after it was disconnected', function () {
    screenSave($this);
    screenPress($this, '/{id}', method: 'delete');
    expect(screenRow($this)->credentials_encrypted)->toBeNull()->and(screenList($this)['rows']['Access token']['state'])->toBe('todo');
    $this->get(META_SCREEN)->assertOk()->assertSee('New leads are not coming in');
    $this->meta->lead('102', 'After The Break');
    screenSave($this);
    expect(screenRow($this)->status)->toBe('connected')->and(screenNames($this))->toBe(['After The Break']);
});

// ── Pages, forms and ad accounts ────────────────────────────────────────────────────────────────────────────────────

it('brings a form’s leads when its capture is switched on again', function () {
    screenSave($this);
    screenPress($this, '/{id}/pages/500/forms/toggle', ['form_id' => '101', 'capture' => '0']);
    $this->travel(1)->minutes();
    $this->meta->lead('101', 'Form Was Off');
    $this->meta->lead('102', 'Form Was On');
    MetaAutoSync::fromCron();
    expect(screenNames($this))->toBe(['Form Was On'])->and(screenList($this)['rows']['Instant Forms']['now'])->toContain('1 switched off');
    screenPress($this, '/{id}/pages/500/forms/toggle', ['form_id' => '101', 'capture' => '1']);
    expect(screenNames($this))->toBe(['Form Was Off', 'Form Was On']);
});

it('says when every form is switched off', function () {
    screenSave($this);
    foreach (['101', '102'] as $form) {
        screenPress($this, '/{id}/pages/500/forms/toggle', ['form_id' => $form, 'capture' => '0']);
    }
    expect(screenList($this)['ready'])->toBeFalse()->and(screenList($this)['headline'])->toContain('Capture is off for all 2 forms');
});

it('switches single pages on and off', function () {
    $this->meta->pages += ['600' => 'Second page'];
    $this->meta->form('201', page: '600');
    $this->meta->lead('101', 'Of Page One');
    $this->meta->lead('201', 'Of Page Two');
    screenSave($this);
    // Two pages: the studio says which ones it wants.
    expect(screenNames($this))->toBe([])->and(screenList($this)['headline'])->toContain('2 pages found, none is switched on');
    screenPress($this, '/{id}/pages/500/toggle', ['auto' => '1']);
    expect(screenNames($this))->toBe(['Of Page One']);
    screenPress($this, '/{id}/pages/600/toggle', ['auto' => '1']);
    expect(screenNames($this))->toBe(['Of Page One', 'Of Page Two']);
    screenPress($this, '/{id}/pages/500/toggle', ['auto' => '0']);
    $this->travel(1)->minutes();
    $this->meta->lead('101', 'Not Wanted');
    $this->meta->lead('201', 'Wanted');
    MetaAutoSync::fromCron();
    expect(screenNames($this))->toBe(['Of Page One', 'Of Page Two', 'Wanted']);
    $this->get(META_SCREEN)->assertOk()->assertSee('On: Second page.')->assertSee('1 more page switched off.');
    screenPress($this, '/{id}/pages/999/toggle', ['auto' => '1'])->assertNotFound();
});

it('goes on with the first page when a second one is added', function () {
    screenSave($this);
    $this->meta->pages += ['600' => 'Second page'];
    $this->meta->form('201', page: '600');
    screenPress($this, '/{id}/check');
    $this->travel(1)->minutes();
    $this->meta->lead('101', 'Still Coming');
    MetaAutoSync::fromCron();
    expect(screenNames($this))->toBe(['Still Coming']);
    screenPress($this, '/{id}/pages/600', method: 'delete');
    $this->travel(1)->minutes();
    $this->meta->lead('102', 'And Coming');
    MetaAutoSync::fromCron();
    expect(screenNames($this))->toBe(['And Coming', 'Still Coming']);
});

it('subscribes a page, or says why Meta refused', function () {
    screenSave($this);
    $this->meta->broken = ['subscribed_apps' => [403, FakeMeta::error(200, 'Requires pages_manage_metadata permission')]];
    screenPress($this, '/{id}/pages/500/subscribe')->assertRedirect();
    expect(MetaPages::of(screenRow($this))['500']['subscribed'])->toBeFalse()->and(screenRow($this)->status)->toBe('connected');
    $this->get(META_SCREEN)->assertSee('The page could not be subscribed.')->assertSee('New leads still come in with the regular check.');
    $this->meta->broken = [];
    screenPress($this, '/{id}/pages/500/subscribe')->assertRedirect();
    expect(MetaPages::of(screenRow($this))['500']['subscribed'])->toBeTrue()->and(screenList($this)['rows']['Page subscription']['now'])->toBe('1 of 1 page subscribed.');
});

it('remembers which ad accounts are off when Meta is asked again', function () {
    screenSave($this);
    screenPress($this, '/{id}/ad-accounts/act_77/toggle', ['enabled' => '0'])->assertRedirect();
    expect(json_decode(screenRow($this)->settings, true)['ad_accounts']['act_77']['enabled'])->toBeFalse();
    screenPress($this, '/{id}/check');
    expect(json_decode(screenRow($this)->settings, true)['ad_accounts']['act_77']['enabled'])->toBeFalse();
});

it('adds a page by its number', function () {
    $this->meta->pages = [];
    screenSave($this);
    expect(screenList($this)['rows']['Facebook page']['state'])->toBe('todo');
    $this->meta->pages = ['500' => 'Studio page'];
    $this->meta->lead('101', 'By Number');
    screenPress($this, '/{id}/discover', ['manual_page_id' => '500'])->assertRedirect();
    expect(MetaPages::of(screenRow($this))['500']['name'])->toBe('Studio page')->and(screenNames($this))->toBe(['By Number']);
});

// ── Meta's own notifications ────────────────────────────────────────────────────────────────────────────────────────

it('answers Meta’s check of the webhook and shows it', function () {
    screenSave($this, more: ['verify_token' => 'my-verify']);
    $address = 'http://forms.atelier.test/webhooks/lead-intake/meta/'.screenRow($this)->public_id.'?hub.mode=subscribe&hub.challenge=12345&hub.verify_token=';
    $token = screenSecrets($this)['verify_token'];
    $this->get($address.'wrong')->assertForbidden();
    expect(screenList($this)['rows']['Webhook in Meta']['state'])->toBe('off');
    expect($this->get($address.$token)->assertOk()->getContent())->toBe('12345')
        ->and(screenList($this)['rows']['Webhook in Meta']['state'])->toBe('ok')->and(screenList($this)['rows']['Webhook in Meta']['now'])->toContain('Connected');
});

it('takes a notification only with the right secret, and finds the lead anyway', function (?string $saved, int $http, string $row, string $state) {
    screenSave($this);
    if ($saved !== null) {
        screenPress($this, '/save', ['save_mode' => 'app_webhook', 'app_id' => '9001', 'app_secret' => $saved]);
    }
    $lead = $this->meta->lead('101', 'Announced');
    screenAnnounce($this, $lead, 'app-secret')->assertStatus($http);
    // Even a refused notification is a reason to ask Meta ourselves.
    $this->travel(1)->minutes();
    MetaAutoSync::fromCron();
    expect(screenNames($this))->toBe(['Announced'])->and(screenList($this)['rows'][$row]['state'])->toBe($state)->and(screenList($this)['ready'])->toBeTrue();
})->with([
    'right secret' => ['app-secret', 200, 'Webhook in Meta', 'ok'],
    'secret of another app' => ['other-secret', 403, 'App ID and App Secret', 'warn'],
    'no secret saved' => [null, 403, 'App ID and App Secret', 'warn'],
]);

it('ignores a notification for a page or form that is off', function (string $off) {
    screenSave($this);
    screenPress($this, '/save', ['save_mode' => 'app_webhook', 'app_id' => '9001', 'app_secret' => 'app-secret']);
    $off === 'page'
        ? screenPress($this, '/{id}/pages/500/toggle', ['auto' => '0'])
        : screenPress($this, '/{id}/pages/500/forms/toggle', ['form_id' => '101', 'capture' => '0']);
    screenAnnounce($this, $this->meta->lead('101', 'Not Wanted'), 'app-secret')->assertOk()->assertJson(['ignored' => 1, 'queued' => 0]);
    expect(screenNames($this))->toBe([]);
})->with(['page', 'form']);

// ── What the screen says ────────────────────────────────────────────────────────────────────────────────────────────

it('explains every part: what is there, what is not, what happens without it and how to connect it', function (Closure $prepare, string $row, string $state, string $now, bool $ready) {
    $prepare($this);
    $list = screenList($this);
    expect($list['rows'][$row]['state'])->toBe($state)->and($list['rows'][$row]['now'])->toContain($now)->and($list['ready'])->toBe($ready)
        ->and($list['rows'][$row]['without'])->not->toBe('');
    $this->get(META_SCREEN)->assertOk()->assertSee($list['headline'])->assertSee($list['rows'][$row]['now'])->assertSee($list['rows'][$row]['without']);
    $this->get('http://app.atelier.test/integrations')->assertOk()->assertSee(screenRow($this)->status === 'not_configured' ? 'Not set up' : $list['headline']);
})->with([
    'nothing yet' => [fn (object $t) => $t->get(META_SCREEN), 'Access token', 'todo', 'Not added yet.', false],
    'a good token' => [fn (object $t) => screenSave($t), 'Access token', 'ok', 'Works, owned by CRM user.', true],
    'a token that ends soon' => [function (object $t) {
        $t->meta->expiresAt = now()->addDays(5)->timestamp;
        screenSave($t);
    }, 'Access token', 'warn', 'stops working on', false],
    'a token that ends in months' => [function (object $t) {
        $t->meta->expiresAt = now()->addDays(55)->timestamp;
        screenSave($t);
    }, 'Access token', 'ok', 'until', true],
    'leads may not be read' => [function (object $t) {
        $t->meta->denied = ['leads_retrieval'];
        screenSave($t);
    }, 'Permissions of the token', 'warn', 'leads_retrieval (reading the leads)', false],
    'the ad name may not be read' => [function (object $t) {
        $t->meta->denied = ['ads_read'];
        screenSave($t);
    }, 'Permissions of the token', 'off', 'Leads can be read.', true],
    'no page' => [function (object $t) {
        $t->meta->pages = [];
        screenSave($t);
    }, 'Facebook page', 'todo', 'No page is visible', false],
    'no form' => [function (object $t) {
        $t->meta->forms = [];
        screenSave($t);
    }, 'Instant Forms', 'todo', 'No active Instant Form', false],
    'only old forms' => [function (object $t) {
        $t->meta->forms = [];
        $t->meta->form('101', 'ARCHIVED');
        screenSave($t);
    }, 'Instant Forms', 'todo', 'No active Instant Form', false],
    'paused' => [function (object $t) {
        screenSave($t);
        screenPress($t, '/{id}/toggle');
    }, 'Automatic fetch', 'warn', 'Paused.', false],
    'no app secret' => [fn (object $t) => screenSave($t), 'App ID and App Secret', 'off', 'Not added.', true],
    'app of another token' => [function (object $t) {
        screenSave($t);
        screenPress($t, '/save', ['save_mode' => 'app_webhook', 'app_id' => '4444', 'app_secret' => 'app-secret']);
    }, 'App ID and App Secret', 'warn', '(9001)', true],
    'leads access taken away' => [function (object $t) {
        screenSave($t);
        $t->meta->lead('101', 'Hidden');
        $t->meta->broken = ['leads' => [403, FakeMeta::error(200, 'Requires leads_retrieval permission')]];
        $t->travel(1)->minutes();
        MetaAutoSync::fromCron();
    }, 'Automatic fetch', 'warn', 'permission', false],
]);

it('only shows whether the server cron job is on: the SaaS Admin runs one for all studios', function (bool $on, string $word, string $speed) {
    $on && CronHealth::beat();
    screenSave($this);
    expect(screenList($this)['ready'])->toBeTrue();
    foreach ([META_SCREEN, 'http://app.atelier.test/integrations/setup-lab?connector=metaLead'] as $address) {
        $page = $this->get($address)->assertOk()->assertSeeInOrder(['Server cron job', $speed, $word])->getContent();
        expect($page)->not->toContain('SaaS Admin')->not->toContain('Cron Jobs');
    }
})->with(['on' => [true, 'On', 'within a minute, day and night'], 'off' => [false, 'Off', 'come in when it is opened again']]);

it('fetches new leads every five minutes without App ID and App Secret', function () {
    screenSave($this);
    expect(screenSecrets($this))->not->toHaveKey('app_secret')->and(json_decode(screenRow($this)->settings, true)['app_id'] ?? '')->toBe('');
    $feed = fn () => $this->getJson('http://app.atelier.test/notifications/feed')->assertOk();
    $feed();
    foreach (['First', 'Second', 'Third'] as $name) {
        $this->meta->lead('101', $name);
        $this->travel(5)->minutes();
        $feed();
        expect(screenNames($this))->toContain($name);
    }
});

it('brings in everything that came while nobody was signed in, at the next login', function (int $hours, int $leads) {
    screenSave($this);
    $this->getJson('http://app.atelier.test/notifications/feed')->assertOk();
    // The tab is closed. No cron job, no App Secret, no visit.
    $expected = [];
    foreach (range(1, $leads) as $number) {
        $this->travel(intdiv($hours * 60, $leads))->minutes();
        $expected[] = $name = 'Night '.str_pad((string) $number, 3, '0', STR_PAD_LEFT);
        $this->meta->lead($number % 2 ? '101' : '102', $name, ['society_name' => 'Tower '.$number]);
    }
    $this->travel(5)->minutes();
    expect(screenNames($this))->toBe([]);

    $this->signIntoPanel($this->company['user']);
    $this->get('http://app.atelier.test/leads')->assertOk();
    $this->getJson('http://app.atelier.test/notifications/feed')->assertOk(); // What every open page asks by itself.
    expect(screenNames($this))->toBe($expected)->and(DB::table('leads')->where('tenant_id', $this->tenant)->where('requirements', 'like', 'society_name: Tower %')->count())->toBe($leads);
    $this->get('http://app.atelier.test/leads')->assertOk()->assertSee(end($expected));
})->with(['24 hours' => [24, 6], '24 hours, a busy campaign' => [24, 72], 'three days' => [72, 9], 'twelve days' => [288, 12]]);

it('names the right speed', function (string $case, string $speed) {
    config(['queue.web_pump' => $case !== 'nothing']);
    $case === 'cron' && CronHealth::beat();
    screenSave($this);
    $list = screenList($this);
    expect($list['headline'].' '.$list['rows']['Automatic fetch']['now'])->toContain($speed)->and($list['ready'])->toBe($case !== 'nothing');
})->with(['cron' => ['cron', 'every minute'], 'visits' => ['visits', 'every 5 minutes'], 'nothing' => ['nothing', 'Nothing starts the check']]);

it('keeps the setup guide in step with the connection', function (Closure $prepare, array $sees) {
    $prepare($this);
    $page = $this->get('http://app.atelier.test/integrations/setup-lab?connector=metaLead')->assertOk();
    foreach ($sees as $text) {
        $page->assertSee($text);
    }
})->with([
    'nothing yet' => [fn () => null, ['Meta Lead Ads', 'leads_retrieval', 'pages_manage_metadata', 'v25.0']],
    'connected' => [fn (object $t) => screenSave($t), ['What is connected', 'New leads come in by themselves', 'Works, owned by CRM user.', 'Server cron job', '/webhooks/lead-intake/meta/']],
    'refused' => [function (object $t) {
        screenSave($t);
        $t->meta->tokens = ['other'];
        $t->travel(1)->minutes();
        MetaAutoSync::fromCron();
    }, ['New leads are not coming in']],
]);

// ── Who may see and do it ───────────────────────────────────────────────────────────────────────────────────────────

it('is for those who may manage the company', function (string $role, bool $allowed) {
    screenSave($this);
    DB::table('memberships')->where('tenant_id', $this->tenant)->update(['role' => $role]);
    $id = screenRow($this)->public_id;
    foreach ([META_SCREEN, 'http://app.atelier.test/integrations', 'http://app.atelier.test/integrations/setup-lab'] as $address) {
        $this->get($address)->assertStatus($allowed ? 200 : 403);
    }
    $this->post(META_SCREEN.'/'.$id.'/pages/500/toggle', ['auto' => '0'])->assertStatus($allowed ? 302 : 403);
})->with([['owner', true], ['manager', false], ['sales', false], ['boq_lead', false], ['boq_maker', false]]);

it('is closed without Meta in the plan', function () {
    screenSave($this);
    DB::table('plan_versions')->where('id', $this->company['plan']->latest_version_id)->update(['meta_integration' => false]);
    $this->get('http://app.atelier.test/integrations/setup-lab')->assertOk()->assertDontSee('Works, owned by CRM user.');
    $before = MetaPages::of(screenRow($this));
    $this->post(META_SCREEN.'/'.screenRow($this)->public_id.'/pages/500/toggle', ['auto' => '0'])->assertRedirect();
    expect(MetaPages::of(screenRow($this)))->toBe($before);
});

it('does not reach into another studio', function () {
    screenSave($this);
    $other = $this->integrationFixture();
    $theirs = $this->meta->connect((int) $other['tenant']->id);
    foreach (['/check', '/toggle', '/pages/500/toggle', '/pages/500/subscribe', '/pages/500/backfill', '/pages/500/forms/toggle'] as $path) {
        $this->post(META_SCREEN.'/'.$theirs->public_id.$path, ['auto' => '0', 'form_id' => '101', 'capture' => '0'])->assertNotFound();
    }
    $this->delete(META_SCREEN.'/'.$theirs->public_id)->assertNotFound();
    expect(DB::table('integration_connections')->where('id', $theirs->id)->value('status'))->toBe('connected')
        ->and(MetaSyncState::of(DB::table('integration_connections')->where('id', $theirs->id)->first())['pages'])->toBe([]);
});
