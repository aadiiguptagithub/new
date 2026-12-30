<?php

use App\Domain\Identity\Actions\KnownDevice;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('strangers who use up an account sign-in allowance cannot lock out its owner on a known browser', function () {
    $owner = PlatformUser::factory()->create(['role' => 'owner', 'password' => 'acceptance-test-passphrase']);
    $login = 'http://admin.atelier.test/login';
    $from = fn (int $n) => $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.$n]);

    // First sign-in on the owner's own browser leaves the device cookie behind.
    $first = $from(1)->post($login, ['email' => $owner->email, 'password' => 'acceptance-test-passphrase']);
    $first->assertRedirect();
    $device = $first->getCookie(KnownDevice::cookieName(Panel::Platform));
    expect($device)->not->toBeNull();
    $this->flushSession();
    DB::table('platform_login_slots')->where('platform_user_id', $owner->id)->delete();

    // Wrong passwords from many addresses fill the account-wide allowance (30 per 15 minutes).
    for ($n = 10; $n < 42; $n++) {
        $from($n)->post($login, ['email' => $owner->email, 'password' => 'wrong-guess-'.$n]);
    }
    $from(90)->post($login, ['email' => $owner->email, 'password' => 'acceptance-test-passphrase'])->assertStatus(429);

    // The same correct password from the browser that signed in before still gets through.
    $from(91)->withCookie(KnownDevice::cookieName(Panel::Platform), $device->getValue())
        ->post($login, ['email' => $owner->email, 'password' => 'acceptance-test-passphrase'])->assertRedirect();

    // A cookie made for another account does not help.
    $other = PlatformUser::factory()->create(['role' => 'finance', 'password' => 'acceptance-test-passphrase']);
    for ($n = 100; $n < 132; $n++) {
        $from($n)->post($login, ['email' => $other->email, 'password' => 'wrong-guess-'.$n]);
    }
    $from(140)->withCookie(KnownDevice::cookieName(Panel::Platform), $device->getValue())
        ->post($login, ['email' => $other->email, 'password' => 'acceptance-test-passphrase'])->assertStatus(429);
});

test('a wrong admin password is recorded with the address, browser and account it was aimed at', function () {
    $owner = PlatformUser::factory()->create(['role' => 'owner', 'password' => 'acceptance-test-passphrase']);
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7', 'HTTP_USER_AGENT' => 'Mozilla/5.0 PhaseB Test Browser'])
        ->post('http://admin.atelier.test/login', ['email' => $owner->email, 'password' => 'not-the-password']);
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8'])
        ->post('http://admin.atelier.test/login', ['email' => 'nobody-'.Str::lower(Str::random(6)).'@example.test', 'password' => 'not-the-password']);

    $aimed = DB::table('security_events')->where('action', 'login.failed')->where('actor_id', $owner->id)->orderByDesc('id')->first();
    $unknown = DB::table('security_events')->where('action', 'login.failed')->where('ip', '198.51.100.8')->orderByDesc('id')->first();
    expect($aimed)->not->toBeNull()->and($aimed->ip)->toBe('198.51.100.7')->and($aimed->user_agent)->toBe('Mozilla/5.0 PhaseB Test Browser')
        ->and($aimed->actor_type)->toBe('platform')
        ->and($unknown)->not->toBeNull()->and($unknown->actor_id)->toBeNull()->and($unknown->actor_type)->toBe('platform');

    $this->signIntoPanel($owner);
    $this->get('http://admin.atelier.test/operations/audit-logs')->assertOk()
        ->assertSee('Admin sign-in alerts')->assertSee('198.51.100.7')->assertSee('Email not registered as staff');
});

test('ten wrong passwords on the confirm-access page end the session', function () {
    $owner = PlatformUser::factory()->create(['role' => 'owner', 'password' => 'acceptance-test-passphrase']);
    $this->signIntoPanel($owner);
    $url = 'http://admin.atelier.test/confirm-access';
    for ($n = 1; $n <= 9; $n++) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.(50 + $n)])->post($url, ['password' => 'wrong-'.$n])->assertRedirect();
    }
    expect(DB::table('security_events')->where('actor_id', $owner->id)->where('action', 'password.confirm.failed')->count())->toBe(9);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.60'])->post($url, ['password' => 'wrong-10'])->assertRedirect('http://admin.atelier.test/login');
    expect(DB::table('security_events')->where('actor_id', $owner->id)->where('action', 'password.confirm.lockout')->count())->toBe(1);
    $this->get('http://admin.atelier.test/dashboard')->assertRedirect('http://admin.atelier.test/login');
});

test('a direct owner password is refused when the contact email already has an account', function () {
    $fixture = $this->entitlementFixture();
    $squatter = User::factory()->create(['password' => 'squatter-chosen-passphrase', 'email_verified_at' => null]);
    $this->signIntoPanel($fixture['actor']);
    $slug = 'phase-b-'.Str::lower(Str::random(8));
    $payload = fn (string $email, string $slug) => [
        'request_key' => (string) Str::uuid(), 'name' => 'Phase B Studio', 'slug' => $slug, 'contact_name' => 'Real Owner', 'contact_email' => $email,
        'plan' => $fixture['plan']->public_id, 'cycle' => 'monthly', 'initial_status' => 'trial',
        'owner_password' => 'Admin-Set#Passphrase2026', 'admin_password' => 'acceptance-test-passphrase',
    ];

    $this->withCredentials()->postJson('http://admin.atelier.test/companies', $payload($squatter->email, $slug))->assertUnprocessable()->assertJsonValidationErrors('owner_password');
    expect(DB::table('tenants')->where('slug', $slug)->exists())->toBeFalse()
        ->and($squatter->fresh()->email_verified_at)->toBeNull()
        ->and(DB::table('memberships')->where('user_id', $squatter->id)->exists())->toBeFalse();

    // A fresh email still gets its owner account with the password the admin typed.
    $fresh = 'fresh-owner-'.Str::lower(Str::random(6)).'@example.test';
    $this->postJson('http://admin.atelier.test/companies', $payload($fresh, $slug.'-ok'))->assertSuccessful();
    expect(DB::table('tenants')->where('slug', $slug.'-ok')->exists())->toBeTrue()
        ->and(User::query()->where('normalized_email', $fresh)->exists())->toBeTrue();
});

test('changing the platform AI connection leaves an audit entry without the key', function () {
    $fixture = $this->entitlementFixture();
    $this->signIntoPanel($fixture['actor']);
    $this->withCredentials()->postJson('http://admin.atelier.test/settings/ai-connect', [
        'provider' => 'dl_deepseek', 'base_url' => 'https://api.dl.new/v1', 'model' => 'deepseek/deepseek-v4.1-flash-1017',
        'api_key' => 'dl_sk_phaseBSecretKey123456789', 'enabled' => true, 'share_with_workspaces' => true, 'admin_password' => 'acceptance-test-passphrase',
    ])->assertOk();

    $event = DB::table('platform_audit_events')->where('action', 'settings.ai.updated')->where('actor_id', $fixture['actor']->id)->orderByDesc('id')->first();
    expect($event)->not->toBeNull();
    $changes = json_decode((string) $event->changes, true);
    expect($changes)->toMatchArray(['base_url' => 'https://api.dl.new/v1', 'share_with_workspaces' => true, 'api_key' => 'replaced'])
        ->and((string) $event->changes)->not->toContain('phaseBSecretKey');
});
