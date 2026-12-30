<?php

use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, PanelSession::class);

test('F05 membership policy returns safe own data and 404 for foreign tenant identifiers', function () {
    $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $other = User::factory()->create();
    $a = Tenant::create(['name' => '<script>unsafe()</script>', 'slug' => 'policy-a']);
    $b = Tenant::create(['name' => 'Other company', 'slug' => 'policy-b']);
    $ownId = (string) Str::ulid();
    $foreignId = (string) Str::ulid();
    $peerId = (string) Str::ulid();
    DB::table('memberships')->insert([
        ['public_id' => $ownId, 'tenant_id' => $a->id, 'user_id' => $user->id, 'role' => 'owner', 'status' => 'active'],
        ['public_id' => $foreignId, 'tenant_id' => $b->id, 'user_id' => $other->id, 'role' => 'owner', 'status' => 'active'],
        ['public_id' => $peerId, 'tenant_id' => $a->id, 'user_id' => $other->id, 'role' => 'viewer', 'status' => 'active'],
    ]);
    $this->signIntoPanel($user);
    $this->withCredentials()->getJson('http://app.atelier.test/api/v1/memberships/'.$ownId)->assertOk()->assertExactJson(['membership' => $ownId, 'role' => 'owner']);
    $this->getJson('http://app.atelier.test/api/v1/memberships/'.$foreignId)->assertNotFound();
    $this->getJson('http://app.atelier.test/api/v1/memberships/'.$peerId)->assertForbidden();
    $this->get('http://app.atelier.test/')->assertOk()->assertSee('&lt;script&gt;', false)->assertDontSee('<script>unsafe()</script>', false);
    $this->getJson('http://app.atelier.test/?role=owner%27%20OR%201=1')->assertUnprocessable();
    $this->postJson('http://app.atelier.test/tenants/switch', ['tenant' => $a->public_id, 'role' => 'owner'])->assertUnprocessable();
    foreach (['exports/'.$foreignId, 'clients/'.$foreignId.'/files/1', 'projects/'.$foreignId.'/documents'] as $path) {
        $this->getJson('http://app.atelier.test/'.$path)->assertNotFound();
    }
});
