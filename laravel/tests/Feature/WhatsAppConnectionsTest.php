<?php

use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\Channels;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\WhatsAppFixture;

uses(DatabaseTransactions::class, PanelSession::class, EntitlementFixture::class, WhatsAppFixture::class);

const WA_CREDENTIALS = ['name' => 'Studio main', 'app_id' => '700000000001', 'waba_id' => '800000000001', 'phone_number_id' => '900000000001',
    'app_secret' => 'a1b2c3d4e5f6a7b8c9d0e1f2', 'access_token' => 'EAAG_permanent_token_0123456789', 'pin' => '123456'];

function metaAccepts(array $phone = [], array $token = []): void
{
    $registered = false;
    Http::fake(function ($request) use ($phone, $token, &$registered) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            str_ends_with($path, '/debug_token') => Http::response(['data' => $token + ['is_valid' => true, 'app_id' => '700000000001', 'expires_at' => 0, 'scopes' => ['whatsapp_business_messaging', 'whatsapp_business_management']]]),
            str_ends_with($path, '/800000000001/phone_numbers') => Http::response(['data' => [['id' => '900000000001']]]),
            str_ends_with($path, '/register') => Http::response(['success' => $registered = true]),
            str_ends_with($path, '/900000000001') => Http::response(($registered ? [] : $phone) + ['id' => '900000000001', 'display_phone_number' => '+91 90000 00001', 'verified_name' => 'Studio', 'quality_rating' => 'GREEN', 'status' => 'CONNECTED', 'whatsapp_business_manager_messaging_limit' => 'TIER_2K']),
            str_ends_with($path, '/800000000001') => Http::response(['id' => '800000000001', 'name' => 'Studio account']),
            default => Http::response(['success' => true]),
        };
    });
}

beforeEach(function () {
    $this->withCredentials();
    $this->company = $this->whatsAppCompany();
    $this->signIntoPanel($this->company['user']);
});

test('a number is checked with Meta, saved encrypted, and its secrets never come back', function () {
    metaAccepts();
    $answer = $this->postJson($this->wa.'/connections', WA_CREDENTIALS)->assertCreated()
        ->assertJsonPath('data.status', 'connecting')->assertJsonPath('data.phone', '+91 90000 00001')
        ->assertJsonPath('data.daily_limit', 2000)->assertJsonPath('data.quality', 'High')->assertJsonPath('data.is_default', true);
    $row = DB::table('whatsapp_channels')->where('tenant_id', $this->company['tenant']->id)->first();
    expect($answer->json('data.callback_url'))->toBe('http://forms.atelier.test/webhooks/whatsapp/'.$row->public_id)
        ->and($answer->json('data.verify_token'))->toStartWith('wa_')
        ->and($answer->json('data.staff'))->toHaveCount(1)
        ->and($row->credentials_encrypted)->not->toContain('EAAG_permanent');
    foreach ([$answer, $this->getJson($this->wa.'/connections')->assertOk(), $this->getJson($this->wa.'/connections/'.$row->public_id)->assertOk(), $this->getJson('http://app.atelier.test/whatsapp/connections')->assertOk()] as $response) {
        foreach (['app_secret', 'access_token', 'pin'] as $secret) {
            expect($response->getContent())->not->toContain(WA_CREDENTIALS[$secret]);
        }
    }
});

test('each refusal of Meta names the field to fix and nothing is saved', function (array $phone, array $token, array $input, string $field) {
    metaAccepts($phone, $token);
    $this->postJson($this->wa.'/connections', array_replace(WA_CREDENTIALS, $input))->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(DB::table('whatsapp_channels')->where('tenant_id', $this->company['tenant']->id)->exists())->toBeFalse();
})->with([
    'dead token' => [[], ['is_valid' => false], [], 'access_token'],
    'token of another app' => [[], ['app_id' => '1'], [], 'access_token'],
    'missing permission' => [[], ['scopes' => ['whatsapp_business_messaging']], [], 'access_token'],
    'token that ends soon' => [[], ['expires_at' => 1], [], 'access_token'],
    'number of another account' => [[], [], ['phone_number_id' => '900000000002'], 'phone_number_id'],
    'unregistered number without a PIN' => [['status' => 'PENDING'], [], ['pin' => null], 'pin'],
    'letters in an ID' => [[], [], ['waba_id' => 'abc'], 'waba_id'],
]);

test('the test step registers the number, waits for the webhook, and connects once Meta has called', function () {
    metaAccepts(['status' => 'PENDING']);
    $id = $this->postJson($this->wa.'/connections', WA_CREDENTIALS)->assertCreated()->json('data.public_id');
    $token = $this->getJson($this->wa.'/connections/'.$id)->json('data.verify_token');
    $states = fn ($response): array => array_column($response->assertOk()->json('checks'), 'state');
    expect($states($this->postJson($this->wa.'/connections/'.$id.'/test')))->toBe(['pass', 'pass', 'fail', 'idle']);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/900000000001/register') && $request['pin'] === '123456');

    $hook = 'http://forms.atelier.test/webhooks/whatsapp/'.$id;
    $this->get($hook.'?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=123')->assertForbidden();
    $this->get($hook.'?hub.mode=subscribe&hub.verify_token='.$token.'&hub.challenge=12345')->assertOk()->assertContent('12345');
    $this->resumeWorkspaceRequests();
    expect($states($this->postJson($this->wa.'/connections/'.$id.'/test')))->toBe(['pass', 'pass', 'pass', 'wait'])
        ->and(DB::table('whatsapp_channels')->where('public_id', $id)->value('status'))->toBe('connected')
        ->and(Http::recorded(fn ($request) => str_ends_with($request->url(), '/register')))->toHaveCount(1);
    // The PIN is dropped once Meta shows the number as registered.
    app(TenantContext::class)->set((int) $this->company['tenant']->id);
    expect(app(Channels::class)->secrets(DB::table('whatsapp_channels')->where('public_id', $id)->first()))->not->toHaveKey('pin');
});

test('reconnecting keeps blank secrets and refuses another number', function () {
    metaAccepts();
    $id = $this->postJson($this->wa.'/connections', WA_CREDENTIALS)->json('data.public_id');
    $blank = ['app_id' => '700000000001', 'waba_id' => '800000000001', 'phone_number_id' => '900000000001', 'app_secret' => '', 'access_token' => ''];
    $this->putJson($this->wa.'/connections/'.$id.'/credentials', $blank)->assertOk();
    $this->putJson($this->wa.'/connections/'.$id.'/credentials', ['phone_number_id' => '900000000009'] + $blank)->assertUnprocessable()->assertJsonValidationErrors('phone_number_id');
    app(TenantContext::class)->set((int) $this->company['tenant']->id);
    expect(app(Channels::class)->secrets(DB::table('whatsapp_channels')->where('public_id', $id)->first())['access_token'])->toBe(WA_CREDENTIALS['access_token']);
});

test('settings, default, pause, resume and disconnect are saved', function () {
    Http::fake(['*' => Http::response(['success' => true])]);
    $first = $this->whatsAppChannel($this->company);
    $second = $this->whatsAppChannel($this->company, ['name' => 'Sales desk', 'is_default' => false, 'phone' => '+91 90000 00002']);
    $member = DB::table('memberships')->where('user_id', $this->whatsAppMember((int) $this->company['tenant']->id, 'sales')->id)->first();
    $url = $this->wa.'/connections/'.$first->public_id;

    $this->patchJson($url, ['default_assignee' => $member->public_id])->assertUnprocessable()->assertJsonValidationErrors('default_assignee');
    $this->patchJson($url, ['name' => 'Front office', 'staff' => [$this->company['membership']->public_id, $member->public_id], 'default_assignee' => $member->public_id, 'lead_mode' => 'auto'])
        ->assertOk()->assertJsonPath('data.name', 'Front office')->assertJsonPath('data.lead_mode', 'auto')->assertJsonPath('data.default_assignee', $member->public_id)->assertJsonCount(2, 'data.staff');
    $this->postJson($url.'/pause')->assertOk()->assertJsonPath('data.status', 'paused');
    $this->postJson($url.'/pause')->assertConflict();
    $this->postJson($url.'/resume')->assertOk()->assertJsonPath('data.status', 'connected');
    $this->postJson($url.'/disconnect')->assertOk()->assertJsonPath('data.status', 'disconnected')->assertJsonPath('data.verify_token', null);
    expect(DB::table('whatsapp_channels')->where('id', $first->id)->value('credentials_encrypted'))->toBeNull()
        ->and((bool) DB::table('whatsapp_channels')->where('id', $second->id)->value('is_default'))->toBeTrue();
    $this->getJson($this->wa.'/connections')->assertJsonCount(1, 'data');
    // Nothing is taken from Meta for a disconnected number.
    $this->customerWrites($first)->assertNotFound();
});

test('the module is closed when off, without the plan, and for the wrong role', function () {
    $channel = $this->whatsAppChannel($this->company);
    DB::table('plan_versions')->where('id', $this->company['plan']->latest_version_id)->update(['whatsapp_business_api' => false]);
    $this->postJson($this->wa.'/connections', WA_CREDENTIALS)->assertForbidden()->assertJsonPath('code', 'ENTITLEMENT_DENIED');

    $this->signIntoPanel($this->whatsAppMember((int) $this->company['tenant']->id, 'sales'));
    foreach (['/connections', '/templates', '/campaigns', '/campaigns/audience/contacts'] as $path) {
        $this->getJson($this->wa.$path)->assertForbidden();
    }
    $this->postJson($this->wa.'/connections/'.$channel->public_id.'/disconnect')->assertForbidden();
    $this->getJson($this->wa.'/conversations')->assertOk();
    $this->signIntoPanel($this->whatsAppMember((int) $this->company['tenant']->id, 'viewer'));
    $this->getJson($this->wa.'/conversations')->assertForbidden();

    config(['whatsapp.enabled' => false]);
    $this->signIntoPanel($this->company['user']);
    foreach (['/connections', '/conversations', '/conversations/feed', '/templates', '/campaigns'] as $path) {
        $this->getJson($this->wa.$path)->assertNotFound();
    }
    $this->customerWrites($channel)->assertNotFound();
});

test('one company never reaches the numbers, chats, templates or campaigns of another', function () {
    $channel = $this->whatsAppChannel($this->company);
    $template = $this->whatsAppTemplate($channel);
    $this->customerWrites($channel)->assertOk();
    $chat = $this->chatOf($channel);
    $other = $this->whatsAppCompany();
    $this->whatsAppChannel($other, ['phone_number_id' => $channel->phone_number_id]);
    $this->signIntoPanel($other['user']);
    $this->getJson($this->wa.'/connections/'.$channel->public_id)->assertNotFound();
    $this->postJson($this->wa.'/connections/'.$channel->public_id.'/disconnect')->assertNotFound();
    $this->getJson($this->wa.'/conversations/'.$chat->public_id)->assertNotFound();
    $this->patchJson($this->wa.'/conversations/'.$chat->public_id, ['priority' => 'high'])->assertNotFound();
    $this->deleteJson($this->wa.'/templates/'.$template->public_id)->assertNotFound();
    $this->getJson($this->wa.'/conversations')->assertOk()->assertJsonCount(0, 'items');
    $this->getJson($this->wa.'/templates')->assertOk()->assertJsonCount(0, 'data');
});
