<?php

use App\Domain\Identity\Panel;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, PanelSession::class);

test('one workspace token does not open another workspace the member belongs to', function () {
    $this->withCredentials();
    $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $home = Tenant::create(['name' => 'Home studio', 'slug' => 'token-'.Str::ulid()]);
    $other = Tenant::create(['name' => 'Other studio', 'slug' => 'token-'.Str::ulid()]);
    foreach ([$home, $other] as $tenant) {
        DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $user->id, 'role' => 'sales', 'status' => 'active']);
    }
    $tokens = app(WorkspaceDeviceToken::class);
    $otherToken = $tokens->ensureTenantToken($other->id)['token'];
    $base = 'http://app.atelier.test';
    $cookie = Panel::Workspace->cookie();

    // Signing in proves the home workspace's token only.
    $this->signIntoPanel($user);
    $this->get($base.'/leads')->assertOk();

    $switch = $this->post($base.'/tenants/switch', ['tenant' => $other->public_id])->assertRedirect();
    $this->withCookie($cookie, $switch->getCookie($cookie)->getValue());
    $this->get($base.'/leads')->assertRedirect($base.'/workspace-token');
    $this->getJson($base.'/api/v1/leads')->assertForbidden();
    $this->get($base.'/workspace-token')->assertOk()->assertSee('Other studio')->assertSee('Go back to Home studio');

    $this->postJson($base.'/workspace-token', ['workspace_token' => 'WS-0000-0000-0000-0000'])->assertJsonValidationErrors('workspace_token');
    $this->postJson($base.'/workspace-token', ['workspace_token' => $otherToken === '0000' ? '0001' : '0000'])->assertJsonValidationErrors('workspace_token');
    $this->get($base.'/leads')->assertRedirect($base.'/workspace-token');

    $this->post($base.'/workspace-token', ['workspace_token' => $otherToken])->assertRedirect();
    $this->get($base.'/leads')->assertOk();

    // Rotating the token keeps devices that were already admitted.
    $tokens->rotateTenantToken($other->id);
    $this->get($base.'/leads')->assertOk();
});

test('an owner opens their own workspace without re-entering its token', function () {
    $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $member = Tenant::create(['name' => 'Member studio', 'slug' => 'token-'.Str::ulid()]);
    $owned = Tenant::create(['name' => 'Owned studio', 'slug' => 'token-'.Str::ulid()]);
    DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $member->id, 'user_id' => $user->id, 'role' => 'sales', 'status' => 'active']);
    DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $owned->id, 'user_id' => $user->id, 'role' => 'owner', 'status' => 'active']);
    app(WorkspaceDeviceToken::class)->ensureTenantToken($owned->id);
    $base = 'http://app.atelier.test';
    $cookie = Panel::Workspace->cookie();

    $this->signIntoPanel($user);
    $switch = $this->post($base.'/tenants/switch', ['tenant' => $owned->public_id])->assertRedirect();
    $this->withCookie($cookie, $switch->getCookie($cookie)->getValue());
    $this->get($base.'/leads')->assertOk();
});
