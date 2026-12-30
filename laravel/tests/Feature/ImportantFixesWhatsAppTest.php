<?php

// The important faults of the test of 29 December 2026, part 3: WhatsApp numbers.
//
//   A copy of the CRM, or a backup from before a number was added, never signs a real phone out.
//   Numbers that share one Meta app do not depend on the number whose address was given to Meta.

use App\Domain\WhatsApp\Jobs\RemoveLinks;
use App\Domain\WhatsApp\LinkedNumbers;
use App\Domain\WhatsApp\WebhookInbox;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\WhatsAppFixture;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class, WhatsAppFixture::class);

beforeEach(function () {
    $this->withCredentials();
    $this->company = $this->whatsAppCompany();
    $this->tenantId = (int) $this->company['tenant']->id;
    $this->signIntoPanel($this->company['user']);
});

/** The bridge with these sessions. Removing one takes it off the list; $away lists the ids it does not answer for ('*' for all). */
function bridgeHolds(ArrayObject $sessions, array $away = []): ArrayObject
{
    $removed = new ArrayObject;
    Http::fake(function ($request) use ($sessions, $removed, &$away) {
        $id = basename((string) parse_url($request->url(), PHP_URL_PATH));
        if (in_array('*', $away, true) || in_array($id, $away, true)) {
            return Http::response(['code' => 'down'], 503);
        }
        if ($request->method() === 'DELETE') {
            if (! isset($sessions[$id])) {
                return Http::response(['code' => 'unknown'], 404);
            }
            unset($sessions[$id]);
            $removed[] = $id;

            return Http::response(['removed' => true]);
        }

        return $id === 'sessions' ? Http::response(['sessions' => array_values($sessions->getArrayCopy())]) : Http::response(['state' => 'qr', 'qr' => null]);
    });

    return $removed;
}

function onBridge(string $id, string $state = 'connected', bool $linked = true): array
{
    return ['id' => $id, 'state' => $state, 'linked' => $linked, 'phone' => $linked ? '919000000009' : null, 'name' => null];
}

// ---------------------------------------------------------------------------------------------------------------------
// 1. Which links the regular check removes

test('the check removes only links this database has given up', function (string $here, array $session, bool $removed) {
    $own = $this->linkedChannel($this->company);
    $id = match ($here) {
        'not known here' => (string) Str::ulid(),
        default => $this->linkedChannel($this->company, ['status' => $here, 'phone' => '+91 90000 00010', 'last_error' => $here === 'disconnected' ? LinkedNumbers::REMOVE_LATER : null])->phone_number_id,
    };
    $gone = bridgeHolds(new ArrayObject([$own->phone_number_id => onBridge($own->phone_number_id), $id => onBridge($id, ...$session)]));
    DB::table('whatsapp_channels')->update(['checked_at' => now()->subHour()]);
    app(LinkedNumbers::class)->compare();
    expect($gone->getArrayCopy())->toBe($removed ? [$id] : [])
        ->and(DB::table('whatsapp_channels')->where('id', $own->id)->value('status'))->toBe('connected');
})->with([
    'a working number of the real CRM' => ['not known here', ['connected', true], false],
    'offline, but linked' => ['not known here', ['offline', true], false],
    'signed out on the phone' => ['not known here', ['logged_out', true], false],
    'somebody is scanning right now' => ['not known here', ['qr', false], false],
    'just started' => ['not known here', ['starting', false], false],
    'a code nobody scanned' => ['not known here', ['expired', false], true],
    'a code that failed' => ['not known here', ['failed', false], true],
    'disconnected here' => ['disconnected', ['connected', true], true],
    'connected here' => ['connected', ['connected', true], false],
    'paused here' => ['paused', ['connected', true], false],
    'being connected here' => ['connecting', ['qr', false], false],
    'being connected here, code expired' => ['connecting', ['expired', false], false],
]);

test('a backup from before twenty numbers were added signs none of them out', function () {
    $own = $this->linkedChannel($this->company);
    $all = new ArrayObject([$own->phone_number_id => onBridge($own->phone_number_id)]);
    foreach (range(1, 20) as $i) {
        $id = (string) Str::ulid();
        $all[$id] = onBridge($id);
    }
    $gone = bridgeHolds($all);
    Log::spy();
    foreach (range(1, 3) as $round) {
        DB::table('whatsapp_channels')->update(['checked_at' => now()->subHour()]);
        app(LinkedNumbers::class)->compare();
    }
    expect($gone)->toHaveCount(0);
    // Said once a day for each number, not at every check.
    Log::shouldHaveReceived('warning')->times(20);
});

test('a link that could not be removed is removed as soon as the bridge answers', function (string $how) {
    $number = $this->linkedChannel($this->company, $how === 'its first scan was refused' ? ['phone' => null, 'status' => 'connecting'] : []);
    if ($how === 'its first scan was refused') {
        $this->whatsAppChannel($this->company, ['type' => 'qr', 'phone' => '+91 90000 00010', 'app_id' => 'link', 'credentials_encrypted' => null]);
    }
    $sessions = new ArrayObject([$number->phone_number_id => onBridge($number->phone_number_id)]);
    $away = ['*'];
    $gone = bridgeHolds($sessions, $away);
    match ($how) {
        'its company was deleted' => app(LinkedNumbers::class)->forget([$number->phone_number_id]),
        'its first scan was refused' => $this->bridgeCalls($number, 'device', ['state' => 'connected', 'phone' => '919000000010'])->assertOk(),
    };
    $job = fn (): ?object => DB::table('jobs')->where('payload', 'like', '%RemoveLinks%')->first();
    expect($gone)->toHaveCount(0)->and($job())->not->toBeNull()->and($job()->queue)->toBe('whatsapp');

    Http::swap(new Factory);
    $gone = bridgeHolds($sessions);
    (new RemoveLinks([$number->phone_number_id]))->handle(app(LinkedNumbers::class));
    expect($gone->getArrayCopy())->toBe([$number->phone_number_id]);
    // A second run finds nothing to do.
    expect(app(LinkedNumbers::class)->remove([$number->phone_number_id]))->toBe([]);
})->with(['its company was deleted', 'its first scan was refused']);

test('nothing waits when the bridge took the removal', function () {
    $number = $this->linkedChannel($this->company);
    $gone = bridgeHolds(new ArrayObject([$number->phone_number_id => onBridge($number->phone_number_id)]));
    app(LinkedNumbers::class)->forget([$number->phone_number_id, 'was-never-there']);
    expect($gone->getArrayCopy())->toBe([$number->phone_number_id])->and(DB::table('jobs')->where('payload', 'like', '%RemoveLinks%')->exists())->toBeFalse();
});

// ---------------------------------------------------------------------------------------------------------------------
// 2. Several numbers in one Meta app

/** A second studio with its own number in the same Meta app. */
function otherStudio(object $test, string $secret = 'fixtureappsecret0001'): object
{
    $sealed = Crypt::encryptString(json_encode(['access_token' => 'EAAG-other', 'app_secret' => $secret, 'verify_token' => 'other']));

    return (fn (): object => $this->whatsAppChannel($this->whatsAppCompany(), ['credentials_encrypted' => $sealed]))->call($test);
}

test('the messages of a number arrive also when the number of the address is gone', function (string $gone, bool $sameStudio) {
    $address = $this->whatsAppChannel($this->company);
    $number = $sameStudio ? $this->whatsAppChannel($this->company, ['phone' => '+91 90000 00002', 'is_default' => false]) : otherStudio($this);
    match ($gone) {
        'connected' => null,
        'paused' => DB::table('whatsapp_channels')->where('id', $address->id)->update(['status' => 'paused']),
        'disconnected' => DB::table('whatsapp_channels')->where('id', $address->id)->update(['status' => 'disconnected', 'credentials_encrypted' => null]),
        'deleted' => [DB::table('whatsapp_channel_members')->where('channel_id', $address->id)->delete(), DB::table('whatsapp_channels')->where('id', $address->id)->delete()],
    };
    // Meta calls the first address for the other number too.
    $called = clone $number;
    $called->public_id = $address->public_id;
    $this->customerWrites($called)->assertOk()->assertJsonPath('received', true);
    expect(DB::table('whatsapp_conversations')->where('channel_id', $number->id)->where('tenant_id', $number->tenant_id)->count())->toBe(1)
        ->and(DB::table('whatsapp_messages')->where('tenant_id', $number->tenant_id)->where('direction', 'in')->count())->toBe(1);
    // A repeated call changes nothing, and a report about a template goes the same way.
    $template = $this->whatsAppTemplate($number, ['status' => 'pending', 'name' => 'visit_reminder']);
    $this->metaCalls($called, ['event' => 'APPROVED', 'message_template_id' => $template->meta_id, 'message_template_name' => 'visit_reminder', 'message_template_language' => 'en'], 'message_template_status_update')->assertOk();
    expect(DB::table('whatsapp_templates')->where('id', $template->id)->value('status'))->toBe('approved');
})->with(['connected', 'paused', 'disconnected', 'deleted'])->with(['of the same studio' => true, 'of another studio' => false]);

test('nobody else gets in through the address of a number that is gone', function (string $case, int $status) {
    $address = $this->whatsAppChannel($this->company, ['status' => 'disconnected', 'credentials_encrypted' => null]);
    $number = otherStudio($this, 'anothersecret0002');
    $called = clone $number;
    $called->public_id = $address->public_id;
    $secret = 'anothersecret0002';
    match ($case) {
        'signed with a guess' => $secret = 'guess',
        'signed with nothing' => $secret = '',
        'signed by the app of somebody else' => $secret = 'fixtureappsecret0001',
        'the other number is disconnected too' => DB::table('whatsapp_channels')->where('id', $number->id)->update(['status' => 'disconnected']),
        'the other studio is closed' => DB::table('tenants')->where('id', $number->tenant_id)->update(['status' => 'archived']),
        'a number nobody has' => $called->phone_number_id = $called->waba_id = '123456789012345',
        default => null,
    };
    $value = ['contacts' => [], 'messages' => [['id' => 'wamid.'.Str::random(20), 'from' => '919812345678', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Hi']]]];
    $this->metaCalls($called, $value, secret: $secret)->assertStatus($status);
    expect(DB::table('whatsapp_messages')->whereIn('tenant_id', [$this->tenantId, $number->tenant_id])->count())->toBe($status === 200 ? 1 : 0);
})->with([
    'signed as it should be' => ['signed as it should be', 200], 'signed with a guess' => ['signed with a guess', 404], 'signed with nothing' => ['signed with nothing', 404],
    'signed by the app of somebody else' => ['signed by the app of somebody else', 404], 'the other number is disconnected too' => ['the other number is disconnected too', 404],
    'the other studio is closed' => ['the other studio is closed', 404], 'a number nobody has' => ['a number nobody has', 404],
]);

test('strange calls to an unknown address are refused', function (string $body) {
    $this->whatsAppChannel($this->company);
    $this->call('POST', 'http://forms.atelier.test/webhooks/whatsapp/'.Str::ulid(), server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'fixtureappsecret0001')], content: $body)->assertNotFound();
})->with(['nothing' => '', 'no JSON' => 'hello', 'a word' => '"entry"', 'entry is a word' => '{"entry":"x"}', 'entries are words' => '{"entry":["x",1,null]}',
    'changes are words' => '{"entry":[{"id":["x"],"changes":"y"}]}', 'an injected id' => '{"entry":[{"id":"1\' OR 1=1","changes":[{"value":{"metadata":{"phone_number_id":"%"}}}]}]}']);

test('Meta keeps a business account subscribed while another number needs it', function (string $other, bool $stopped) {
    $row = $this->whatsAppChannel($this->company);
    if ($other !== 'none') {
        $company = $other === 'another studio' ? $this->whatsAppCompany() : $this->company;
        $this->whatsAppChannel($company, ['waba_id' => $row->waba_id, 'is_default' => false, 'status' => $other === 'a disconnected one' ? 'disconnected' : 'connected']);
    }
    $this->signIntoPanel($this->company['user']);
    Http::fake(['*' => Http::response(['success' => true])]);
    $this->postJson($this->wa.'/connections/'.$row->public_id.'/disconnect')->assertSuccessful();
    $calls = Http::recorded(fn ($request) => $request->method() === 'DELETE' && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), $row->waba_id.'/subscribed_apps'));
    expect($calls)->toHaveCount($stopped ? 1 : 0)->and(DB::table('whatsapp_channels')->where('id', $row->id)->value('status'))->toBe('disconnected');
})->with(['nobody else' => ['none', true], 'a number of this studio' => ['this studio', false], 'a number of another studio' => ['another studio', false], 'only a disconnected one' => ['a disconnected one', true]]);

test('the numbers in a call are found without looking at linked phones', function () {
    $linked = $this->linkedChannel($this->company);
    $official = $this->whatsAppChannel($this->company);
    $call = fn (string $id): array => ['entry' => [['id' => '1', 'changes' => [['value' => ['metadata' => ['phone_number_id' => $id]]]]]]];
    expect(array_column(WebhookInbox::namedIn($call($official->phone_number_id)), 'id'))->toBe([$official->id])
        ->and(WebhookInbox::namedIn($call($linked->phone_number_id)))->toBe([]);
});
