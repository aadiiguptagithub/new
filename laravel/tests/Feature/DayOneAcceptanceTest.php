<?php

use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, PanelSession::class);

function platformValidationSession(TestResponse $response): array
{
    $id = $response->getCookie('atelier_platform_session')->getValue();
    $payload = DB::table('sessions')->where('panel', 'platform')->where('id', $id)->value('payload');
    expect(is_string($payload))->toBeTrue();
    $serialized = Crypt::decrypt(base64_decode($payload, true));

    return json_decode($serialized, true, flags: JSON_THROW_ON_ERROR);
}

test('F04 verification links verify once and reject replay', function () {
    $account = PlatformUser::factory()->unverified()->create(['password' => 'acceptance-test-passphrase']);
    $this->signIntoPanel($account);
    $url = URL::temporarySignedRoute('platform.verification.verify', now()->addMinutes(30), ['publicId' => $account->public_id, 'hash' => sha1($account->email)]);
    $response = $this->get($url)->assertRedirect('/');
    $this->withCookie('atelier_platform_session', $response->getCookie('atelier_platform_session')->getValue());
    expect($account->fresh()->hasVerifiedEmail())->toBeTrue();
    $this->get($url)->assertForbidden();
    $this->get(str_replace('admin.atelier.test', 'app.atelier.test', $url))->assertRedirect('/login');
});

test('F04 expired verification is rejected without changing the account', function () {
    $account = PlatformUser::factory()->unverified()->create(['password' => 'acceptance-test-passphrase']);
    $this->signIntoPanel($account);
    $url = URL::temporarySignedRoute('platform.verification.verify', now()->subMinute(), ['publicId' => $account->public_id, 'hash' => sha1($account->email)]);
    $this->get($url)->assertForbidden();
    expect($account->fresh()->hasVerifiedEmail())->toBeFalse();
});

test('F04 password reset consumes token and revokes sessions', function () {
    Http::preventStrayRequests();
    Http::fake(['api.pwnedpasswords.com/range/*' => Http::response('00000000000000000000000000000000000:0')]);
    $account = PlatformUser::factory()->create(['password' => 'acceptance-test-passphrase']);
    $this->signIntoPanel($account);
    $token = Password::broker('platform_users')->createToken($account);
    $data = ['email' => $account->email, 'token' => $token, 'password' => 'new-acceptance-passphrase-unique', 'password_confirmation' => 'new-acceptance-passphrase-unique'];
    $this->post('http://admin.atelier.test/reset-password', $data)->assertRedirect('/login');
    expect(Hash::check($data['password'], $account->fresh()->password))->toBeTrue();
    expect(Password::broker('platform_users')->tokenExists($account, $token))->toBeFalse();
    $this->postJson('http://admin.atelier.test/reset-password', $data)->assertUnprocessable();
    $this->withCredentials()->getJson('http://admin.atelier.test/')->assertUnauthorized();
    Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://api.pwnedpasswords.com/range/'));
});

test('F04 password reset validation preserves ordinary form input without flashing the token', function () {
    $account = PlatformUser::factory()->create();
    $broker = Password::broker('platform_users');
    $token = $broker->createToken($account);
    $url = 'http://admin.atelier.test/reset-password';

    $response = $this->from($url.'/'.$token)->post($url, ['email' => $account->email, 'token' => $token])
        ->assertRedirect($url.'/'.$token);
    $session = platformValidationSession($response);
    $old = $session['_old_input'] ?? [];

    expect($old['email'] ?? null)->toBe($account->email);
    expect(array_key_exists('token', $old))->toBeFalse();
    expect($session['errors']['default']['messages']['password'] ?? [])->toContain('The password field is required.');
    expect($broker->tokenExists($account, $token))->toBeTrue();
});

test('F04 absolute expiry cannot be extended by activity', function () {
    $account = PlatformUser::factory()->create(['password' => 'acceptance-test-passphrase']);
    $id = $this->signIntoPanel($account);
    $this->travel(9)->hours();
    DB::table('sessions')->where('id', $id)->update(['last_activity' => now()->timestamp]);
    $this->withCredentials()->getJson('http://admin.atelier.test/')->assertUnauthorized();
});

test('F04 platform sessions expire before cleanup and scheduled pruning preserves other live sessions', function () {
    $account = PlatformUser::factory()->create(['password' => 'acceptance-test-passphrase']);
    $this->signIntoPanel($account);
    $this->travel(61)->minutes();
    $this->withCredentials()->getJson('http://admin.atelier.test/')->assertUnauthorized();

    DB::table('sessions')->insert([
        ['id' => 'prune-platform-expired', 'panel' => 'platform', 'payload' => '', 'last_activity' => now()->subMinutes(61)->timestamp],
        ['id' => 'prune-platform-live', 'panel' => 'platform', 'payload' => '', 'last_activity' => now()->subMinutes(59)->timestamp],
        ['id' => 'prune-workspace-live', 'panel' => 'workspace', 'payload' => '', 'last_activity' => now()->subMinutes(179)->timestamp],
    ]);
    $this->artisan('foundation:prune')->assertSuccessful();
    $this->assertDatabaseMissing('sessions', ['id' => 'prune-platform-expired']);
    $this->assertDatabaseHas('sessions', ['id' => 'prune-platform-live']);
    $this->assertDatabaseHas('sessions', ['id' => 'prune-workspace-live']);
});

test('F04 foreign panel sessions are rejected after cookie-name tampering', function () {
    $account = PlatformUser::factory()->create(['password' => 'acceptance-test-passphrase']);
    $id = $this->signIntoPanel($account);
    $this->withCookie('atelier_workspace_session', $id)->withCredentials()->getJson('http://app.atelier.test/api/v1/context')->assertUnauthorized();
    $this->get('http://unknown.atelier.test/login')->assertNotFound();
});

test('F04 normalized login rate limits report cooldown', function () {
    $email = Str::uuid().'@example.test';
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->postJson('http://app.atelier.test/login', ['email' => $attempt % 2 ? strtoupper($email) : $email, 'password' => 'invalid-passphrase'])->assertUnprocessable();
    }
    $this->postJson('http://app.atelier.test/login', ['email' => $email, 'password' => 'invalid-passphrase'])->assertTooManyRequests()->assertHeader('Retry-After');
});

test('F04 sensitive revocation requires a fresh password', function () {
    $account = PlatformUser::factory()->create(['password' => 'acceptance-test-passphrase']);
    $this->signIntoPanel($account);
    $this->travel(6)->minutes();
    $this->withCredentials()->deleteJson('http://admin.atelier.test/security/sessions')->assertForbidden();
    $response = $this->post('http://admin.atelier.test/confirm-access', ['password' => 'acceptance-test-passphrase'])->assertRedirect('/security');
    $this->withCookie('atelier_platform_session', $response->getCookie('atelier_platform_session')->getValue());
    $this->delete('http://admin.atelier.test/security/sessions')->assertRedirect('/login');
});

test('F04 failed password confirmation excludes the submitted password and duplicate CSRF field from old input', function () {
    $account = PlatformUser::factory()->create(['password' => 'acceptance-test-passphrase']);
    $this->signIntoPanel($account);
    $url = 'http://admin.atelier.test/confirm-access';

    // The test reuses the application across requests. Bind redirects to the next request's session.
    $this->app->forgetInstance('redirect');

    $response = $this->from($url)->post($url, [
        'password' => 'wrong-confirmation-passphrase',
        '_token' => Str::random(40),
    ])->assertRedirect($url);
    $session = platformValidationSession($response);
    $old = $session['_old_input'] ?? [];

    expect(array_key_exists('password', $old))->toBeFalse();
    expect(array_key_exists('_token', $old))->toBeFalse();
    expect($session['errors']['default']['messages']['password'] ?? [])->toContain('The password is incorrect.');
});

test('F05 full role matrix is wired through the authorization gate', function () {
    foreach (['owner', 'support', 'finance', 'operations', 'unknown'] as $role) {
        $account = PlatformUser::factory()->create(['role' => $role]);
        foreach (Permission::cases() as $permission) {
            expect(Gate::forUser($account)->allows($permission->value))->toBe($permission->allowed(Panel::Platform, $role));
        }
    }
    $tenant = Tenant::create(['name' => 'Matrix company', 'slug' => 'matrix-company']);
    app(TenantContext::class)->set($tenant->id);
    foreach (['owner', 'manager', 'estimator', 'sales', 'viewer', 'unknown'] as $role) {
        $account = User::factory()->create();
        DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $account->id, 'role' => $role, 'status' => 'active']);
        foreach (Permission::cases() as $permission) {
            expect(Gate::forUser($account)->allows($permission->value))->toBe($permission->allowed(Panel::Workspace, $role));
        }
    }
    app(TenantContext::class)->clear();
});

test('F05 mismatched tenant writes fail and role changes revoke sessions', function () {
    $tenant = Tenant::create(['name' => 'Write company', 'slug' => 'write-company']);
    $user = User::factory()->create();
    app(TenantContext::class)->set($tenant->id);
    $membership = new Membership;
    $membership->forceFill(['user_id' => $user->id, 'role' => 'viewer', 'status' => 'active'])->save();
    $version = $user->security_version;
    $membership->forceFill(['role' => 'manager'])->save();
    expect($user->fresh()->security_version)->toBe($version + 1);
    app(TenantContext::class)->set($tenant->id + 1);
    expect(fn () => $membership->save())->toThrow(LogicException::class);
    expect(fn () => $membership->delete())->toThrow(LogicException::class);
    app(TenantContext::class)->clear();
});
