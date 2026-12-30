<?php

use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(DatabaseTransactions::class);

test('F05 authenticated tenant A cannot select tenant B and suspension removes workspace access', function () {
    $user = User::factory()->create(['password' => 'isolated-test-passphrase']);
    $a = Tenant::create(['name' => 'Tenant A', 'slug' => 'http-fixture-a']);
    $b = Tenant::create(['name' => 'Tenant B', 'slug' => 'http-fixture-b']);
    DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $a->id, 'user_id' => $user->id, 'role' => 'owner', 'status' => 'active']);
    $response = $this->post('http://app.atelier.test/login', ['email' => $user->email, 'password' => 'isolated-test-passphrase']);
    $response->assertRedirect('/login/workspace-token');
    $this->withCookie('atelier_workspace_session', $response->getCookie('atelier_workspace_session')->getValue());
    $response = $this->post('http://app.atelier.test/login/workspace-token', ['workspace_token' => app(WorkspaceDeviceToken::class)->ensureTenantToken($a->id)['token']]);
    $response->assertRedirect('/');
    $this->withCookie('atelier_workspace_session', $response->getCookie('atelier_workspace_session')->getValue());
    $this->withCredentials()->getJson('http://app.atelier.test/api/v1/context')->assertOk()->assertExactJson(['tenant' => $a->public_id, 'role' => 'owner']);
    $this->post('http://app.atelier.test/tenants/switch', ['tenant' => $b->public_id])->assertNotFound();
    $a->forceFill(['status' => 'suspended'])->save();
    $this->getJson('http://app.atelier.test/api/v1/context')->assertForbidden();
});
