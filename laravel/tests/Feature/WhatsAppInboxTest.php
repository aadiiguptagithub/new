<?php

use App\Domain\WhatsApp\Jobs\DownloadMedia;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\WhatsAppFixture;

uses(DatabaseTransactions::class, PanelSession::class, EntitlementFixture::class, WhatsAppFixture::class);

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    $this->withCredentials();
    $this->company = $this->whatsAppCompany();
    $this->channel = $this->whatsAppChannel($this->company);
    $this->signIntoPanel($this->company['user']);
});

function metaTakesMessages(string $wamid = 'wamid.sent-1'): void
{
    Http::fake(['*/messages' => Http::response(['messages' => [['id' => $wamid]]]), '*/media' => Http::response(['id' => 'media-77'])]);
}

test('a signed message opens one chat, a repeated or unsigned one changes nothing', function () {
    $this->customerWrites($this->channel, ['id' => 'wamid.same'])->assertOk()->assertJsonPath('received', true);
    $this->customerWrites($this->channel, ['id' => 'wamid.same'])->assertOk();
    $this->metaCalls($this->channel, ['messages' => [['id' => 'wamid.forged', 'from' => '919812345678', 'type' => 'text', 'text' => ['body' => 'x']]]], secret: 'wrong')->assertForbidden();
    expect(DB::table('whatsapp_messages')->where('tenant_id', $this->company['tenant']->id)->count())->toBe(1);

    $list = $this->getJson($this->wa.'/conversations')->assertOk()->assertJsonCount(1, 'items')
        ->assertJsonPath('items.0.contact_name', 'Asha Verma')->assertJsonPath('items.0.phone', '+91 98123 45678')->assertJsonPath('items.0.unread', 1)
        ->assertJsonPath('items.0.lead_state', 'undecided')->assertJsonPath('counts.unassigned', 1)->assertJsonPath('counts.unread', 1);
    $id = $list->json('items.0.public_id');
    $this->getJson($this->wa.'/conversations/'.$id)->assertOk()->assertJsonPath('data.messages.0.text', 'Hello, do you do full homes?')->assertJsonPath('data.opted_out', false);
    $this->postJson($this->wa.'/conversations/'.$id.'/read')->assertOk();
    $this->getJson($this->wa.'/conversations?filter=unread')->assertJsonCount(0, 'items');
    $this->getJson($this->wa.'/conversations?search=full%20homes')->assertJsonCount(1, 'items');
    $this->getJson($this->wa.'/conversations?search=98123')->assertJsonCount(1, 'items');
    $this->getJson($this->wa.'/conversations?search=nobody')->assertJsonCount(0, 'items');
});

test('the feed answers cheaply until something changes', function () {
    $this->customerWrites($this->channel);
    $first = $this->getJson($this->wa.'/conversations/feed')->assertOk()->assertJsonPath('changed', true)->json('version');
    $this->getJson($this->wa.'/conversations/feed?version='.$first)->assertOk()->assertExactJson(['version' => $first, 'changed' => false]);
    $this->customerWrites($this->channel, ['text' => ['body' => 'Second']]);
    $chat = $this->chatOf($this->channel);
    $this->getJson($this->wa.'/conversations/feed?version='.$first.'&chat='.$chat->public_id)->assertJsonPath('changed', true)->assertJsonPath('chat.messages.1.text', 'Second');
});

test('a reply is sent once, however often the same request arrives, and follows its delivery reports', function () {
    metaTakesMessages();
    $this->customerWrites($this->channel);
    $chat = $this->chatOf($this->channel);
    $body = ['kind' => 'reply', 'text' => 'Yes, we do.', 'request_key' => (string) Str::uuid()];
    $this->postJson($this->wa.'/conversations/'.$chat->public_id.'/messages', $body)->assertCreated()->assertJsonPath('data.messages.1.status', 'sent')->assertJsonPath('data.messages.1.author', $this->company['user']->name);
    $this->postJson($this->wa.'/conversations/'.$chat->public_id.'/messages', $body)->assertCreated()->assertJsonCount(2, 'data.messages');
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request['to'] === '919812345678' && $request['text']['body'] === 'Yes, we do.' && $request->hasHeader('Authorization', 'Bearer EAAG-fixture-token-000000'));

    foreach (['read', 'delivered'] as $status) {
        $this->metaCalls($this->channel, ['statuses' => [['id' => 'wamid.sent-1', 'status' => $status, 'timestamp' => (string) now()->timestamp]]])->assertOk();
    }
    // "Delivered" arrived late and does not take "read" away.
    $this->getJson($this->wa.'/conversations/'.$chat->public_id)->assertJsonPath('data.messages.1.status', 'read');
});

test('a refused message shows why and can be sent once more', function () {
    Http::fakeSequence()->push(['error' => ['code' => 131026, 'message' => 'Undeliverable']], 400)->push(['messages' => [['id' => 'wamid.second']]]);
    $this->customerWrites($this->channel);
    $url = $this->wa.'/conversations/'.$this->chatOf($this->channel)->public_id;
    $message = $this->postJson($url.'/messages', ['kind' => 'reply', 'text' => 'Hi', 'request_key' => (string) Str::uuid()])->assertCreated()->json('data.messages.1');
    expect($message['status'])->toBe('failed')->and($message['error'])->toContain('may not be on WhatsApp')->and($message['can_retry'])->toBeTrue();
    $this->postJson($url.'/messages/'.$message['id'].'/retry')->assertOk()->assertJsonPath('data.messages.1.status', 'sent')->assertJsonCount(2, 'data.messages');
    $this->postJson($url.'/messages/'.$message['id'].'/retry')->assertConflict();
});

test('a dead token stops the number and says so', function () {
    Http::fake(['*' => Http::response(['error' => ['code' => 190, 'message' => 'expired']], 401)]);
    $this->customerWrites($this->channel);
    $url = $this->wa.'/conversations/'.$this->chatOf($this->channel)->public_id.'/messages';
    $this->postJson($url, ['kind' => 'reply', 'text' => 'Hi', 'request_key' => (string) Str::uuid()])->assertCreated()->assertJsonPath('data.messages.1.status', 'failed');
    expect(DB::table('whatsapp_channels')->where('id', $this->channel->id)->value('status'))->toBe('attention');
    $this->postJson($url, ['kind' => 'reply', 'text' => 'Hi', 'request_key' => (string) Str::uuid()])->assertConflict();
});

test('after 24 hours only notes and templates go through', function () {
    metaTakesMessages();
    $template = $this->whatsAppTemplate($this->channel);
    $this->customerWrites($this->channel);
    $chat = $this->chatOf($this->channel);
    DB::table('whatsapp_conversations')->where('id', $chat->id)->update(['window_ends_at' => now()->subMinute()]);
    $url = $this->wa.'/conversations/'.$chat->public_id;
    $this->postJson($url.'/messages', ['kind' => 'reply', 'text' => 'Hi', 'request_key' => (string) Str::uuid()])->assertConflict();
    $this->postJson($url.'/messages', ['kind' => 'note', 'text' => 'Call on Monday', 'request_key' => (string) Str::uuid()])->assertCreated()->assertJsonPath('data.messages.1.direction', 'note');
    Http::assertNothingSent();

    $this->postJson($url.'/template', ['template' => $template->public_id, 'values' => ['1' => 'Asha'], 'request_key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('values.2');
    $this->postJson($url.'/template', ['template' => $template->public_id, 'values' => ['1' => 'Asha', '2' => 'Monday'], 'request_key' => (string) Str::uuid()])
        ->assertCreated()->assertJsonPath('data.messages.2.text', 'Hello Asha, your visit is on Monday as planned.');
    Http::assertSent(fn ($request) => $request['template']['name'] === $template->name && $request['template']['components'][0]['parameters'][1]['text'] === 'Monday');
});

test('files are checked by content, kept privately and shown only to people of the number', function () {
    metaTakesMessages();
    $this->customerWrites($this->channel);
    $url = $this->wa.'/conversations/'.$this->chatOf($this->channel)->public_id.'/messages';
    $send = fn (UploadedFile $file) => $this->post($url, ['kind' => 'reply', 'text' => 'Plan', 'request_key' => (string) Str::uuid(), 'file' => $file], ['Accept' => 'application/json']);
    $send(UploadedFile::fake()->createWithContent('plan.png', '<?php echo 1;'))->assertUnprocessable()->assertJsonValidationErrors('file');
    $message = $send(UploadedFile::fake()->image('plan.png', 40, 40))->assertCreated()->assertJsonPath('data.messages.1.type', 'image')->json('data.messages.1');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/messages') && $request['image'] === ['id' => 'media-77', 'caption' => 'Plan']);

    $file = 'http://app.atelier.test/whatsapp/media/'.$message['id'];
    $answer = $this->get($file)->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($answer->headers->get('Content-Disposition'))->toStartWith('inline')
        ->and($this->get($file.'?download=1')->headers->get('Content-Disposition'))->toStartWith('attachment');
    $this->signIntoPanel($this->whatsAppMember((int) $this->company['tenant']->id, 'sales'));
    $this->get($file)->assertNotFound();
});

test('a photo from a customer is fetched from Meta only and then shown', function () {
    $this->customerWrites($this->channel, ['type' => 'image', 'image' => ['id' => 'media-1', 'mime_type' => 'image/png', 'caption' => 'My kitchen']]);
    $message = DB::table('whatsapp_messages')->where('tenant_id', $this->company['tenant']->id)->first();
    expect($message->media_state)->toBe('pending');
    Queue::assertPushedOn('whatsapp', DownloadMedia::class);
    $run = fn () => app()->call([new DownloadMedia((int) $message->tenant_id, (int) $message->id), 'handle']);

    $png = UploadedFile::fake()->image('a.png', 20, 20)->getContent();
    Http::fake(['graph.facebook.com/*' => Http::response(['url' => 'https://lookaside.fbsbx.com/file', 'mime_type' => 'image/png', 'file_size' => strlen($png)]), 'lookaside.fbsbx.com/*' => Http::response($png)]);
    $run();
    expect(DB::table('whatsapp_messages')->where('id', $message->id)->value('media_state'))->toBe('ready');
    $this->get('http://app.atelier.test/whatsapp/media/'.$message->public_id)->assertOk();
});

test('a file address outside Meta is never opened', function () {
    $this->customerWrites($this->channel, ['type' => 'image', 'image' => ['id' => 'media-1', 'mime_type' => 'image/png']]);
    $message = DB::table('whatsapp_messages')->where('tenant_id', $this->company['tenant']->id)->first();
    Http::fake(['graph.facebook.com/*' => Http::response(['url' => 'https://internal.example/file', 'mime_type' => 'image/png'])]);
    app()->call([new DownloadMedia((int) $message->tenant_id, (int) $message->id), 'handle']);
    expect(DB::table('whatsapp_messages')->where('id', $message->id)->value('media_state'))->toBe('failed');
    Http::assertSentCount(1);
});

test('a contact becomes a lead, changes stage, and can be marked as not a lead', function () {
    $this->customerWrites($this->channel);
    $url = $this->wa.'/conversations/'.$this->chatOf($this->channel)->public_id;
    $this->postJson($url.'/lead', ['name' => 'Asha V', 'requirement' => '3 BHK', 'request_key' => (string) Str::uuid()])->assertCreated()
        ->assertJsonPath('data.lead_state', 'lead')->assertJsonPath('data.lead.requirement', '3 BHK')->assertJsonPath('data.contact_name', 'Asha V');
    $lead = DB::table('leads')->where('tenant_id', $this->company['tenant']->id)->sole();
    expect($lead->source)->toBe('whatsapp');
    $this->postJson($url.'/lead', ['name' => 'Again', 'request_key' => (string) Str::uuid()])->assertConflict();

    $stage = DB::table('lead_statuses')->where('tenant_id', $this->company['tenant']->id)->where('id', '<>', $lead->status_id)->orderBy('id')->first();
    $this->patchJson($url, ['stage' => $stage->public_id, 'priority' => 'high', 'assignee' => $this->company['membership']->public_id])->assertOk()
        ->assertJsonPath('data.stage.public_id', $stage->public_id)->assertJsonPath('data.priority', 'high')->assertJsonPath('data.assignee.public_id', $this->company['membership']->public_id);
    $this->patchJson($url, ['not_lead' => true])->assertOk()->assertJsonPath('data.lead_state', 'not_lead');
    expect(DB::table('leads')->where('id', $lead->id)->exists())->toBeTrue();
});

test('a number set to add leads by itself does so once per contact', function () {
    DB::table('whatsapp_channels')->where('id', $this->channel->id)->update(['lead_mode' => 'auto']);
    $this->customerWrites($this->channel);
    $this->customerWrites($this->channel, ['text' => ['body' => 'Hello again']]);
    expect(DB::table('leads')->where('tenant_id', $this->company['tenant']->id)->count())->toBe(1);
});

test('STOP takes a contact out of marketing and START brings them back', function () {
    $contact = fn () => DB::table('whatsapp_contacts')->where('tenant_id', $this->company['tenant']->id)->value('opted_out_at');
    $this->customerWrites($this->channel, ['text' => ['body' => 'Stop.']]);
    expect($contact())->not->toBeNull();
    $this->customerWrites($this->channel, ['text' => ['body' => 'START']]);
    expect($contact())->toBeNull();
});

test('a teammate sees only chats of shared numbers and only their own leads', function () {
    $sales = $this->whatsAppMember((int) $this->company['tenant']->id, 'sales');
    $member = DB::table('memberships')->where('user_id', $sales->id)->first();
    $this->customerWrites($this->channel);
    $chat = $this->chatOf($this->channel);
    $url = $this->wa.'/conversations/'.$chat->public_id;
    $this->patchJson($url, ['assignee' => $member->public_id])->assertUnprocessable()->assertJsonValidationErrors('assignee');
    $this->postJson($url.'/lead', ['name' => 'Asha', 'assignee' => $this->company['membership']->public_id, 'request_key' => (string) Str::uuid()])->assertCreated();

    $this->signIntoPanel($sales);
    $this->getJson($this->wa.'/conversations')->assertOk()->assertJsonCount(0, 'items');
    $this->getJson($url)->assertNotFound();
    DB::table('whatsapp_channel_members')->insert(['tenant_id' => $this->company['tenant']->id, 'channel_id' => $this->channel->id, 'membership_id' => $member->id]);
    $this->getJson($url)->assertOk()->assertJsonPath('data.lead_state', 'lead')->assertJsonPath('data.lead', null)->assertJsonPath('data.stage', null);
    $stage = DB::table('lead_statuses')->where('tenant_id', $this->company['tenant']->id)->value('public_id');
    $this->patchJson($url, ['stage' => $stage])->assertConflict();
});

test('someone who hides the phone number can still be answered', function () {
    metaTakesMessages();
    $this->metaCalls($this->channel, ['contacts' => [['user_id' => 'IN.555', 'profile' => ['name' => 'Ishaan', 'username' => 'ishaan.designs']]],
        'messages' => [['id' => 'wamid.u1', 'from_user_id' => 'IN.555', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Hi']]]])->assertOk();
    $chat = $this->chatOf($this->channel);
    $this->postJson($this->wa.'/conversations/'.$chat->public_id.'/messages', ['kind' => 'reply', 'text' => 'Hello', 'request_key' => (string) Str::uuid()])
        ->assertCreated()->assertJsonPath('data.phone', null)->assertJsonPath('data.username', 'ishaan.designs');
    Http::assertSent(fn ($request) => $request['recipient'] === 'IN.555' && ! isset($request['to']));
});
