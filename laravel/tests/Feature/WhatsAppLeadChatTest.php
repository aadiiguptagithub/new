<?php

// The WhatsApp chat on the page of a lead, and the plan that pays for it.
//  1. What a client writes shows on their lead, found by the lead itself or by its numbers, and never on another lead.
//  2. Nobody sees more than they may: other leads, numbers not shared with them, other companies.
//  3. A chat is opened from the lead without sending anything. Replies go out from there.
//  4. Only a running paid plan with WhatsApp connects and sends. What already arrived stays readable.

use App\Domain\WhatsApp\WhatsAppModule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\WhatsAppFixture;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class, WhatsAppFixture::class);

const WLC_APP = 'http://app.atelier.test';

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    $this->withCredentials();
    $this->company = $this->whatsAppCompany();
    $this->channel = $this->whatsAppChannel($this->company);
    $this->signIntoPanel($this->company['user']);
});

/** @param  array<string, mixed>  $fields */
function chatLead(TestCase $test, array $fields = []): object
{
    $id = $test->postJson(WLC_APP.'/api/v1/leads', $fields + ['name' => 'Asha Verma', 'phone' => '98123 45678', 'source' => 'manual', 'request_key' => (string) Str::uuid()])
        ->assertCreated()->json('data.id');

    return DB::table('leads')->where('public_id', $id)->first();
}

function chatTab(TestCase $test, object $lead): TestResponse
{
    return $test->get(WLC_APP.'/leads/'.$lead->url_reference.'/whatsapp');
}

/** The chat the tab opens, or null when it offers to start one. */
function chatOnTab(TestCase $test, object $lead): ?string
{
    $page = chatTab($test, $lead)->assertOk()->getContent();
    expect(preg_match('~data-wa-chat-data>(.*?)</script>~s', $page, $found))->toBe(1);

    return json_decode($found[1], true, flags: JSON_THROW_ON_ERROR)['solo']['chat'];
}

function startChat(TestCase $test, object $lead): TestResponse
{
    return $test->postJson(WLC_APP.'/api/v1/whatsapp/conversations/lead/'.$lead->public_id);
}

test('what a client writes shows on their lead, however the number was typed', function (array $fields) {
    $lead = chatLead($this, $fields);
    expect(chatOnTab($this, $lead))->toBeNull();

    $this->customerWrites($this->channel)->assertOk();
    $chat = $this->chatOf($this->channel);
    expect(chatOnTab($this, $lead))->toBe($chat->public_id);
    $this->getJson($this->wa.'/conversations/'.$chat->public_id)->assertOk()->assertJsonPath('data.contact_name', 'Asha Verma');
})->with([
    'ten digits' => [['phone' => '9812345678']],
    'with spaces' => [['phone' => '98123 45678']],
    'with country code' => [['phone' => '+91 98123 45678']],
    'with a leading zero' => [['phone' => '09812345678']],
    'only as WhatsApp number' => [['phone' => '9000011111', 'intake' => ['whatsapp' => '98123 45678']]],
]);

test('the tab counts unread messages, and another lead does not show them', function () {
    $lead = chatLead($this);
    $other = chatLead($this, ['name' => 'Someone else', 'phone' => '9000022222']);
    $this->customerWrites($this->channel);
    $this->customerWrites($this->channel, ['text' => ['body' => 'Are you there?']]);

    $badge = '~leads/'.preg_quote($lead->url_reference, '~').'/whatsapp"[^>]*>(?:(?!</a>).)*\b2\b(?:(?!</a>).)*</a>~s';
    expect($this->get(WLC_APP.'/leads/'.$lead->url_reference)->assertOk()->getContent())->toMatch($badge);
    expect(chatOnTab($this, $other))->toBeNull();
});

test('a contact added as a lead keeps its chat after the phone of the lead changes', function () {
    $this->customerWrites($this->channel);
    $chat = $this->chatOf($this->channel);
    $this->postJson($this->wa.'/conversations/'.$chat->public_id.'/lead', ['name' => 'Asha V', 'request_key' => (string) Str::uuid()])->assertCreated();
    $lead = DB::table('leads')->where('tenant_id', $this->company['tenant']->id)->sole();
    expect(chatOnTab($this, $lead))->toBe($chat->public_id);

    DB::table('leads')->where('id', $lead->id)->update(['phone' => '9000033333']);
    expect(chatOnTab($this, $lead))->toBe($chat->public_id);
});

test('a number that adds leads by itself makes a lead with its chat', function () {
    DB::table('whatsapp_channels')->where('id', $this->channel->id)->update(['lead_mode' => 'auto']);
    $this->customerWrites($this->channel);
    $lead = DB::table('leads')->where('tenant_id', $this->company['tenant']->id)->sole();

    expect($lead->source)->toBe('whatsapp')->and(chatOnTab($this, $lead))->toBe($this->chatOf($this->channel)->public_id);
});

test('a chat is started once from the lead, linked to it, and nothing is sent', function () {
    Http::fake();
    $lead = chatLead($this);
    $chat = startChat($this, $lead)->assertOk()->json('chat');
    expect(startChat($this, $lead)->assertOk()->json('chat'))->toBe($chat)
        ->and(chatOnTab($this, $lead))->toBe($chat)
        ->and(DB::table('whatsapp_conversations')->where('channel_id', $this->channel->id)->count())->toBe(1)
        ->and((int) DB::table('whatsapp_contacts')->where('tenant_id', $this->company['tenant']->id)->sole()->lead_id)->toBe((int) $lead->id);
    Http::assertNothingSent();

    // The answer of the client lands in the same chat.
    $this->customerWrites($this->channel);
    expect($this->chatOf($this->channel)->public_id)->toBe($chat);
    $this->getJson($this->wa.'/conversations/'.$chat)->assertOk()->assertJsonPath('data.lead_state', 'lead');
});

test('a chat cannot start when something is missing', function (array $fields, array $channel, string $message) {
    Http::fake();
    DB::table('whatsapp_channels')->where('id', $this->channel->id)->update($channel + ['name' => 'Studio main']);
    startChat($this, chatLead($this, $fields))->assertConflict()->assertJsonPath('message', $message);
    expect(DB::table('whatsapp_conversations')->where('tenant_id', $this->company['tenant']->id)->exists())->toBeFalse();
    Http::assertNothingSent();
})->with([
    'no phone' => [['phone' => null, 'email' => 'asha@example.test'], [], 'Add a phone or WhatsApp number to this lead first.'],
    'number paused' => [[], ['status' => 'paused'], 'No connected WhatsApp number is shared with you.'],
    'number disconnected' => [[], ['status' => 'disconnected'], 'No connected WhatsApp number is shared with you.'],
    'number still connecting' => [[], ['status' => 'connecting'], 'No connected WhatsApp number is shared with you.'],
]);

test('an archived lead shows its chat but starts none', function () {
    $lead = chatLead($this);
    DB::table('leads')->where('id', $lead->id)->update(['archived_at' => now()]);
    startChat($this, $lead)->assertConflict();
});

test('a salesperson sees the chat of their own lead only, on numbers shared with them', function () {
    $sales = $this->whatsAppMember((int) $this->company['tenant']->id, 'sales');
    $member = DB::table('memberships')->where('user_id', $sales->id)->first();
    $own = chatLead($this);
    $other = chatLead($this, ['name' => 'Not theirs', 'phone' => '9000022222']);
    DB::table('leads')->where('id', $own->id)->update(['assignee_id' => $member->id]);
    DB::table('leads')->where('id', $other->id)->update(['assignee_id' => $this->company['membership']->id]);
    $this->customerWrites($this->channel);

    $this->signIntoPanel($sales);
    chatTab($this, $own)->assertOk()->assertSee('No WhatsApp number is connected')->assertDontSee('data-wa-chat-data', false);
    startChat($this, $own)->assertConflict();
    expect(chatTab($this, $other)->getStatusCode())->toBeIn([302, 403, 404]);
    startChat($this, $other)->assertForbidden();

    DB::table('whatsapp_channel_members')->insert(['tenant_id' => $this->company['tenant']->id, 'channel_id' => $this->channel->id, 'membership_id' => $member->id]);
    expect(chatOnTab($this, $own))->toBe($this->chatOf($this->channel)->public_id);
    startChat($this, $other)->assertForbidden();
});

test('a role that may not edit leads starts no chat', function () {
    $lead = chatLead($this);
    $this->signIntoPanel($this->whatsAppMember((int) $this->company['tenant']->id, 'viewer'));
    startChat($this, $lead)->assertForbidden();
});

test('another company never reaches the lead or its chat, even with the same client', function () {
    $lead = chatLead($this);
    $this->customerWrites($this->channel);
    $foreign = $this->whatsAppCompany();
    $this->whatsAppChannel($foreign);
    $this->signIntoPanel($foreign['user']);

    chatTab($this, $lead)->assertNotFound();
    startChat($this, $lead)->assertNotFound();
    expect(chatOnTab($this, chatLead($this)))->toBeNull();
});

test('a reply from the lead goes to Meta once and shows in its chat', function () {
    $lead = chatLead($this);
    $this->customerWrites($this->channel);
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.reply-1']]])]);
    $this->postJson($this->wa.'/conversations/'.chatOnTab($this, $lead).'/messages', ['kind' => 'reply', 'text' => 'Yes, we do full homes.', 'request_key' => (string) Str::uuid()])->assertSuccessful();

    Http::assertSentCount(1);
    expect(DB::table('whatsapp_messages')->where('tenant_id', $this->company['tenant']->id)->where('body', 'Yes, we do full homes.')->count())->toBe(1);
});

test('the tab is gone when the module is off', function () {
    $lead = chatLead($this);
    config(['whatsapp.enabled' => false]);
    $this->get(WLC_APP.'/leads/'.$lead->url_reference)->assertOk()->assertDontSee('/whatsapp"', false);
    chatTab($this, $lead)->assertOk()->assertDontSee('data-wa-page', false);
    startChat($this, $lead)->assertNotFound();
});

test('without a running paid plan nothing is sent and the chat stays readable', function (Closure $lose) {
    Http::fake();
    $lead = chatLead($this);
    $this->customerWrites($this->channel);
    $chat = $this->chatOf($this->channel);
    $lose($this->company);

    expect(WhatsAppModule::inPlan((int) $this->company['tenant']->id))->toBeFalse();
    chatTab($this, $lead)->assertOk()->assertSee('WhatsApp is not in your plan')->assertSee('See plans')->assertSee($chat->public_id)->assertDontSee('data-wa-start', false);
    $this->getJson($this->wa.'/conversations/'.$chat->public_id)->assertOk();
    expect($this->postJson($this->wa.'/conversations/'.$chat->public_id.'/messages', ['kind' => 'reply', 'text' => 'Hello', 'request_key' => (string) Str::uuid()])->getStatusCode())->toBeIn([402, 403]);
    expect($this->postJson($this->wa.'/connections', [])->getStatusCode())->toBeIn([402, 403]);
    Http::assertNothingSent();
})->with([
    'the plan has no WhatsApp' => [fn (array $company) => DB::table('plan_versions')->where('id', $company['plan']->latest_version_id)->update(['whatsapp_business_api' => false])],
    'the subscription ran out' => [fn (array $company) => DB::table('tenant_subscriptions')->where('tenant_id', $company['tenant']->id)->update(['starts_at' => now()->subDays(40), 'ends_at' => now()->subDays(10), 'grace_ends_at' => now()->subDays(5)])],
]);

test('a company without WhatsApp in its plan is shown the paid plans that have it', function () {
    $company = $this->entitlementFixture();
    DB::table('plan_versions')->where('id', $this->company['plan']->latest_version_id)->update(['name' => 'Studio Plus', 'monthly_amount_minor' => 199900]);
    DB::table('plan_versions')->where('id', $company['plan']->latest_version_id)->update(['name' => 'Basic without chat', 'monthly_amount_minor' => 99900, 'whatsapp_business_api' => false]);
    $this->signIntoPanel($company['user']);

    foreach (['/whatsapp/connections', '/whatsapp/chats', '/whatsapp/campaigns', '/whatsapp/templates'] as $path) {
        $this->get(WLC_APP.$path)->assertOk()->assertSee('Studio Plus (₹1,999 a month)')->assertDontSee('Basic without chat (')->assertSee('See plans');
    }
    chatTab($this, chatLead($this))->assertOk()->assertSee('WhatsApp chat comes with a paid plan')->assertSee('Studio Plus (₹1,999 a month)')->assertDontSee('Connect WhatsApp');
});

test('a free plan is never offered as the way to WhatsApp', function () {
    DB::table('plan_versions')->where('id', $this->company['plan']->latest_version_id)->update(['name' => 'Free with chat', 'monthly_amount_minor' => 0]);

    expect(implode(' ', WhatsAppModule::plansOnSale()))->not->toContain('Free with chat');
});
