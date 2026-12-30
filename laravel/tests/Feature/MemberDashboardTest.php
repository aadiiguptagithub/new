<?php

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('the workspace home page loads for a team member who is not the owner', function () {
    $company = $this->entitlementFixture();
    $member = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    DB::table('memberships')->insert([
        'public_id' => (string) Str::ulid(), 'tenant_id' => $company['tenant']->id, 'user_id' => $member->id,
        'role' => 'sales', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->signIntoPanel($member);
    $this->get('http://app.atelier.test/')->assertOk();
});
