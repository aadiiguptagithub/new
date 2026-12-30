<?php

// WhatsApp part of the small faults found on 29 December 2026.
//  1. A chat nobody has taken belongs to whoever handles the lead, if that person may use the number of the chat.
//  2. One contact Meta puts off never holds up a campaign, and is given up in the end.
//  3. STOP counts for the person our message went to, also when WhatsApp hides the number.
//  4. A QR number nobody has scanned uses no place of the plan.
//  5. A file that could not be saved can be fetched again.

use App\Domain\Crm\LeadDirectory;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\Campaigns;
use App\Domain\WhatsApp\Jobs\DownloadMedia;
use Illuminate\Foundation\Testing\DatabaseTransactions;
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
    $this->tenantId = (int) $this->company['tenant']->id;
    $this->channel = $this->whatsAppChannel($this->company);
    $this->signIntoPanel($this->company['user']);

    /** A member of Sales, with or without the right to use the number. */
    $this->sales = function (bool $mayUseNumber = true): object {
        $user = $this->whatsAppMember($this->tenantId, 'sales');
        $member = DB::table('memberships')->where('user_id', $user->id)->first();
        if ($mayUseNumber) {
            DB::table('whatsapp_channel_members')->insert(['tenant_id' => $this->tenantId, 'channel_id' => $this->channel->id, 'membership_id' => $member->id]);
        }

        return $member;
    };
    $this->inStudio = function (callable $work): mixed {
        app(TenantContext::class)->set($this->tenantId);

        return $work(app(LeadDirectory::class));
    };
    $this->lead = fn (?int $handler, string $phone = '9812345678'): object => ($this->inStudio)(fn (LeadDirectory $leads) => $leads->record(
        ['name' => 'Asha Verma', 'phone' => $phone, 'source' => 'manual'] + ($handler === null ? [] : ['assignee_id' => $handler]), 'manual:'.Str::uuid(), $this->company['user']->id));
    $this->owner = fn (): ?int => ($id = DB::table('whatsapp_conversations')->where('channel_id', $this->channel->id)->orderByDesc('id')->value('assignee_id')) === null ? null : (int) $id;

    $this->campaign = fn (string $numbers): string => $this->postJson($this->wa.'/campaigns', ['name' => 'January visits', 'channel' => $this->channel->public_id,
        'template' => $this->whatsAppTemplate($this->channel)->public_id, 'values' => ['1' => '[name]', '2' => 'Friday'], 'audience' => 'paste', 'numbers' => $numbers,
        'consent' => true, 'when' => 'now', 'request_key' => (string) Str::uuid()])->assertCreated()->json('data.public_id');
    $this->batch = function (string $campaign): ?int {
        app(TenantContext::class)->set($this->tenantId);

        return app(Campaigns::class)->sendBatch((int) DB::table('whatsapp_campaigns')->where('public_id', $campaign)->value('id'));
    };
});

/** Meta takes every message, except to the given number: that one gets the error. */
function metaRefusesOne(string $phone, int $code, int $status = 400): void
{
    $sent = 0;
    Http::fake(['*/messages' => function ($request) use ($phone, $code, $status, &$sent) {
        return str_ends_with((string) $request['to'], $phone) ? Http::response(['error' => ['code' => $code, 'message' => 'refused']], $status)
            : Http::response(['messages' => [['id' => 'wamid.small-'.Str::random(8).'-'.++$sent]]]);
    }]);
}

// ---------------------------------------------------------------------------------------------------------------------
// 1. Whose chat it is

test('the first message of a known client goes to whoever handles the lead', function (string $case) {
    $sales = ($this->sales)($case !== 'no right to use the number');
    ($this->lead)($case === 'nobody handles the lead' ? null : (int) $sales->id, $case === 'somebody else writes' ? '9800000000' : '9812345678');
    if ($case === 'nobody handles the lead') {
        DB::table('leads')->where('tenant_id', $this->tenantId)->update(['assignee_id' => null]);
    }
    $this->customerWrites($this->channel)->assertOk();
    expect(($this->owner)())->toBe($case === 'the handler may use the number' ? (int) $sales->id : null);
})->with(['the handler may use the number', 'no right to use the number', 'nobody handles the lead', 'somebody else writes']);

test('a chat follows its lead when the lead is linked or given to somebody', function () {
    [$first, $second, $blocked] = [($this->sales)(), ($this->sales)(), ($this->sales)(false)];
    $this->customerWrites($this->channel)->assertOk();
    $chat = $this->wa.'/conversations/'.$this->chatOf($this->channel)->public_id;
    expect(($this->owner)())->toBeNull();

    // Made into a lead for the first.
    $this->postJson($chat.'/lead', ['name' => 'Asha', 'assignee' => $first->public_id, 'request_key' => (string) Str::uuid()])->assertCreated();
    expect(($this->owner)())->toBe((int) $first->id);

    // The lead is given on: the chat goes along.
    $lead = DB::table('leads')->where('tenant_id', $this->tenantId)->first();
    $give = fn (object $member) => $this->patchJson('http://app.atelier.test/api/v1/leads/'.$lead->public_id, ['assignee' => $member->public_id,
        'revision' => (int) DB::table('leads')->where('id', $lead->id)->value('revision'), 'request_key' => (string) Str::uuid()]);
    ($this->inStudio)(fn (LeadDirectory $leads) => DB::table('leads')->where('id', $lead->id)->update(['assignee_id' => $second->id])
        && $leads->activity($lead, (int) $this->company['user']->id, 'lead.assigned', null) === null);
    expect(($this->owner)())->toBe((int) $second->id);

    // Somebody who may not use the number does not get the chat; it stays where it is.
    $now = DB::table('leads')->where('id', $lead->id)->first();
    ($this->inStudio)(fn (LeadDirectory $leads) => DB::table('leads')->where('id', $lead->id)->update(['assignee_id' => $blocked->id])
        && $leads->activity($now, (int) $this->company['user']->id, 'lead.assigned', null) === null);
    expect(($this->owner)())->toBe((int) $second->id);
});

test('a chat somebody took on purpose is not taken away', function () {
    [$handler, $helper, $next] = [($this->sales)(), ($this->sales)(), ($this->sales)()];
    $lead = ($this->lead)((int) $handler->id);
    $this->customerWrites($this->channel)->assertOk();
    $this->patchJson($this->wa.'/conversations/'.$this->chatOf($this->channel)->public_id, ['assignee' => $helper->public_id])->assertOk();
    $this->customerWrites($this->channel)->assertOk();
    expect(($this->owner)())->toBe((int) $helper->id);
    $before = DB::table('leads')->where('id', $lead->id)->first();
    ($this->inStudio)(fn (LeadDirectory $leads) => DB::table('leads')->where('id', $lead->id)->update(['assignee_id' => $next->id])
        && $leads->activity($before, (int) $this->company['user']->id, 'lead.assigned', null) === null);
    expect(($this->owner)())->toBe((int) $helper->id);
});

test('another company with the same client keeps its own chats', function () {
    $sales = ($this->sales)();
    $other = $this->whatsAppCompany();
    $theirs = $this->whatsAppChannel($other);
    $this->customerWrites($theirs)->assertOk();
    ($this->lead)((int) $sales->id);
    $this->customerWrites($this->channel)->assertOk();
    expect(($this->owner)())->toBe((int) $sales->id)->and($this->chatOf($theirs)->assignee_id)->toBeNull();
});

// ---------------------------------------------------------------------------------------------------------------------
// 2. Campaigns

test('one contact Meta puts off does not hold up the others', function (string $numbers) {
    metaRefusesOne('9812345602', 131056);
    $id = ($this->campaign)($numbers);
    $wait = ($this->batch)($id);
    // Everybody else has the message, and the campaign waits only for this one.
    $this->getJson($this->wa.'/campaigns/'.$id)->assertJsonPath('data.sent', substr_count($numbers, "\n"))->assertJsonPath('data.waiting', 1)->assertJsonPath('data.failed', 0);
    expect($wait)->toBeGreaterThanOrEqual(30);

    // It is tried again with longer pauses, ten times in all, and then the campaign ends.
    $rounds = 1;
    while ($wait !== null && $rounds < 40) {
        $this->travel($wait + 1)->seconds();
        $wait = ($this->batch)($id);
        $rounds++;
    }
    $tries = Http::recorded(fn ($request) => str_ends_with((string) ($request['to'] ?? ''), '9812345602'))->count();
    expect($tries)->toBe(10);
    $this->signIntoPanel($this->company['user']);
    $this->getJson($this->wa.'/campaigns/'.$id)->assertJsonPath('data.waiting', 0)->assertJsonPath('data.failed', 1)
        ->assertJsonPath('data.status', substr_count($numbers, "\n") === 0 ? 'failed' : 'completed');
})->with(['at the start' => ["9812345602\n9812345601\n9812345603"], 'in the middle' => ["9812345601\n9812345602\n9812345603"], 'at the end' => ["9812345601\n9812345603\n9812345602"], 'alone' => ['9812345602']]);

test('a contact that was put off gets the message as soon as Meta takes it, and only once', function () {
    $calls = 0;
    Http::fake(['*/messages' => function () use (&$calls) {
        return ++$calls === 1 ? Http::response(['error' => ['code' => 131056, 'message' => 'later']], 400) : Http::response(['messages' => [['id' => 'wamid.later-'.$calls]]]);
    }]);
    $id = ($this->campaign)('9812345602');
    $wait = ($this->batch)($id);
    // Not before its time.
    ($this->batch)($id);
    Http::assertSentCount(1);
    $this->travel($wait + 1)->seconds();
    ($this->batch)($id);
    ($this->batch)($id);
    Http::assertSentCount(2);
    $this->getJson($this->wa.'/campaigns/'.$id)->assertJsonPath('data.sent', 1)->assertJsonPath('data.status', 'completed');
});

test('when Meta is busy for everybody nobody is given up at the first try', function () {
    Http::fake(['*' => Http::response(['error' => ['code' => 130429, 'message' => 'rate limit']], 429)]);
    $id = ($this->campaign)("9812345601\n9812345602\n9812345603");
    expect(($this->batch)($id))->toBeGreaterThan(0);
    Http::assertSentCount(1);
    $this->getJson($this->wa.'/campaigns/'.$id)->assertJsonPath('data.waiting', 3)->assertJsonPath('data.failed', 0);
});

// ---------------------------------------------------------------------------------------------------------------------
// 3. STOP from somebody whose number is hidden

test('STOP and START count for the person our message went to', function (string $word, ?bool $before, bool $after, string $answers, bool $hasOwnChat) {
    metaRefusesOne('0000000000', 100);
    ($this->batch)(($this->campaign)('9812345678'));
    $sent = DB::table('whatsapp_messages')->where('tenant_id', $this->tenantId)->where('direction', 'out')->first();
    $contact = fn (): object => DB::table('whatsapp_contacts')->where('tenant_id', $this->tenantId)->where('phone', 'like', '%9812345678')->first();
    if ($before) {
        DB::table('whatsapp_contacts')->where('id', $contact()->id)->update(['opted_out_at' => now()]);
    }
    $write = fn (array $more, string $text) => $this->metaCalls($this->channel, ['contacts' => [['user_id' => 'IN.777', 'profile' => ['name' => 'Asha']]],
        'messages' => [$more + ['id' => 'wamid.'.Str::random(12), 'from_user_id' => 'IN.777', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]]]])->assertOk();
    if ($hasOwnChat) {
        $write([], 'Hello');
    }
    $write(['context' => ['id' => $answers === 'our message' ? $sent->wamid : 'wamid.of-somebody-else']], $word);
    expect($contact()->opted_out_at !== null)->toBe($after);
})->with([
    'STOP' => ['STOP', null, true, 'our message', false], 'STOP with a chat of its own' => ['stop', null, true, 'our message', true],
    'START' => ['START', true, false, 'our message', false], 'another word' => ['Thanks', null, false, 'our message', false],
    'STOP to a message we do not know' => ['STOP', null, false, 'something else', false],
]);

test('STOP to one company does not reach another', function () {
    metaRefusesOne('0000000000', 100);
    ($this->batch)(($this->campaign)('9812345678'));
    $wamid = DB::table('whatsapp_messages')->where('tenant_id', $this->tenantId)->value('wamid');
    $other = $this->whatsAppCompany();
    $this->metaCalls($this->whatsAppChannel($other), ['contacts' => [['user_id' => 'IN.778', 'profile' => ['name' => 'X']]],
        'messages' => [['id' => 'wamid.x1', 'from_user_id' => 'IN.778', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'STOP'], 'context' => ['id' => $wamid]]]])->assertOk();
    expect(DB::table('whatsapp_contacts')->where('tenant_id', $this->tenantId)->whereNotNull('opted_out_at')->exists())->toBeFalse();
});

// ---------------------------------------------------------------------------------------------------------------------
// 4. QR numbers and the limit of the plan

test('a number nobody has scanned uses no place, a scanned one does', function () {
    DB::table('plan_versions')->where('id', $this->company['plan']->latest_version_id)->update(['personal_whatsapp' => true, 'whatsapp_qr_limit' => 1]);
    $this->bridgeConfigured();
    Http::fake(['127.0.0.1:18095/*' => Http::response(['state' => 'qr', 'qr' => null])]);
    $link = fn () => $this->postJson($this->wa.'/connections/link', ['name' => 'Phone']);
    $used = fn (): int => $this->getJson($this->wa.'/connections')->assertOk()->json('allowance.qr.used');
    $row = fn (string $id): object => DB::table('whatsapp_channels')->where('public_id', $id)->first();
    [$a, $b, $c] = [$link()->assertCreated()->json('data.public_id'), $link()->assertCreated()->json('data.public_id'), $link()->assertCreated()->json('data.public_id')];
    expect($used())->toBe(0)->and($link()->assertConflict()->json('message'))->toContain('still waiting for their QR code');

    $this->bridgeCalls($row($a), 'device', ['state' => 'connected', 'phone' => '919000000011', 'name' => 'First'])->assertOk();
    expect($used())->toBe(1)->and($row($a)->status)->toBe('connected');
    // The plan is full now: a second phone is refused at the scan, and no further number can be added.
    $this->bridgeCalls($row($b), 'device', ['state' => 'connected', 'phone' => '919000000012', 'name' => 'Second'])->assertOk();
    expect($row($b)->status)->not->toBe('connected')->and($used())->toBe(1)->and($link()->assertConflict()->json('message'))->toContain('Your plan allows 1 QR number.');
    // The first phone may go offline and come back.
    $this->bridgeCalls($row($a), 'device', ['state' => 'connected', 'phone' => '919000000011', 'name' => 'First'])->assertOk();
    expect($row($a)->status)->toBe('connected');
    // After a disconnect the next phone has room.
    $this->postJson($this->wa.'/connections/'.$a.'/disconnect')->assertOk();
    $this->bridgeCalls($row($c), 'device', ['state' => 'connected', 'phone' => '919000000013', 'name' => 'Third'])->assertOk();
    expect($row($c)->status)->toBe('connected')->and($used())->toBe(1);
});

// ---------------------------------------------------------------------------------------------------------------------
// 5. Fetching a file again

test('only a file that failed can be fetched again', function (array $state, int $status) {
    $this->customerWrites($this->channel, ['type' => 'image', 'image' => ['id' => 'media-1', 'mime_type' => 'image/png']]);
    $message = DB::table('whatsapp_messages')->where('tenant_id', $this->tenantId)->first();
    DB::table('whatsapp_messages')->where('id', $message->id)->update($state);
    Queue::fake();
    $url = $this->wa.'/conversations/'.$this->chatOf($this->channel)->public_id;
    $shown = $this->getJson($url)->assertOk()->json('data.messages.0.file');
    expect($shown['can_fetch'])->toBe($status === 200)->and($shown['problem'])->toBe($state['media_state'] === 'failed' ? $state['error'] : null);
    $this->postJson($url.'/messages/'.$message->public_id.'/fetch')->assertStatus($status);
    Queue::assertPushed(DownloadMedia::class, $status === 200 ? 1 : 0);
    if ($status === 200) {
        expect(DB::table('whatsapp_messages')->where('id', $message->id)->value('media_state'))->toBe('pending');
        // Pressed twice: fetched once.
        $this->postJson($url.'/messages/'.$message->public_id.'/fetch')->assertConflict();
        Queue::assertPushed(DownloadMedia::class, 1);
    }
})->with([
    'failed' => [['media_state' => 'failed', 'error' => 'WhatsApp did not answer.'], 200], 'still coming' => [['media_state' => 'pending', 'error' => null], 409],
    'saved' => [['media_state' => 'ready', 'error' => null], 409], 'nothing to ask for' => [['media_state' => 'failed', 'error' => 'Too large.', 'media_id' => null], 409],
]);

test('a file is fetched only by people of the number', function () {
    $this->customerWrites($this->channel, ['type' => 'image', 'image' => ['id' => 'media-1', 'mime_type' => 'image/png']]);
    $message = DB::table('whatsapp_messages')->where('tenant_id', $this->tenantId)->first();
    DB::table('whatsapp_messages')->where('id', $message->id)->update(['media_state' => 'failed']);
    $url = $this->wa.'/conversations/'.$this->chatOf($this->channel)->public_id.'/messages/'.$message->public_id.'/fetch';
    $this->signIntoPanel($this->whatsAppMember($this->tenantId, 'sales'));
    $this->postJson($url)->assertNotFound();
    $this->signIntoPanel($this->whatsAppMember($this->tenantId, 'viewer'));
    $this->postJson($url)->assertForbidden();
    $this->signIntoPanel($this->whatsAppCompany()['user']);
    $this->postJson($url)->assertNotFound();
    expect(DB::table('whatsapp_messages')->where('id', $message->id)->value('media_state'))->toBe('failed');
});
