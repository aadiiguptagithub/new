<?php

use App\Domain\Identity\Panel;
use App\Support\UiCatalogue;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\WhatsAppFixture;

uses(DatabaseTransactions::class, PanelSession::class, EntitlementFixture::class, WhatsAppFixture::class);

const WHATSAPP_HOST = 'http://app.atelier.test';

const WHATSAPP_PAGES = [
    '/whatsapp/connections' => 'Connections', '/whatsapp/chats' => 'Chats', '/whatsapp/templates' => 'Templates',
    '/whatsapp/templates/create' => 'New template', '/whatsapp/campaigns' => 'Campaigns', '/whatsapp/campaigns/create' => 'New campaign',
];

beforeEach(function () {
    $this->withCredentials();
});

test('the module is off by default, so the pages and the menu entry do not exist', function () {
    expect((require config_path('whatsapp.php'))['enabled'])->toBeFalse();
    config(['whatsapp.enabled' => false]);
    $this->signIntoPanel($this->entitlementFixture()['user']);

    foreach (array_keys(WHATSAPP_PAGES) as $path) {
        $this->get(WHATSAPP_HOST.$path)->assertNotFound();
    }
    $this->get(WHATSAPP_HOST.'/leads')->assertOk()->assertDontSee('/whatsapp/connections');
    expect(app(UiCatalogue::class)->groups(Panel::Workspace, 'owner'))->not->toHaveKey('WhatsApp');
});

test('a company without a number is told what to do first on every page', function () {
    config(['whatsapp.enabled' => true]);
    Http::fake();
    $this->signIntoPanel($this->entitlementFixture()['user']);

    foreach (WHATSAPP_PAGES as $path => $heading) {
        $this->get(WHATSAPP_HOST.$path)->assertOk()->assertSee('<h1>'.$heading.'</h1>', false)
            ->assertSee('wa-empty-icon', false)->assertSee('WhatsApp is not in your plan')->assertDontSee('style="', false);
    }
    $this->get(WHATSAPP_HOST.'/whatsapp/templates')
        ->assertSeeInOrder(['Workspace Modules', 'WhatsApp', 'Connections', 'Chats', 'Campaigns', 'Templates', 'Site Visit']);
    Http::assertNothingSent();
});

test('pages with real data show it, and no page prints a secret', function () {
    $company = $this->whatsAppCompany();
    $channel = $this->whatsAppChannel($company);
    $template = $this->whatsAppTemplate($channel);
    $tenantId = (int) $company['tenant']->id;
    $campaign = (string) Str::ulid();
    $campaignId = DB::table('whatsapp_campaigns')->insertGetId([
        'public_id' => $campaign, 'tenant_id' => $tenantId, 'channel_id' => $channel->id, 'template_id' => $template->id, 'name' => 'January <b>visits</b>', 'status' => 'running',
        'content' => json_encode(['name' => $template->name]), 'variables' => '{"1":"[name]"}', 'audience' => 'paste', 'recipients' => 3, 'started_at' => now(), 'consent_at' => now(),
        'created_by' => $company['user']->id, 'request_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    foreach ([['919800000001', 'Asha Rao', 'read'], ['919800000002', null, 'failed'], ['919800000003', 'Dev Shah', 'queued']] as [$phone, $name, $status]) {
        DB::table('whatsapp_campaign_recipients')->insert(['tenant_id' => $tenantId, 'campaign_id' => $campaignId, 'phone' => $phone, 'name' => $name, 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
            'reason' => $status === 'failed' ? 'This number cannot receive the message.' : null]);
    }
    $this->signIntoPanel($company['user']);

    foreach (['/whatsapp/connections', '/whatsapp/chats', '/whatsapp/templates', '/whatsapp/templates/create', '/whatsapp/campaigns', '/whatsapp/campaigns/create', '/whatsapp/campaigns/'.$campaign, '/whatsapp/campaigns/create?from='.$campaign] as $path) {
        $html = $this->get(WHATSAPP_HOST.$path)->assertOk()->assertDontSee('style="', false)->assertDontSee('<b>visits</b>', false)->getContent();
        expect($html)->toContain($path === '/whatsapp/campaigns/'.$campaign || str_starts_with($path, '/whatsapp/campaigns') ? 'data-wa-page' : $channel->name)
            ->not->toContain('credentials_encrypted')->not->toContain('access_token&quot;')->not->toContain('verify_token&quot;');
    }
    $this->get(WHATSAPP_HOST.'/whatsapp/templates')->assertSee($template->name);
    $this->get(WHATSAPP_HOST.'/whatsapp/campaigns/'.$campaign)->assertSee('Asha Rao')->assertSee('+91 98000 00002')->assertSee('This number cannot receive the message.')->assertSee('data-wa-follow', false);
    $this->get(WHATSAPP_HOST.'/whatsapp/campaigns/'.$campaign.'?status=failed')->assertSee('+91 98000 00002')->assertDontSee('Asha Rao');
    $this->get(WHATSAPP_HOST.'/whatsapp/campaigns/'.$campaign.'?search=Dev')->assertSee('Dev Shah')->assertDontSee('Asha Rao');
    $this->get(WHATSAPP_HOST.'/whatsapp/campaigns/'.$campaign.'?search=nobody')->assertSee('No matches');
    $this->get(WHATSAPP_HOST.'/whatsapp/campaigns/'.Str::ulid())->assertNotFound();
});

test('sales sees Chats only and a viewer sees no WhatsApp page', function () {
    $company = $this->whatsAppCompany();

    $this->signIntoPanel($this->whatsAppMember((int) $company['tenant']->id, 'sales'));
    $this->get(WHATSAPP_HOST.'/whatsapp/chats')->assertOk()->assertSee('/whatsapp/chats')->assertDontSee('/whatsapp/connections"', false)->assertDontSee('/whatsapp/campaigns"', false);
    foreach (array_diff(array_keys(WHATSAPP_PAGES), ['/whatsapp/chats']) as $path) {
        $this->get(WHATSAPP_HOST.$path)->assertForbidden();
    }
    $this->signIntoPanel($this->whatsAppMember((int) $company['tenant']->id, 'viewer'));
    foreach (array_keys(WHATSAPP_PAGES) as $path) {
        $this->get(WHATSAPP_HOST.$path)->assertForbidden();
    }
});

test('the component sheet exists outside production only, keeps secrets unnamed and escapes message text', function () {
    $company = $this->whatsAppCompany();
    $this->signIntoPanel($company['user']);

    $html = $this->get(WHATSAPP_HOST.'/whatsapp/connections?state=components')->assertOk()->assertSee('Component sheet')->getContent();
    preg_match_all('/<input\b[^>]*(?:data-wa-secret|type="file")[^>]*>/', $html, $inputs);
    expect($inputs[0])->toHaveCount(7);
    foreach ($inputs[0] as $input) {
        expect($input)->not->toContain(' name=');
    }
    $this->blade('<x-wa.phone-preview :body="$body" :samples="$samples" />', ['body' => '*Hi* <img src=x> {{1}}', 'samples' => [1 => '<b>Asha</b>']])
        ->assertSee('<strong>Hi</strong> &lt;img src=x&gt;', false)->assertSee('&lt;b&gt;Asha&lt;/b&gt;', false);

    $this->app->detectEnvironment(fn () => 'production');
    $this->get(WHATSAPP_HOST.'/whatsapp/connections?state=components')->assertDontSee('Component sheet');
});
