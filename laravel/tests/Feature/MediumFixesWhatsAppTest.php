<?php

// The "should be fixed" faults of the test of 29 December 2026, part 3: what the bell and an email say about WhatsApp,
// new work of an old client, two studios on one Meta app, a suspended company, and everything that must not get lost.

use App\Domain\Platform\Actions\EmailTemplates;
use App\Domain\WhatsApp\BackgroundWork;
use App\Domain\WhatsApp\Channels;
use App\Domain\WhatsApp\Jobs\AddChatLead;
use App\Domain\WhatsApp\Jobs\SendCampaignBatch;
use App\Domain\WhatsApp\LeadLink;
use App\Domain\WhatsApp\LinkedNumbers;
use App\Domain\WhatsApp\StoppedNumbers;
use App\Domain\WhatsApp\WebhookInbox;
use App\Support\ChannelAlerts;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\WhatsAppFixture;

uses(DatabaseTransactions::class, PanelSession::class, EntitlementFixture::class, WhatsAppFixture::class);

const WAFIX_APP = 'http://app.atelier.test';

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    $this->withCredentials();
    $this->company = $this->whatsAppCompany();
    $this->tenantId = (int) $this->company['tenant']->id;
    $this->channel = $this->whatsAppChannel($this->company);
    $this->signIntoPanel($this->company['user']);
});

/** What the bell lists for a member. */
function wafixBell(int $tenantId, int $userId): array
{
    $membership = DB::table('memberships')->where('tenant_id', $tenantId)->where('user_id', $userId)->first(['id', 'id as membership_id', 'tenant_id', 'role', 'status', 'user_id']);

    return app(ChannelAlerts::class)->for($membership, $userId);
}

/** The access of a number, sealed with the key of another server. */
function wafixForeignSecrets(): string
{
    return (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString(json_encode(['access_token' => 'EAAG-old', 'app_secret' => 'fixtureappsecret0001']));
}

// ---------------------------------------------------------------------------------------------------------------------
// The bell

test('an unread chat rings for the person it belongs to and for nobody else', function (string $owner, bool $shared, bool $rings) {
    $mate = $this->whatsAppMember($this->tenantId, 'sales');
    $mateId = (int) DB::table('memberships')->where('user_id', $mate->id)->value('id');
    if ($shared) {
        DB::table('whatsapp_channel_members')->insert(['tenant_id' => $this->tenantId, 'channel_id' => $this->channel->id, 'membership_id' => $mateId]);
    }
    $this->customerWrites($this->channel);
    DB::table('whatsapp_conversations')->where('id', $this->chatOf($this->channel)->id)
        ->update(['assignee_id' => ['nobody' => null, 'mate' => $mateId, 'owner' => $this->company['membership']->id][$owner]]);

    expect(array_column(wafixBell($this->tenantId, $mate->id), 'title'))->toBe($rings ? ['Asha Verma wrote on WhatsApp'] : []);
})->with([
    'nobody has it, the number is shared' => ['nobody', true, true],
    'it is their own' => ['mate', true, true],
    'a colleague has it' => ['owner', true, false],
    'the number is not shared with them' => ['nobody', false, false],
    'their own, but the number was taken from them' => ['mate', false, false],
]);

test('the bell stops as soon as the chat is read, and counts what waits', function () {
    $this->customerWrites($this->channel);
    $this->customerWrites($this->channel, ['text' => ['body' => 'Are you there?']]);
    $chat = $this->chatOf($this->channel);
    $this->getJson(WAFIX_APP.'/notifications/feed')->assertOk()->assertSee('Asha Verma wrote on WhatsApp')->assertSee('2 messages wait for an answer')
        ->assertDontSee('Are you there?');
    $this->get(WAFIX_APP.'/notifications')->assertOk()->assertSee('data-channel-alerts', false)->assertSee('Asha Verma wrote on WhatsApp')->assertSee('chat='.$chat->public_id, false);

    $this->postJson($this->wa.'/conversations/'.$chat->public_id.'/read')->assertOk();
    $this->getJson(WAFIX_APP.'/notifications/feed')->assertOk()->assertDontSee('wrote on WhatsApp');
    $this->get(WAFIX_APP.'/notifications')->assertOk()->assertDontSee('data-channel-alerts', false)->assertDontSee('wrote on WhatsApp');
});

test('many unread chats are three lines and one link to the rest', function (int $chats, int $lines, bool $rest) {
    for ($i = 1; $i <= $chats; $i++) {
        $this->customerWrites($this->channel, [], '91981234500'.$i, 'Client '.$i);
    }
    $titles = array_column(wafixBell($this->tenantId, $this->company['user']->id), 'title');
    expect($titles)->toHaveCount($lines)->and(in_array('More unread WhatsApp chats', $titles, true))->toBe($rest);
})->with([[1, 1, false], [3, 3, false], [4, 4, true], [6, 4, true]]);

test('a message that did not arrive is told to its author only', function (string $status, int $hoursAgo, bool $campaign, bool $told) {
    $mate = $this->whatsAppMember($this->tenantId, 'admin');
    $this->customerWrites($this->channel);
    $chat = $this->chatOf($this->channel);
    DB::table('whatsapp_conversations')->where('id', $chat->id)->update(['unread' => 0]);
    $campaignId = $campaign ? DB::table('whatsapp_campaigns')->insertGetId(['public_id' => (string) Str::ulid(), 'tenant_id' => $this->tenantId, 'channel_id' => $this->channel->id,
        'name' => 'Diwali', 'status' => 'completed', 'content' => '{}', 'variables' => '{}', 'audience' => 'all', 'consent_at' => now(), 'request_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]) : null;
    DB::table('whatsapp_messages')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $this->tenantId, 'conversation_id' => $chat->id, 'direction' => 'out', 'type' => 'text', 'body' => 'Hi',
        'status' => $status, 'error' => 'This number may not be on WhatsApp.', 'author_id' => $this->company['user']->id, 'campaign_id' => $campaignId,
        'sent_at' => now()->subHours($hoursAgo), 'created_at' => now(), 'updated_at' => now()]);

    expect(array_column(wafixBell($this->tenantId, $this->company['user']->id), 'title'))->toBe($told ? ['Your message to Asha Verma was not sent'] : [])
        ->and(wafixBell($this->tenantId, $mate->id))->toBe([]);
})->with([
    'refused today' => ['failed', 1, false, true],
    'refused three days ago' => ['failed', 72, false, false],
    'sent' => ['sent', 1, false, false],
    'part of a campaign' => ['failed', 1, true, false],
]);

test('a stopped number is told to whoever runs the workspace', function (string $role, string $status, bool $told) {
    DB::table('whatsapp_channels')->where('id', $this->channel->id)->update(['status' => $status, 'last_error' => 'Meta refused the token.', 'updated_at' => now()]);
    $user = $role === 'owner' ? $this->company['user'] : $this->whatsAppMember($this->tenantId, $role);

    $bell = wafixBell($this->tenantId, $user->id);
    expect(array_column($bell, 'title'))->toBe($told ? ['WhatsApp number Studio main stopped'] : []);
    if ($told) {
        expect($bell[0])->toMatchArray(['urgent' => true, 'alert' => true, 'meta' => 'Meta refused the token.']);
    }
})->with([
    ['owner', 'attention', true], ['manager', 'attention', false], ['sales', 'attention', false], ['viewer', 'attention', false],
    ['owner', 'connected', false], ['owner', 'paused', false], ['owner', 'disconnected', false],
]);

// ---------------------------------------------------------------------------------------------------------------------
// The email about a stopped number

test('the owner gets one email when a number stays stopped', function (string $status, int $minutesAgo, bool $sent) {
    DB::table('whatsapp_channels')->where('id', $this->channel->id)->update(['status' => $status, 'last_error' => 'The phone removed this link.', 'updated_at' => now()->subMinutes($minutesAgo)]);
    StoppedNumbers::tellOwners();
    StoppedNumbers::tellOwners();

    $mails = DB::table('saas_email_outbox')->where('tenant_id', $this->tenantId)->where('template', 'whatsapp-stopped')->get();
    expect($mails)->toHaveCount($sent ? 1 : 0);
    if ($sent) {
        $text = EmailTemplates::render(EmailTemplates::DEFAULTS['whatsapp-stopped']['body'], json_decode($mails[0]->bindings, true) + ['company' => 'Studio']);
        expect($text)->toContain('Studio main')->toContain('The phone removed this link.')->not->toContain('{{');
    }
})->with([
    'a short break' => ['attention', 5, false],
    'half an hour' => ['attention', 31, true],
    'some hours' => ['attention', 600, true],
    'an old fault' => ['attention', 60 * 30, false],
    'works' => ['connected', 60, false],
    'paused by hand' => ['paused', 60, false],
    'disconnected by hand' => ['disconnected', 60, false],
]);

test('a number that keeps breaking sends one email a day', function () {
    $this->travelTo(now()->startOfDay()->addHours(9));
    foreach ([0, 2, 4] as $hour) {
        DB::table('whatsapp_channels')->where('id', $this->channel->id)->update(['status' => 'attention', 'updated_at' => now()->addHours($hour)]);
        $this->travel($hour + 1)->hours();
        StoppedNumbers::tellOwners();
        $this->travelBack();
        $this->travelTo(now()->startOfDay()->addHours(9));
    }
    expect(DB::table('saas_email_outbox')->where('tenant_id', $this->tenantId)->where('template', 'whatsapp-stopped')->count())->toBe(1);
});

test('a suspended company gets no email about its numbers', function () {
    DB::table('whatsapp_channels')->where('id', $this->channel->id)->update(['status' => 'attention', 'updated_at' => now()->subHour()]);
    DB::table('tenants')->where('id', $this->tenantId)->update(['status' => 'suspended']);
    StoppedNumbers::tellOwners();
    expect(DB::table('saas_email_outbox')->where('tenant_id', $this->tenantId)->where('template', 'whatsapp-stopped')->exists())->toBeFalse();
});

// ---------------------------------------------------------------------------------------------------------------------
// New work of an old client

test('a client whose work was won can become a new lead from the chat', function (string $before, int $status) {
    $this->customerWrites($this->channel);
    $chat = $this->chatOf($this->channel);
    $url = $this->wa.'/conversations/'.$chat->public_id;
    $body = fn (): array => ['name' => 'Asha Verma', 'phone' => '+919812345678', 'requirement' => 'Office interior', 'request_key' => (string) Str::uuid()];
    if ($before !== 'undecided') {
        $this->postJson($url.'/lead', $body())->assertCreated();
    }
    $first = DB::table('whatsapp_contacts')->where('id', $chat->contact_id)->value('lead_id');
    if ($before === 'won') {
        // Only the conversion itself matters here, not the quotation and project behind it.
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('lead_conversions')->insert(['tenant_id' => $this->tenantId, 'public_id' => (string) Str::ulid(), 'lead_id' => $first, 'client_id' => 1, 'quotation_id' => 1, 'project_id' => 1,
            'payload_hash' => str_repeat('a', 64), 'quotation_hash' => str_repeat('b', 64), 'lead_snapshot' => '{}', 'response' => '{}', 'created_by' => $this->company['user']->id, 'created_at' => now()]);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }
    $this->getJson($url)->assertOk()->assertJsonPath('data.lead_won', $before === 'won');

    $this->postJson($url.'/lead', $body())->assertStatus($status);
    $now = DB::table('whatsapp_contacts')->where('id', $chat->contact_id)->value('lead_id');
    if ($before === 'won') {
        expect($now)->not->toBe($first)->and(DB::table('leads')->where('tenant_id', $this->tenantId)->count())->toBe(2);
        // The new lead is open, so there is nothing to add a third time.
        $this->postJson($url.'/lead', $body())->assertConflict();
        $this->getJson($url)->assertJsonPath('data.lead_won', false);
    }
})->with(['a new contact' => ['undecided', 201], 'an open lead' => ['open', 409], 'work that was won' => ['won', 201]]);

// ---------------------------------------------------------------------------------------------------------------------
// Two studios on one Meta app

/** A second studio with a number on the same Meta app. */
function wafixNeighbour(object $case, array $fields = [], ?string $secret = 'fixtureappsecret0001'): object
{
    return (function () use ($fields, $secret): object {
        $other = $this->whatsAppCompany();

        return $this->whatsAppChannel($other, $fields + ['name' => 'Second studio', 'phone' => '+91 90000 00002',
            'credentials_encrypted' => Crypt::encryptString(json_encode(['access_token' => 'EAAG-second', 'app_secret' => $secret, 'verify_token' => 'x']))]);
    })->call($case);
}

test('a message for a number of another studio on the same app reaches that studio only', function (array $fields, ?string $secret, bool $arrives) {
    $second = wafixNeighbour($this, $fields, $secret);
    // Meta calls the one address it knows, that of the first studio.
    $value = ['metadata' => ['phone_number_id' => $second->phone_number_id], 'contacts' => [['wa_id' => '919812345678', 'profile' => ['name' => 'Asha Verma']]],
        'messages' => [['id' => 'wamid.second', 'from' => '919812345678', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'For the second studio']]]];
    $this->metaCalls($this->channel, $value)->assertOk();
    $this->metaCalls($this->channel, $value)->assertOk();

    expect(DB::table('whatsapp_messages')->where('tenant_id', $second->tenant_id)->pluck('body')->all())->toBe($arrives ? ['For the second studio'] : [])
        ->and(DB::table('whatsapp_messages')->where('tenant_id', $this->tenantId)->count())->toBe(0)
        ->and(DB::table('whatsapp_contacts')->where('tenant_id', $this->tenantId)->count())->toBe(0);
})->with([
    'same app and secret' => [[], 'fixtureappsecret0001', true],
    'the app of the other studio has another secret' => [[], 'someothersecret00001', false],
    'another app' => [['app_id' => '700000000002'], 'fixtureappsecret0001', false],
    'the number was disconnected' => [['status' => 'disconnected'], 'fixtureappsecret0001', false],
]);

test('a message for the own number never goes to the other studio', function () {
    $second = wafixNeighbour($this);
    $this->customerWrites($this->channel)->assertOk();
    expect(DB::table('whatsapp_messages')->where('tenant_id', $this->tenantId)->count())->toBe(1)
        ->and(DB::table('whatsapp_messages')->where('tenant_id', $second->tenant_id)->count())->toBe(0);
});

test('a call is accepted with the secret of any number of this company on the app, never with that of another company', function (string $signedWith, int $status) {
    DB::table('whatsapp_channels')->where('id', $this->channel->id)->update(['credentials_encrypted' => Crypt::encryptString(json_encode(['access_token' => 'a', 'app_secret' => 'the-old-secret']))]);
    $this->whatsAppChannel($this->company, ['name' => 'Newer number', 'phone' => '+91 90000 00003', 'is_default' => false,
        'credentials_encrypted' => Crypt::encryptString(json_encode(['access_token' => 'b', 'app_secret' => 'the-new-secret']))]);
    wafixNeighbour($this, [], 'neighbour-secret');

    $this->metaCalls($this->channel, ['messages' => []], secret: $signedWith)->assertStatus($status);
})->with(['its own' => ['the-old-secret', 200], 'of the newer number' => ['the-new-secret', 200], 'of the other company' => ['neighbour-secret', 403], 'made up' => ['nonsense', 403]]);

// ---------------------------------------------------------------------------------------------------------------------
// A suspended company

test('messages that arrive while a company is suspended are there when it comes back', function (string $kind) {
    $channel = $kind === 'qr' ? $this->linkedChannel($this->company) : $this->channel;
    $write = fn (string $words) => $kind === 'qr'
        ? $this->customerWritesToPhone($channel, ['text' => ['body' => $words]])
        : $this->customerWrites($channel, ['text' => ['body' => $words]]);
    DB::table('tenants')->where('id', $this->tenantId)->update(['status' => 'suspended']);
    $write('First')->assertOk();
    $write('Second')->assertOk();
    app(BackgroundWork::class)->run();
    expect(DB::table('whatsapp_messages')->where('tenant_id', $this->tenantId)->count())->toBe(0)
        ->and(WebhookInbox::due()->where('tenant_id', $this->tenantId)->count())->toBe(0);

    DB::table('tenants')->where('id', $this->tenantId)->update(['status' => 'active']);
    expect(BackgroundWork::due())->toBeTrue();
    app(BackgroundWork::class)->run();
    expect(DB::table('whatsapp_messages')->where('tenant_id', $this->tenantId)->orderBy('id')->pluck('body')->all())->toBe(['First', 'Second'])
        ->and(DB::table('whatsapp_webhook_receipts')->where('tenant_id', $this->tenantId)->where('status', 'pending')->count())->toBe(0);
})->with(['official', 'qr']);

test('what waits for a suspended company is kept for 60 days', function (string $status, int $days, bool $kept) {
    DB::table('tenants')->where('id', $this->tenantId)->update(['status' => 'suspended']);
    DB::table('whatsapp_webhook_receipts')->insert(['tenant_id' => $this->tenantId, 'channel_id' => $this->channel->id, 'digest' => str_repeat('a', 64), 'payload' => '{}',
        'status' => $status, 'available_at' => now(), 'created_at' => now()->subDays($days)]);
    app(BackgroundWork::class)->run();
    expect(DB::table('whatsapp_webhook_receipts')->where('tenant_id', $this->tenantId)->exists())->toBe($kept);
})->with([['pending', 15, true], ['pending', 59, true], ['pending', 61, false], ['done', 13, true], ['done', 15, false], ['failed', 15, false]]);

// ---------------------------------------------------------------------------------------------------------------------
// Leads by themselves, campaigns

test('a lead that could not be made at first is tried again', function () {
    DB::table('whatsapp_channels')->where('id', $this->channel->id)->update(['lead_mode' => 'auto']);
    $this->mock(LeadLink::class)->shouldReceive('addAutomatically')->twice()->andThrow(new RuntimeException('Deadlock'));
    // Two chats: the fault of the first must not cost the second its turn.
    $this->customerWrites($this->channel)->assertOk();
    $this->customerWrites($this->channel, [], '919812345679', 'Ravi')->assertOk();
    Queue::assertPushedOn('whatsapp', AddChatLead::class);
    Queue::assertPushed(AddChatLead::class, 2);

    $this->app->forgetInstance(LeadLink::class);
    $this->app->offsetUnset(LeadLink::class);
    $chat = $this->chatOf($this->channel);
    $job = new AddChatLead($this->tenantId, (int) $chat->id);
    $this->app->call([$job, 'handle']);
    $this->app->call([$job, 'handle']);
    expect(DB::table('leads')->where('tenant_id', $this->tenantId)->count())->toBe(1);
});

test('a contact somebody has decided about gets no lead from a late try', function () {
    $this->customerWrites($this->channel);
    $chat = $this->chatOf($this->channel);
    DB::table('whatsapp_contacts')->where('id', $chat->contact_id)->update(['lead_state' => 'not_lead']);
    $this->app->call([new AddChatLead($this->tenantId, (int) $chat->id), 'handle']);
    expect(DB::table('leads')->where('tenant_id', $this->tenantId)->count())->toBe(0);
});

test('campaigns wait behind quotations, scans and single messages', function () {
    $command = collect(app(Schedule::class)->events())->map(fn ($event) => (string) $event->command)->first(fn ($line) => str_contains($line, 'queue:work'));
    preg_match('/--queue=([\w,\-]+)/', $command, $found);
    $queues = explode(',', $found[1]);
    expect(end($queues))->toBe(SendCampaignBatch::QUEUE)
        ->and((new SendCampaignBatch(1, 1))->queue)->toBe('campaigns')
        ->and(array_search('documents', $queues, true))->toBeLessThan(array_search('campaigns', $queues, true));
});

// ---------------------------------------------------------------------------------------------------------------------
// Another APP_KEY

test('access sealed with another key is named, and comes back with the old key', function () {
    $sealed = $this->channel->credentials_encrypted;
    DB::table('whatsapp_channels')->where('id', $this->channel->id)->update(['credentials_encrypted' => wafixForeignSecrets(), 'checked_at' => now()->subDay()]);
    app(BackgroundWork::class)->run();
    $row = fn (): object => DB::table('whatsapp_channels')->where('id', $this->channel->id)->first();
    expect($row()->status)->toBe('attention')->and($row()->last_error)->toBe(Channels::UNREADABLE);

    Http::fake(['*' => Http::response(['display_phone_number' => '+91 90000 00001', 'status' => 'CONNECTED'])]);
    DB::table('whatsapp_channels')->where('id', $this->channel->id)->update(['credentials_encrypted' => $sealed]);
    app(BackgroundWork::class)->run();
    expect($row()->status)->toBe('attention');
    $this->travel(11)->minutes();
    app(BackgroundWork::class)->run();
    expect($row()->status)->toBe('connected')->and($row()->last_error)->toBeNull();
});

test('Meta is asked to call again while the access cannot be opened', function () {
    DB::table('whatsapp_channels')->where('id', $this->channel->id)->update(['credentials_encrypted' => wafixForeignSecrets()]);
    $this->customerWrites($this->channel)->assertStatus(503);
    expect(DB::table('whatsapp_channels')->where('id', $this->channel->id)->value('status'))->toBe('attention');
});

// ---------------------------------------------------------------------------------------------------------------------
// A QR number removed while the bridge is away

test('the link on the phone is removed later when the bridge was away', function () {
    $number = $this->linkedChannel($this->company);
    $away = true;
    Http::fake(function ($request) use (&$away, $number) {
        if ($away) {
            return Http::response(['code' => 'down'], 503);
        }

        return $request->method() === 'DELETE' ? Http::response(['removed' => true]) : Http::response(['sessions' => [['id' => $number->phone_number_id, 'state' => 'connected']]]);
    });
    $this->postJson($this->wa.'/connections/'.$number->public_id.'/disconnect')->assertSuccessful();
    $row = fn (): object => DB::table('whatsapp_channels')->where('id', $number->id)->first();
    expect($row()->status)->toBe('disconnected')->and($row()->last_error)->toBe(LinkedNumbers::REMOVE_LATER);

    // No other QR number is there, and the check still comes back for this one.
    $this->travel(6)->minutes();
    expect(LinkedNumbers::due()->count())->toBeGreaterThan(0);
    app(LinkedNumbers::class)->compare();
    expect($row()->last_error)->toBe(LinkedNumbers::REMOVE_LATER);

    $away = false;
    $this->travel(6)->minutes();
    app(LinkedNumbers::class)->compare();
    Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/sessions/'.$number->phone_number_id));
    expect(LinkedNumbers::due()->where('id', $number->id)->exists())->toBeFalse()->and($row()->last_error)->toBeNull();
});

test('a number whose saved link the bridge cannot open says so', function () {
    $number = $this->linkedChannel($this->company);
    $this->bridgeCalls($number, 'device', ['state' => 'unreadable'])->assertOk();
    $row = DB::table('whatsapp_channels')->where('id', $number->id)->first();
    expect($row->status)->toBe('attention')->and($row->last_error)->toContain('scan the QR code again');
});
