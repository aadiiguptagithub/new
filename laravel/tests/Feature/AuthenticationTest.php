<?php

use App\Domain\Identity\Actions\RevokeSessions;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

uses(DatabaseTransactions::class);

test('F04 platform password login enters the panel directly with a host-only HttpOnly cookie and no MFA challenge', function () {
    $this->withCredentials();
    $account = PlatformUser::factory()->create();
    $response = $this->post('http://admin.atelier.test/login', ['email' => $account->email, 'password' => 'test-only-long-passphrase']);
    $response->assertRedirect('/');
    $cookie = $response->getCookie('atelier_platform_session');
    expect($cookie)->not->toBeNull();
    expect($cookie->getDomain())->toBeNull();
    expect($cookie->isHttpOnly())->toBeTrue();

    $this->withCookie('atelier_platform_session', $cookie->getValue())
        ->get('http://admin.atelier.test/security')
        ->assertOk()
        ->assertDontSee('authenticator')
        ->assertDontSee('MFA');

    $this->get('http://admin.atelier.test/two-factor-challenge')->assertNotFound();
});

test('F04 platform credentials cannot sign into the workspace provider', function () {
    $account = PlatformUser::factory()->create();
    $this->postJson('http://app.atelier.test/login', ['email' => $account->email, 'password' => 'test-only-long-passphrase'])->assertUnprocessable()->assertJsonValidationErrors('email')->assertJsonPath('errors.email.0', 'These credentials could not be verified.');
});

test('F04 reset brokers do not share tokens between identity providers', function () {
    $platform = PlatformUser::factory()->create();
    $user = User::factory()->create(['email' => $platform->email]);
    $token = Password::broker('platform_users')->createToken($platform);
    expect(Password::broker('users')->tokenExists($user, $token))->toBeFalse();
});

test('F04 revocation is scoped by provider even when internal IDs collide', function () {
    $account = PlatformUser::factory()->create();
    foreach (['platform', 'workspace'] as $panel) {
        DB::table('sessions')->insert(['id' => $panel.'-test-session', 'panel' => $panel, 'user_id' => $account->id, 'payload' => '', 'last_activity' => time()]);
    }
    app(RevokeSessions::class)->handle($account);
    $this->assertDatabaseMissing('sessions', ['id' => 'platform-test-session']);
    $this->assertDatabaseHas('sessions', ['id' => 'workspace-test-session']);
});

test('workspace shell renders after the PIN step without MFA controls or an account security link', function () {
    $this->withCredentials();
    $user = User::factory()->create(['password' => 'test-only-long-passphrase']);
    $tenant = Tenant::create(['name' => 'Security Studio', 'slug' => 'security-'.Str::lower((string) Str::ulid())]);
    DB::table('memberships')->insert([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'role' => 'owner',
        'status' => 'active',
    ]);

    $login = $this->post('http://app.atelier.test/login', ['email' => $user->email, 'password' => 'test-only-long-passphrase'])
        ->assertRedirect('/login/workspace-token');
    $token = app(WorkspaceDeviceToken::class)->ensureTenantToken($tenant->id)['token'];
    $verified = $this->withCookie('atelier_workspace_session', $login->getCookie('atelier_workspace_session')->getValue())
        ->post('http://app.atelier.test/login/workspace-token', ['workspace_token' => $token])
        ->assertRedirect('/');

    $this->withCookie('atelier_workspace_session', $verified->getCookie('atelier_workspace_session')->getValue())
        ->get('http://app.atelier.test/account/workspaces')
        ->assertOk()
        ->assertSee('Leads')
        ->assertSee('BOQ Builder')
        ->assertSee('Knowledge Base')
        ->assertDontSee('Studio Settings')
        ->assertDontSee('Account Security')
        ->assertSee('Plan & Billing')
        ->assertDontSee('Turn MFA');

    $this->post('http://app.atelier.test/security/mfa/toggle')->assertNotFound();
});
