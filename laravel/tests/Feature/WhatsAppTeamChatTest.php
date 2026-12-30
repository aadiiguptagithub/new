<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\WhatsAppFixture;

uses(DatabaseTransactions::class, PanelSession::class, EntitlementFixture::class, WhatsAppFixture::class);

/*
 * The BOQ team and the site visitors chat in WhatsApp > Chats, only with the clients they work for right now.
 * The number of the company is shared with the Owner alone here: these teams need no sharing, Sales does.
 */
beforeEach(function (): void {
    Queue::fake();
    $this->studio = Desk::studio($this);
    config(['whatsapp.enabled' => true]);
    Desk::plan($this->studio, ['whatsapp_business_api' => true]);
    $this->channel = $this->whatsAppChannel(['tenant' => $this->studio['fixture']['tenant'], 'membership' => $this->studio['owner']]);
});

/** A lead of Sara with the given phone, at a point of its way through the studio. */
function clientAt(object $test, string $point, string $name = 'Asha Verma', string $phone = '9812345678'): object
{
    $studio = $test->studio;
    $boq = str_starts_with($point, 'boq');
    $lead = Desk::lead($studio, $name, 'sara', $boq ? 'request' : 'none');
    DB::table('leads')->where('id', $lead->id)->update(['phone' => $phone, 'phone_normalized' => '91'.substr($phone, -10)]);
    if ($boq && $point !== 'boq asked') {
        Desk::give($studio, $lead, 'esha');
        $point === 'boq moved to Ekta' && Desk::give($studio, $lead, 'ekta');
    }
    if (str_starts_with($point, 'visit ')) {
        $state = Str::after($point, 'visit ');
        $visit = Desk::visitAt($test, $studio, $lead, in_array($state, Desk::VISIT_STATES, true) ? $state : 'scheduled');
        $state === 'given to Lila' && DB::table('lead_tasks')->where('id', $visit->id)->update(['assignee_id' => $studio['lila']->id]);
    }
    str_ends_with($point, 'archived') && DB::table('leads')->where('id', $lead->id)->update(['archived_at' => now()]);

    return DB::table('leads')->where('id', $lead->id)->first();
}

function teamReply(object $test, string $chat, string $text = 'We come at 11.', string $kind = 'reply')
{
    return $test->postJson(Desk::APP.'/api/v1/whatsapp/conversations/'.$chat.'/messages', ['kind' => $kind, 'text' => $text, 'request_key' => (string) Str::uuid()]);
}

it('lets each of the team chat only with the clients they work for right now', function (string $point, array $reach): void {
    Http::fake(['*/messages' => fn () => Http::response(['messages' => [['id' => 'wamid.'.Str::random(20)]]])]);
    $lead = clientAt($this, $point);
    $this->customerWrites($this->channel);
    $this->customerWrites($this->channel, phone: '919000011111', name: 'Stranger');
    $chat = DB::table('whatsapp_conversations as chat')->join('whatsapp_contacts as contact', 'contact.id', '=', 'chat.contact_id')->where('contact.phone', '919812345678')->value('chat.public_id');

    foreach (['bela', 'esha', 'ekta', 'vik', 'lila'] as $who) {
        Desk::as($this, $this->studio, $who);
        $may = in_array($who, $reach, true);
        $names = array_column($this->getJson($this->wa.'/conversations')->assertOk()->json('items'), 'contact_name');
        expect($names)->toBe($may ? ['Asha Verma'] : [], $who.' list')
            ->and(array_column($this->getJson($this->wa.'/conversations/feed')->assertOk()->json('items'), 'contact_name'))->toBe($names, $who.' feed');
        $status = [
            'open' => $this->getJson($this->wa.'/conversations/'.$chat)->getStatusCode(),
            'page' => $this->get(Desk::APP.'/whatsapp/chats?lead='.$lead->url_reference)->getStatusCode(),
            'reply' => teamReply($this, $chat, 'From '.$who)->getStatusCode(),
            'note' => teamReply($this, $chat, 'Note of '.$who, 'note')->getStatusCode(),
        ];
        expect($status)->toBe($may ? ['open' => 200, 'page' => 200, 'reply' => 201, 'note' => 201] : ['open' => 404, 'page' => 404, 'reply' => 404, 'note' => 404], $who);
    }
    $sent = DB::table('whatsapp_messages')->where('tenant_id', $this->studio['tenant'])->where('direction', '<>', 'in')->pluck('body')->all();
    expect($sent)->toEqualCanonicalizing(array_merge(...array_map(fn (string $who): array => ['From '.$who, 'Note of '.$who], $reach), ...[[]]));
    Http::assertSentCount(count($reach));
})->with([
    'still with Sales' => ['sales only', []],
    'BOQ asked, nobody has it' => ['boq asked', ['bela']],
    'BOQ given to Esha' => ['boq given to Esha', ['bela', 'esha']],
    'BOQ moved from Esha to Ekta' => ['boq moved to Ekta', ['bela', 'ekta']],
    'BOQ lead archived' => ['boq archived', []],
    'visit planned' => ['visit scheduled', ['vik', 'lila']],
    'visit under way' => ['visit started', ['vik', 'lila']],
    'visit sent for review' => ['visit submitted', ['vik', 'lila']],
    'visit sent back' => ['visit needs_follow_up', ['vik', 'lila']],
    'visit approved, BOQ not asked yet' => ['visit approved', []],
    'visit cancelled' => ['visit cancelled', []],
    'visit moved from Vik to Lila' => ['visit given to Lila', ['lila']],
]);

it('leaves the other roles as they were', function (): void {
    $lead = clientAt($this, 'boq given to Esha');
    $this->customerWrites($this->channel);
    $chat = $this->chatOf($this->channel)->public_id;
    foreach (['owner' => 1, 'mona' => 0, 'sara' => 0] as $who => $chats) {
        Desk::as($this, $this->studio, $who);
        $this->getJson($this->wa.'/conversations')->assertOk()->assertJsonCount($chats, 'items');
        $this->getJson($this->wa.'/conversations/'.$chat)->assertStatus($chats === 1 ? 200 : 404);
    }
    DB::table('whatsapp_channel_members')->insert(['tenant_id' => $this->studio['tenant'], 'channel_id' => $this->channel->id, 'membership_id' => $this->studio['sara']->id]);
    Desk::as($this, $this->studio, 'sara');
    $this->getJson($this->wa.'/conversations')->assertJsonCount(1, 'items');

    Desk::as($this, $this->studio, 'vera');
    $this->get(Desk::APP.'/whatsapp/chats')->assertForbidden();
    $this->get(Desk::APP.'/clients')->assertOk()->assertDontSee('/whatsapp/chats', false);
    $this->getJson($this->wa.'/conversations')->assertForbidden();
    $this->getJson($this->wa.'/conversations/'.$chat)->assertForbidden();
    teamReply($this, $chat)->assertForbidden();
    $this->postJson($this->wa.'/conversations/lead/'.$lead->public_id)->assertForbidden();
});

it('leaves everything about the lead, and the unread mark, to whoever handles it', function (string $who, string $point): void {
    $lead = clientAt($this, $point);
    $this->customerWrites($this->channel);
    $chat = $this->chatOf($this->channel);
    $before = DB::table('leads')->where('id', $lead->id)->first(['status_id', 'assignee_id']);
    Desk::as($this, $this->studio, $who);

    $this->get(Desk::APP.(str_starts_with($point, 'boq') ? '/boqs' : '/site-visits'))->assertOk()->assertSee('href="'.Desk::APP.'/whatsapp/chats"', false)->assertDontSee('/whatsapp/connections', false);
    $this->get(Desk::APP.'/whatsapp/chats')->assertOk()->assertDontSee('data-wa-lead-dialog', false);
    $this->getJson($this->wa.'/conversations/'.$chat->public_id)->assertOk();
    $this->postJson($this->wa.'/conversations/'.$chat->public_id.'/read')->assertForbidden();
    $this->patchJson($this->wa.'/conversations/'.$chat->public_id, ['not_lead' => true])->assertForbidden();
    $this->patchJson($this->wa.'/conversations/'.$chat->public_id, ['assignee' => $this->studio[$who]->public_id])->assertForbidden();
    $this->postJson($this->wa.'/conversations/'.$chat->public_id.'/lead', ['name' => 'X', 'request_key' => (string) Str::uuid()])->assertForbidden();
    foreach (['connections', 'campaigns', 'templates'] as $page) {
        $this->get(Desk::APP.'/whatsapp/'.$page)->assertForbidden();
    }
    $this->get(Desk::APP.'/leads/'.$lead->url_reference)->assertForbidden();

    expect((int) DB::table('whatsapp_conversations')->where('id', $chat->id)->value('unread'))->toBe((int) $chat->unread)
        ->and(DB::table('leads')->where('id', $lead->id)->first(['status_id', 'assignee_id']))->toEqual($before);
})->with(['BOQ Lead' => ['bela', 'boq asked'], 'BOQ Maker' => ['esha', 'boq given to Esha'], 'Site Visitor' => ['vik', 'visit scheduled'], 'Site Visitor Lead' => ['lila', 'visit scheduled']]);

it('finds the chat however the number of the client is written', function (?string $phone, ?string $whatsapp, string $writes, bool $found): void {
    $lead = clientAt($this, 'boq given to Esha');
    DB::table('leads')->where('id', $lead->id)->update(['phone' => $phone, 'phone_normalized' => $phone === null ? null : '919812345678', 'intake' => json_encode(['whatsapp' => $whatsapp])]);
    $this->customerWrites($this->channel, phone: $writes);
    Desk::as($this, $this->studio, 'esha');

    $this->getJson($this->wa.'/conversations')->assertOk()->assertJsonCount($found ? 1 : 0, 'items');
    $page = $this->get(Desk::APP.'/whatsapp/chats?lead='.$lead->url_reference)->assertOk();
    expect(str_contains($page->getContent(), $this->chatOf($this->channel)->public_id))->toBe($found);
})->with([
    'the phone' => ['9812345678', null, '919812345678', true], 'phone with +91' => ['+91 98123 45678', null, '919812345678', true],
    'another WhatsApp number' => ['9812345678', '98111 22333', '919811122333', true], 'WhatsApp with 0' => ['9812345678', '098111-22333', '919811122333', true],
    'WhatsApp with +91' => ['9812345678', '+91 98111 22333', '919811122333', true], 'only a WhatsApp number' => [null, '9811122333', '919811122333', true],
    'a number from abroad' => ['9812345678', '+971 50 123 4567', '971501234567', true], 'somebody else' => ['9812345678', 'same', '919000011111', false],
]);

it('starts the chat of a client who never wrote, without sending anything', function (string $who, string $point): void {
    Http::fake();
    $lead = clientAt($this, $point);
    $other = clientAt($this, 'sales only', 'Not theirs', '9000022222');
    Desk::as($this, $this->studio, $who);

    $this->get(Desk::APP.'/whatsapp/chats?lead='.$lead->url_reference)->assertOk()->assertSee('No WhatsApp chat with Asha Verma yet')->assertSee('Start WhatsApp chat');
    $chat = $this->postJson($this->wa.'/conversations/lead/'.$lead->public_id)->assertOk()->json('chat');
    expect($this->postJson($this->wa.'/conversations/lead/'.$lead->public_id)->assertOk()->json('chat'))->toBe($chat);
    $this->getJson($this->wa.'/conversations/'.$chat)->assertOk();
    $this->get(Desk::APP.'/whatsapp/chats?lead='.$other->url_reference)->assertNotFound();
    $this->postJson($this->wa.'/conversations/lead/'.$other->public_id)->assertForbidden();
    Http::assertNothingSent();

    DB::table('whatsapp_channels')->where('id', $this->channel->id)->update(['status' => 'disconnected']);
    DB::table('whatsapp_conversations')->where('tenant_id', $this->studio['tenant'])->delete();
    $this->postJson($this->wa.'/conversations/lead/'.$lead->public_id)->assertConflict()->assertJsonPath('message', 'No WhatsApp number of the company is connected.');
})->with([['bela', 'boq asked'], ['esha', 'boq given to Esha'], ['vik', 'visit scheduled'], ['lila', 'visit scheduled']]);

it('opens only the files and sends approved templates only in their own chats', function (): void {
    Http::fake(['*/messages' => Http::response(['messages' => [['id' => 'wamid.template']]])]);
    clientAt($this, 'boq given to Esha');
    $this->customerWrites($this->channel);
    $chat = $this->chatOf($this->channel)->public_id;
    $template = $this->whatsAppTemplate($this->channel);
    $send = fn () => $this->postJson($this->wa.'/conversations/'.$chat.'/template', ['template' => $template->public_id, 'values' => ['1' => 'Asha', '2' => 'Friday'], 'request_key' => (string) Str::uuid()]);
    Desk::as($this, $this->studio, 'ekta');
    $send()->assertNotFound();
    Http::assertNothingSent();
    Desk::as($this, $this->studio, 'esha');
    $send()->assertCreated();
    Http::assertSentCount(1);

    DB::table('whatsapp_messages')->where('tenant_id', $this->studio['tenant'])->where('direction', 'in')->update(['type' => 'image', 'media_state' => 'ready', 'media_mime' => 'image/jpeg', 'media_path' => 'missing.jpg']);
    $file = DB::table('whatsapp_messages')->where('tenant_id', $this->studio['tenant'])->where('direction', 'in')->value('public_id');
    $media = collect(app('router')->getRoutes())->first(fn ($route) => str_ends_with($route->getActionName(), 'ConversationController@media'))->uri();
    $open = fn () => $this->get(Desk::APP.'/'.str_replace('{message}', $file, $media));
    Desk::as($this, $this->studio, 'vik');
    $open()->assertNotFound();
    Desk::as($this, $this->studio, 'vera');
    $open()->assertForbidden();
});

it('never crosses to another company', function (): void {
    $lead = clientAt($this, 'boq given to Esha');
    $this->customerWrites($this->channel);
    $chat = $this->chatOf($this->channel)->public_id;
    $mine = $this->studio;
    $this->studio = Desk::studio($this);
    Desk::plan($this->studio, ['whatsapp_business_api' => true]);
    clientAt($this, 'boq given to Esha');
    foreach (['bela', 'esha', 'vik', 'lila'] as $who) {
        Desk::as($this, $this->studio, $who);
        $this->getJson($this->wa.'/conversations')->assertOk()->assertJsonCount(0, 'items');
        $this->getJson($this->wa.'/conversations/'.$chat)->assertNotFound();
        teamReply($this, $chat)->assertNotFound();
        $this->get(Desk::APP.'/whatsapp/chats?lead='.$lead->public_id)->assertNotFound();
        $this->postJson($this->wa.'/conversations/lead/'.$lead->public_id)->assertNotFound();
    }
    Desk::as($this, $mine, 'esha');
    $this->getJson($this->wa.'/conversations')->assertOk()->assertJsonCount(1, 'items');
});

it('is gone while the module is off, and tells them when a client answers', function (): void {
    Http::fake(['*/messages' => Http::response(['messages' => [['id' => 'wamid.one']]])]);
    clientAt($this, 'boq given to Esha');
    $this->customerWrites($this->channel);
    $bell = fn (string $who) => tap(Desk::as($this, $this->studio, $who), fn () => null) ?? $this->getJson(Desk::APP.'/notifications/feed')->assertOk();

    // A client who only wrote to Sales rings nobody on the BOQ team.
    $bell('esha')->assertDontSee('answered you on WhatsApp');
    teamReply($this, $this->chatOf($this->channel)->public_id)->assertCreated();
    $bell('esha')->assertDontSee('answered you on WhatsApp');
    $this->travel(1)->minutes();
    $this->customerWrites($this->channel, ['text' => ['body' => 'Yes please']]);
    $bell('esha')->assertSee('Asha Verma answered you on WhatsApp');
    $bell('bela')->assertDontSee('answered you on WhatsApp');
    $bell('ekta')->assertDontSee('answered you on WhatsApp');

    config(['whatsapp.enabled' => false]);
    Desk::as($this, $this->studio, 'esha');
    $this->get(Desk::APP.'/whatsapp/chats')->assertNotFound();
    $this->getJson($this->wa.'/conversations')->assertNotFound();
    $this->get(Desk::APP.'/boqs')->assertOk()->assertDontSee('/whatsapp/chats', false);
});
