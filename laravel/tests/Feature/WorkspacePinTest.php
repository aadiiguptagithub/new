<?php

use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, PanelSession::class);

function pinStudio(string $role = 'sales'): array
{
    $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $tenant = Tenant::create(['name' => 'PIN studio', 'slug' => 'pin-'.Str::ulid()]);
    DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $user->id, 'role' => $role, 'status' => 'active']);

    return [$user, $tenant];
}

test('the workspace token is a 4-digit PIN and an old long token is replaced by one', function () {
    [, $tenant] = pinStudio();
    $tokens = app(WorkspaceDeviceToken::class);

    $first = $tokens->ensureTenantToken($tenant->id);
    expect($first['token'])->toMatch('/^\d{4}$/')->and($first['hint'])->toBe('');
    expect($tokens->ensureTenantToken($tenant->id)['token'])->toBe($first['token']);

    // A new PIN is never the one it replaces.
    $seen = [$first['token']];
    for ($i = 0; $i < 5; $i++) {
        $next = $tokens->rotateTenantToken($tenant->id)['token'];
        expect($next)->toMatch('/^\d{4}$/')->not->toBe(end($seen));
        $seen[] = $next;
    }

    // A workspace still holding a token in the old format gets a PIN the next time it is read.
    $old = 'WS-AB12-CD34-EF56-0789';
    DB::table('tenants')->where('id', $tenant->id)->update([
        'workspace_token_hash' => $tokens->hashToken($old),
        'workspace_token_encrypted' => Crypt::encryptString($old),
        'workspace_token_hint' => '0789',
    ]);
    $healed = $tokens->ensureTenantToken($tenant->id);
    expect($healed['token'])->toMatch('/^\d{4}$/')
        ->and($tokens->verifyForTenant($tenant->id, $old))->toBeFalse()
        ->and($tokens->verifyForTenant($tenant->id, $healed['token']))->toBeTrue()
        ->and(DB::table('tenants')->where('id', $tenant->id)->value('workspace_token_hint'))->toBe('');
});

test('a member of two workspaces never gets the same PIN for both', function () {
    [$user, $home] = pinStudio();
    $tokens = app(WorkspaceDeviceToken::class);
    $homePin = $tokens->ensureTenantToken($home->id)['token'];
    $other = Tenant::create(['name' => 'Second studio', 'slug' => 'pin-'.Str::ulid()]);
    DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $other->id, 'user_id' => $user->id, 'role' => 'sales', 'status' => 'active']);

    for ($i = 0; $i < 25; $i++) {
        expect($tokens->rotateTenantToken($other->id)['token'])->not->toBe($homePin);
    }
});

test('sign-in asks for the 4-digit PIN and rejects anything that is not four digits', function () {
    $this->withCredentials();
    [$user, $tenant] = pinStudio('owner');
    $pin = app(WorkspaceDeviceToken::class)->ensureTenantToken($tenant->id)['token'];
    $base = 'http://app.atelier.test';

    $login = $this->post($base.'/login', ['email' => $user->email, 'password' => 'acceptance-test-passphrase'])->assertRedirect('/login/workspace-token');
    $this->withCookie('atelier_workspace_session', $login->getCookie('atelier_workspace_session')->getValue());

    $this->get($base.'/login/workspace-token')->assertOk()
        ->assertSee('Enter workspace PIN')->assertSee('maxlength="4"', false)->assertSee('inputmode="numeric"', false)
        ->assertDontSee('WS-XXXX');
    foreach (['123', '12345', '12a4', 'WS-AB12-CD34-EF56-0789'] as $bad) {
        $this->postJson($base.'/login/workspace-token', ['workspace_token' => $bad])
            ->assertJsonValidationErrors(['workspace_token' => 'Enter the 4-digit workspace PIN.']);
    }
    $this->post($base.'/login/workspace-token', ['workspace_token' => $pin])->assertRedirect('/');
});

test('ten wrong PINs lock the member for the day even across new sign-ins', function () {
    $this->withCredentials();
    [$user, $tenant] = pinStudio('owner');
    $tokens = app(WorkspaceDeviceToken::class);
    $pin = $tokens->ensureTenantToken($tenant->id)['token'];
    $wrong = $pin === '0000' ? '0001' : '0000';
    $base = 'http://app.atelier.test';
    $signIn = function () use ($user, $base): void {
        // The form also has a per-minute request limit; step past it so only the daily PIN lock is tested.
        $this->travel(2)->minutes();
        $login = $this->post($base.'/login', ['email' => $user->email, 'password' => 'acceptance-test-passphrase'])->assertRedirect('/login/workspace-token');
        $this->withCookie('atelier_workspace_session', $login->getCookie('atelier_workspace_session')->getValue());
    };

    // Two sign-ins with five wrong PINs each use up the day's ten guesses.
    foreach ([1, 2] as $round) {
        $signIn();
        for ($i = 1; $i <= 4; $i++) {
            $this->postJson($base.'/login/workspace-token', ['workspace_token' => $wrong])->assertJsonValidationErrors('workspace_token');
        }
        $this->post($base.'/login/workspace-token', ['workspace_token' => $wrong])->assertRedirect('/login');
    }
    expect($tokens->locked($user))->toBeTrue();

    // Now even the right PIN is refused.
    $signIn();
    $this->post($base.'/login/workspace-token', ['workspace_token' => $pin])->assertRedirect('/login');
    expect($tokens->locked($user))->toBeTrue();

    // A correct PIN before the limit clears the count.
    $tokens->clearMisses($user);
    $signIn();
    $this->postJson($base.'/login/workspace-token', ['workspace_token' => $wrong])->assertJsonValidationErrors('workspace_token');
    $this->post($base.'/login/workspace-token', ['workspace_token' => $pin])->assertRedirect('/');
    expect($tokens->locked($user))->toBeFalse();
});

test('team page shows the PIN but the workspace cannot change it', function () {
    $this->withCredentials();
    [$user, $tenant] = pinStudio('owner');
    $tokens = app(WorkspaceDeviceToken::class);
    $pin = $tokens->ensureTenantToken($tenant->id)['token'];
    $this->signIntoPanel($user);
    $base = 'http://app.atelier.test';

    $this->get($base.'/settings/team-and-roles')->assertOk()
        ->assertSee('Workspace PIN')->assertSee('Current PIN')->assertSee($pin)
        ->assertSee('contact the SaaS Admin')
        ->assertDontSee('New PIN')->assertDontSee('workspace-token/rotate');
    // Only the SaaS Admin issues a PIN.
    $this->post($base.'/team/workspace-token/rotate')->assertNotFound();
    expect($tokens->ensureTenantToken($tenant->id)['token'])->toBe($pin);
});

test('two companies never get the same PIN', function () {
    [, $first] = pinStudio();
    [, $second] = pinStudio();
    $tokens = new class extends WorkspaceDeviceToken
    {
        public array $next = [];

        public function generatePlainToken(): string
        {
            return array_shift($this->next) ?? parent::generatePlainToken();
        }
    };
    $pin = $tokens->ensureTenantToken($first->id)['token'];

    // The number the first company already has comes up twice for the second one and is passed over.
    $tokens->next = [$pin, $pin];
    expect($tokens->ensureTenantToken($second->id)['token'])->not->toBe($pin)
        ->and($tokens->next)->toBe([])
        ->and($tokens->ensureTenantToken($first->id)['token'])->toBe($pin);
});
