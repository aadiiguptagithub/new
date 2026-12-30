<?php

use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const TEAM_CREDENTIAL_PASSWORD = 'acceptance-test-passphrase';

function teamCredentialMember(Tenant $tenant, string $role = 'sales', string $status = 'active', ?User $user = null): array
{
    $user ??= User::factory()->create(['password' => TEAM_CREDENTIAL_PASSWORD]);
    $publicId = (string) Str::ulid();
    DB::table('memberships')->insert([
        'public_id' => $publicId, 'tenant_id' => $tenant->id, 'user_id' => $user->id,
        'role' => $role, 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return ['user' => $user, 'membership' => $publicId];
}

function teamCredentialUrl(string $membership): string
{
    return "http://app.atelier.test/team/members/{$membership}/send-credentials";
}

test('a workspace owner cannot take over an account that belongs to another workspace', function () {
    $this->withCredentials();
    $attacker = $this->entitlementFixture(false);
    $victimWorkspace = $this->entitlementFixture(false);
    $victim = $victimWorkspace['user'];
    $versionBefore = (int) $victim->security_version;

    $this->signIntoPanel($attacker['user']);
    $added = $this->postJson('http://app.atelier.test/team/members', [
        'name' => 'Victim', 'email' => $victim->email, 'role_choice' => 'viewer',
    ])->assertCreated()->json();
    expect($added['pending_invitation'])->toBeTrue();
    $membership = $added['membership_public_id'];
    $status = fn (): string => (string) DB::table('memberships')->where('public_id', $membership)->value('status');

    // Suspending and re-activating must not skip the invitation the person never accepted.
    $this->patchJson("http://app.atelier.test/team/members/{$membership}", ['role_choice' => 'viewer', 'status' => 'suspended'])->assertOk();
    $this->patchJson("http://app.atelier.test/team/members/{$membership}", ['role_choice' => 'viewer', 'status' => 'active'])
        ->assertUnprocessable()->assertJsonValidationErrors('status');
    expect($status())->toBe('suspended');

    // Adding the same email again only re-sends the invitation.
    $this->postJson('http://app.atelier.test/team/members', [
        'name' => 'Victim', 'email' => $victim->email, 'role_choice' => 'viewer',
    ])->assertCreated();
    expect($status())->toBe('invited');

    $this->postJson(teamCredentialUrl($membership), ['new_password' => 'attacker-chosen-password', 'admin_password' => TEAM_CREDENTIAL_PASSWORD])
        ->assertUnprocessable()->assertJsonValidationErrors('team');

    $victim->refresh();
    expect(Hash::check(TEAM_CREDENTIAL_PASSWORD, $victim->password))->toBeTrue()
        ->and((int) $victim->security_version)->toBe($versionBefore);
});

test('a password cannot be set for an active member who also uses another workspace', function () {
    $this->withCredentials();
    $company = $this->entitlementFixture(false);
    $other = $this->entitlementFixture(false);
    $shared = teamCredentialMember($company['tenant']);
    teamCredentialMember($other['tenant'], 'sales', 'active', $shared['user']);

    $this->signIntoPanel($company['user']);
    $this->postJson(teamCredentialUrl($shared['membership']), ['new_password' => 'attacker-chosen-password', 'admin_password' => TEAM_CREDENTIAL_PASSWORD])
        ->assertUnprocessable()->assertJsonValidationErrors('team');

    expect(Hash::check(TEAM_CREDENTIAL_PASSWORD, $shared['user']->refresh()->password))->toBeTrue();
});

test('an owner can set the password of a member who only belongs to this workspace and old sessions end', function () {
    $this->withCredentials();
    $company = $this->entitlementFixture(false);
    $member = teamCredentialMember($company['tenant']);
    $versionBefore = (int) $member['user']->security_version;

    $this->signIntoPanel($company['user']);
    $this->post(teamCredentialUrl($member['membership']), ['new_password' => 'fresh-member-password-1', 'admin_password' => TEAM_CREDENTIAL_PASSWORD])
        ->assertRedirect();

    $user = $member['user']->refresh();
    expect(Hash::check('fresh-member-password-1', $user->password))->toBeTrue()
        ->and((int) $user->security_version)->toBeGreaterThan($versionBefore);
});

test('credentials are refused for owners, for yourself, for inactive members and without your own password', function () {
    $this->withCredentials();
    $company = $this->entitlementFixture(false);
    $ownerMembership = (string) DB::table('memberships')->where('tenant_id', $company['tenant']->id)->where('user_id', $company['user']->id)->value('public_id');
    $coOwner = teamCredentialMember($company['tenant'], 'owner');
    $suspended = teamCredentialMember($company['tenant'], 'sales', 'suspended');
    $member = teamCredentialMember($company['tenant']);
    $payload = ['new_password' => 'attacker-chosen-password', 'admin_password' => TEAM_CREDENTIAL_PASSWORD];

    $this->signIntoPanel($company['user']);
    $this->postJson(teamCredentialUrl($ownerMembership), $payload)->assertForbidden();
    $this->postJson(teamCredentialUrl($coOwner['membership']), $payload)->assertForbidden();
    $this->postJson(teamCredentialUrl($suspended['membership']), $payload)->assertUnprocessable();
    $this->postJson(teamCredentialUrl($member['membership']), ['new_password' => 'attacker-chosen-password', 'admin_password' => 'not-the-owner-password'])
        ->assertUnprocessable()->assertJsonValidationErrors('admin_password');

    foreach ([$coOwner, $suspended, $member] as $untouched) {
        expect(Hash::check(TEAM_CREDENTIAL_PASSWORD, $untouched['user']->refresh()->password))->toBeTrue();
    }
});
