<?php

use App\Domain\WhatsApp\BackgroundWork;
use App\Domain\WhatsApp\BridgeClient;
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

const QR_PICTURE = 'data:image/png;base64,aGVsbG8=';

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    $this->withCredentials();
    $this->company = $this->whatsAppCompany();
    $this->tenantId = (int) $this->company['tenant']->id;
    DB::table('plan_versions')->where('id', $this->company['plan']->latest_version_id)->update(['personal_whatsapp' => true]);
    $this->bridgeConfigured();
    $this->signIntoPanel($this->company['user']);
});

/** The bridge, with the state it would report. An answer of null means that it is switched off. */
function bridgeSays(array $session = ['state' => 'qr', 'qr' => QR_PICTURE], array $all = [], mixed $message = ['id' => 'sent-1']): void
{
    Http::fake(function ($request) use ($session, $all, $message) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            $path === '/sessions' => Http::response(['sessions' => $all]),
            str_ends_with($path, '/messages') => is_array($message) ? Http::response($message) : $message,
            $request->method() === 'DELETE' => Http::response(['removed' => true]),
            default => Http::response($session),
        };
    });
}

function linkRow(string $publicId): ?object
{
    return DB::table('whatsapp_channels')->where('public_id', $publicId)->first();
}

test('scanning the code connects the number', function () {
    bridgeSays();
    $id = $this->postJson($this->wa.'/connections/link', ['name' => 'Sales phone'])->assertCreated()
        ->assertJsonPath('data.type', 'qr')->assertJsonPath('data.status', 'connecting')->assertJsonMissingPath('data.verify_token')->json('data.public_id');
    $row = linkRow($id);
    Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request->url() === 'http://127.0.0.1:18095/sessions/'.$row->phone_number_id
        && BridgeClient::signed($request->header('X-Bridge-Time')[0], $request->header('X-Bridge-Signature')[0], 'PUT', '/sessions/'.$row->phone_number_id, ''));

    $answer = $this->getJson($this->wa.'/connections/'.$id.'/link')->assertOk()->assertJsonPath('data.state', 'qr')->assertJsonPath('data.qr', QR_PICTURE);
    expect($answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and(json_encode(linkRow($id)))->not->toContain('aGVsbG8');

    $this->bridgeCalls($row, 'device', ['state' => 'connected', 'phone' => '919000000009', 'name' => 'Ravi Studio'])->assertOk();
    $this->getJson($this->wa.'/connections/'.$id.'/link')->assertOk()->assertJsonPath('data.state', 'connected')->assertJsonPath('data.qr', null);
    $this->getJson($this->wa.'/connections/'.$id)->assertJsonPath('data.phone', '+91 90000 00009')->assertJsonPath('data.verified_name', 'Ravi Studio')->assertJsonPath('data.status', 'connected');
    $this->get('http://app.atelier.test/whatsapp/connections')->assertOk()->assertSee('QR link')->assertSee('+91 90000 00009')->assertDontSee('Test connection');
});

test('several phones can be connected side by side', function () {
    bridgeSays();
    foreach (['919000000001', '919000000002', '919000000003'] as $phone) {
        $id = $this->postJson($this->wa.'/connections/link', ['name' => 'Phone '.$phone])->assertCreated()->json('data.public_id');
        $this->bridgeCalls(linkRow($id), 'device', ['state' => 'connected', 'phone' => $phone])->assertOk();
    }
    expect(DB::table('whatsapp_channels')->where('tenant_id', $this->tenantId)->where('type', 'qr')->where('status', 'connected')->distinct()->count('phone'))->toBe(3);
    // One customer writes to two of them: one contact, two separate chats.
    foreach (DB::table('whatsapp_channels')->where('tenant_id', $this->tenantId)->orderBy('id')->limit(2)->get() as $row) {
        $this->customerWritesToPhone($row)->assertOk();
    }
    expect(DB::table('whatsapp_contacts')->where('tenant_id', $this->tenantId)->count())->toBe(1)
        ->and(DB::table('whatsapp_conversations')->where('tenant_id', $this->tenantId)->count())->toBe(2);
});

test('only managers with the plan and a running bridge can link a phone', function () {
    bridgeSays();
    $link = fn () => $this->postJson($this->wa.'/connections/link', ['name' => 'Phone']);
    $this->postJson($this->wa.'/connections/link', ['name' => ' '])->assertUnprocessable()->assertJsonValidationErrors('name');

    config(['whatsapp.bridge_secret' => 'short']);
    $link()->assertUnprocessable()->assertJsonPath('message', 'Linking with a QR code is not set up on this server.');
    $this->get('http://app.atelier.test/whatsapp/connections')->assertOk()->assertSee('Not set up on this server yet');
    $this->bridgeConfigured();

    DB::table('plan_versions')->where('id', $this->company['plan']->latest_version_id)->update(['personal_whatsapp' => false]);
    $link()->assertForbidden();
    $this->get('http://app.atelier.test/whatsapp/connections')->assertOk()->assertSee('Your plan does not include personal WhatsApp numbers.');
    DB::table('plan_versions')->where('id', $this->company['plan']->latest_version_id)->update(['personal_whatsapp' => true, 'whatsapp_business_api' => false]);
    $id = $link()->assertCreated()->json('data.public_id');

    $this->signIntoPanel($this->whatsAppMember($this->tenantId, 'sales'));
    $link()->assertForbidden();
    $this->getJson($this->wa.'/connections/'.$id.'/link')->assertForbidden();
    $this->postJson($this->wa.'/connections/'.$id.'/link')->assertForbidden();
});

test('a number of another company is never reachable', function () {
    bridgeSays();
    $other = $this->linkedChannel($this->whatsAppCompany());
    $this->getJson($this->wa.'/connections/'.$other->public_id.'/link')->assertNotFound();
    $this->postJson($this->wa.'/connections/'.$other->public_id.'/link')->assertNotFound();
    Http::assertNothingSent();
});

test('without an answer of the bridge no half-made number stays behind', function () {
    Http::fake(['*' => Http::failedConnection()]);
    $this->postJson($this->wa.'/connections/link', ['name' => 'Phone'])->assertUnprocessable()->assertJsonPath('message', BridgeClient::DOWN);
    expect(DB::table('whatsapp_channels')->where('tenant_id', $this->tenantId)->exists())->toBeFalse();
});

test('forged, old, foreign and repeated calls change nothing', function () {
    $row = $this->linkedChannel($this->company);
    $value = ['contacts' => [], 'messages' => [['id' => 'one', 'from' => '919812345678', 'type' => 'text', 'text' => ['body' => 'Hi']]]];
    $this->bridgeCalls($row, 'messages', $value, signature: 'sha256='.str_repeat('0', 64))->assertForbidden();
    $this->bridgeCalls($row, 'messages', $value, age: 301)->assertForbidden();
    $this->bridgeCalls($row, 'messages', $value, age: -330)->assertForbidden();
    $official = $this->whatsAppChannel($this->company);
    $this->bridgeCalls((object) ['phone_number_id' => (string) Str::ulid()], 'messages', $value)->assertNotFound();
    // A call for one number cannot put messages into another one.
    $this->bridgeCalls($row, 'messages', ['metadata' => ['phone_number_id' => $official->phone_number_id]] + $value)->assertOk();
    expect(DB::table('whatsapp_messages')->where('tenant_id', $this->tenantId)->count())->toBe(1)
        ->and($this->chatOf($row)->channel_id)->toBe($row->id);
    $this->bridgeCalls($row, 'messages', $value)->assertOk();
    expect(DB::table('whatsapp_messages')->where('tenant_id', $this->tenantId)->count())->toBe(1);

    config(['whatsapp.bridge_secret' => '']);
    $this->bridgeCalls($row, 'messages', $value)->assertNotFound();
});

test('a phone that is already connected is refused and unlinked again', function () {
    bridgeSays();
    $first = $this->linkedChannel($this->company);
    $id = $this->postJson($this->wa.'/connections/link', ['name' => 'Second'])->json('data.public_id');
    $second = linkRow($id);
    $this->bridgeCalls($second, 'device', ['state' => 'connected', 'phone' => '919000000009'])->assertOk();
    $this->getJson($this->wa.'/connections/'.$id.'/link')->assertJsonPath('data.state', 'refused')->assertJsonPath('data.message', 'This phone is already connected as Sales phone. Scan the code with another phone.');
    Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), $second->phone_number_id));

    // Reconnecting with a different phone does not quietly swap the number of a chat history.
    $this->bridgeCalls($first, 'device', ['state' => 'connected', 'phone' => '919000000055'])->assertOk();
    expect(linkRow($first->public_id))->phone->toBe('+91 90000 00009')->status->toBe('attention')->last_error->toContain('belongs to +91 90000 00009');
    // A new code clears the refusal.
    $this->postJson($this->wa.'/connections/'.$id.'/link')->assertOk();
    $this->getJson($this->wa.'/connections/'.$id.'/link')->assertJsonPath('data.state', 'qr');
});

test('a phone that comes back gets its earlier chats', function () {
    bridgeSays();
    $old = $this->linkedChannel($this->company);
    $this->customerWritesToPhone($old)->assertOk();
    $this->postJson($this->wa.'/connections/'.$old->public_id.'/disconnect')->assertOk()->assertJsonPath('data.status', 'disconnected');
    Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), $old->phone_number_id));

    $id = $this->postJson($this->wa.'/connections/link', ['name' => 'Back again'])->json('data.public_id');
    $new = linkRow($id);
    $this->bridgeCalls($new, 'device', ['state' => 'connected', 'phone' => '919000000009'])->assertOk();
    // The open panel still asks for the entry that has been joined.
    $this->getJson($this->wa.'/connections/'.$id.'/link')->assertOk()->assertJsonPath('data.state', 'connected')->assertJsonPath('data.channel', $old->public_id);
    expect(linkRow($id))->toBeNull()->and(linkRow($old->public_id))->phone_number_id->toBe($new->phone_number_id)->name->toBe('Back again')->status->toBe('connected');
    $this->customerWritesToPhone($new)->assertOk();
    expect(DB::table('whatsapp_messages')->where('conversation_id', $this->chatOf($old)->id)->count())->toBe(2);
});

test('a number that was never scanned disappears when it is disconnected', function () {
    bridgeSays();
    $id = $this->postJson($this->wa.'/connections/link', ['name' => 'Phone'])->json('data.public_id');
    $this->postJson($this->wa.'/connections/'.$id.'/disconnect')->assertOk()->assertExactJson(['data' => null]);
    expect(linkRow($id))->toBeNull();
});

test('a lost link says what to do, and a paused number stays paused through a short outage', function () {
    bridgeSays();
    $row = $this->linkedChannel($this->company);
    $status = fn () => DB::table('whatsapp_channels')->where('id', $row->id)->value('status');
    $this->bridgeCalls($row, 'device', ['state' => 'offline']);
    expect($status())->toBe('attention');
    $this->bridgeCalls($row, 'device', ['state' => 'connected', 'phone' => '919000000009']);
    expect($status())->toBe('connected');

    $this->postJson($this->wa.'/connections/'.$row->public_id.'/pause')->assertOk();
    $this->bridgeCalls($row, 'device', ['state' => 'offline']);
    $this->bridgeCalls($row, 'device', ['state' => 'connected', 'phone' => '919000000009']);
    expect($status())->toBe('paused');
    $this->bridgeCalls($row, 'device', ['state' => 'logged_out']);
    expect($status())->toBe('attention');
    $this->get('http://app.atelier.test/whatsapp/connections')->assertSee('scan the QR code again')->assertSee('data-wa-link="'.$row->public_id.'"', false);
});

test('a reply goes out at any time, once, and follows its receipts', function () {
    bridgeSays(message: ['id' => 'abc.m.1']);
    $row = $this->linkedChannel($this->company);
    $this->customerWritesToPhone($row);
    $chat = $this->chatOf($row);
    DB::table('whatsapp_conversations')->where('id', $chat->id)->update(['window_ends_at' => now()->subDays(3)]);
    $url = $this->wa.'/conversations/'.$chat->public_id;
    $body = ['kind' => 'reply', 'text' => 'Yes, until six.', 'request_key' => (string) Str::uuid()];
    $this->postJson($url.'/messages', $body)->assertCreated()->assertJsonPath('data.messages.1.status', 'sent')->assertJsonPath('data.messages.1.from_phone', false);
    $this->postJson($url.'/messages', $body)->assertCreated()->assertJsonCount(2, 'data.messages');
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request['type'] === 'text' && $request['to'] === '919812345678' && $request['text'] === 'Yes, until six.' && $request['ref'] !== '');

    $this->bridgeCalls($row, 'messages', ['statuses' => [['id' => 'abc.m.1', 'status' => 'read', 'timestamp' => (string) now()->timestamp]]])->assertOk();
    $this->getJson($url)->assertJsonPath('data.messages.1.status', 'read');
});

test('a failed reply can be sent again under the same reference', function () {
    $row = $this->linkedChannel($this->company);
    $this->customerWritesToPhone($row);
    $url = $this->wa.'/conversations/'.$this->chatOf($row)->public_id;
    $refs = [];
    Http::fake(function ($request) use (&$refs) {
        $refs[] = $request['ref'];

        return count($refs) === 1 ? Http::response(['code' => 'not_connected'], 409) : Http::response(['id' => 'abc.m.2']);
    });
    $message = $this->postJson($url.'/messages', ['kind' => 'reply', 'text' => 'Hi', 'request_key' => (string) Str::uuid()])->assertCreated()->json('data.messages.1');
    expect($message)->status->toBe('failed')->error->toContain('not connected')
        ->and(DB::table('whatsapp_channels')->where('id', $row->id)->value('status'))->toBe('connected');
    $this->postJson($url.'/messages/'.$message['id'].'/retry')->assertOk()->assertJsonPath('data.messages.1.status', 'sent');
    expect($refs)->toHaveCount(2)->and($refs[0])->toBe($refs[1]);
});

test('files travel both ways through the bridge', function () {
    $row = $this->linkedChannel($this->company);
    $png = UploadedFile::fake()->image('a.png', 20, 20)->getContent();
    Http::fake(['*/messages' => Http::response(['id' => 'abc.m.3']), '*/files/*' => Http::response($png, 200, ['X-File-Type' => 'image/png'])]);
    $this->customerWritesToPhone($row, ['id' => $row->phone_number_id.'.t.PIC', 'type' => 'image', 'image' => ['id' => $row->phone_number_id.'.t.PIC', 'mime_type' => 'image/png', 'caption' => 'My kitchen']]);
    $message = DB::table('whatsapp_messages')->where('tenant_id', $this->tenantId)->sole();
    Queue::assertPushedOn('whatsapp', DownloadMedia::class);
    app()->call([new DownloadMedia($this->tenantId, (int) $message->id), 'handle']);
    $this->get('http://app.atelier.test/whatsapp/media/'.$message->public_id)->assertOk()->assertHeader('Content-Type', 'image/png');

    $this->post($this->wa.'/conversations/'.$this->chatOf($row)->public_id.'/messages', ['kind' => 'reply', 'text' => 'Plan', 'request_key' => (string) Str::uuid(),
        'file' => UploadedFile::fake()->image('plan.png', 40, 40)], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.messages.1.status', 'sent');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/messages') && $request['type'] === 'image' && $request['text'] === 'Plan'
        && $request['file']['mime'] === 'image/png' && str_starts_with(base64_decode($request['file']['data']), "\x89PNG"));
});

test('a reply written on the phone shows up as such and marks the chat as read', function () {
    $row = $this->linkedChannel($this->company);
    $this->customerWritesToPhone($row);
    $echo = ['id' => $row->phone_number_id.'.m.ECHO', 'to' => '919812345678', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Typed on the phone']];
    foreach ([1, 2] as $ignored) {
        $this->bridgeCalls($row, 'message_echoes', ['message_echoes' => [$echo]])->assertOk();
    }
    $this->getJson($this->wa.'/conversations/'.$this->chatOf($row)->public_id)->assertJsonCount(2, 'data.messages')
        ->assertJsonPath('data.messages.1.text', 'Typed on the phone')->assertJsonPath('data.messages.1.from_phone', true)->assertJsonPath('data.messages.1.direction', 'out');
    expect($this->chatOf($row)->unread)->toBe(0);
});

test('templates, campaigns and Meta checks stay with official numbers', function () {
    bridgeSays();
    $row = $this->linkedChannel($this->company);
    $this->postJson($this->wa.'/connections/'.$row->public_id.'/test')->assertConflict();
    $this->postJson($this->wa.'/templates', ['channel' => $row->public_id, 'name' => 'visit', 'language' => 'en', 'category' => 'utility', 'body' => 'Hello, see you soon at the site.', 'request_key' => (string) Str::uuid()])->assertClientError();
    expect(DB::table('whatsapp_templates')->where('tenant_id', $this->tenantId)->exists())->toBeFalse();
    foreach (['/whatsapp/templates/create', '/whatsapp/campaigns/create'] as $path) {
        $this->get('http://app.atelier.test'.$path)->assertOk()->assertDontSee('Sales phone');
    }
    $this->get('http://app.atelier.test/whatsapp/chats')->assertOk()->assertSee('Sales phone');
    $official = $this->whatsAppChannel($this->company);
    $this->postJson($this->wa.'/connections/'.$official->public_id.'/link')->assertConflict();
});

test('the regular check finds silent failures and cleans up links nobody wants', function () {
    $lost = $this->linkedChannel($this->company, ['checked_at' => null]);
    $back = $this->linkedChannel($this->company, ['checked_at' => null, 'status' => 'attention', 'phone' => '+91 90000 00010']);
    $gone = $this->linkedChannel($this->company, ['status' => 'disconnected', 'phone' => '+91 90000 00011']);
    bridgeSays(all: [['id' => $back->phone_number_id, 'state' => 'connected'], ['id' => $gone->phone_number_id, 'state' => 'connected'], ['id' => '01ORPHAN00000000000000000A', 'state' => 'connected'],
        ['id' => '01UNSCANNED0000000000000A', 'state' => 'expired', 'linked' => false]]);
    app(BackgroundWork::class)->run();
    expect(linkRow($lost->public_id))->status->toBe('attention')->last_error->toContain('no longer known')
        ->and(linkRow($back->public_id))->status->toBe('connected')->last_error->toBeNull();
    Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), $gone->phone_number_id));
    // A code nobody scanned is cleaned up. A working phone this database does not know stays linked: see ImportantFixesWhatsAppTest.
    Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '01UNSCANNED0000000000000A'));
    Http::assertNotSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '01ORPHAN00000000000000000A'));
    Http::assertNotSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), $back->phone_number_id));
    expect(BackgroundWork::due())->toBeFalse();
});
