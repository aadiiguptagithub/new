<?php

use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const TEAM_REFUSAL_OWNER_RULE = 'At least one active workspace owner is required.';
const TEAM_REFUSAL_SEAT_HINT = 'Increase Team seats for this plan/company or upgrade in Billing.';
const TEAM_REFUSAL_PAGE = 'http://app.atelier.test/settings/team-and-roles';

function teamRefusalMember(Tenant $tenant, string $role, string $status = 'active'): array
{
    $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $publicId = (string) Str::ulid();
    DB::table('memberships')->insert([
        'public_id' => $publicId, 'tenant_id' => $tenant->id, 'user_id' => $user->id,
        'role' => $role, 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return ['user' => $user, 'membership' => $publicId];
}

function teamRefusalOwnMembership(array $company): string
{
    return (string) DB::table('memberships')->where('tenant_id', $company['tenant']->id)->where('user_id', $company['user']->id)->value('public_id');
}

function teamRefusalState(string $membership): string
{
    $row = DB::table('memberships')->where('public_id', $membership)->first(['role', 'status']);

    return $row->role.'/'.$row->status;
}

test('the only owner cannot give up owner access and the refusal says nothing about seats', function (string $role, string $status) {
    $company = $this->entitlementFixture(false);
    $own = teamRefusalOwnMembership($company);
    $this->signIntoPanel($company['user']);

    // Twice: a repeated click is refused the same way.
    foreach ([1, 2] as $attempt) {
        $this->from(TEAM_REFUSAL_PAGE)->followingRedirects()
            ->patch("http://app.atelier.test/team/members/{$own}", ['role_choice' => $role, 'status' => $status])
            ->assertOk()->assertSee(TEAM_REFUSAL_OWNER_RULE)->assertDontSee('Increase Team seats');
        expect(teamRefusalState($own))->toBe('owner/active');
    }
    $this->get(TEAM_REFUSAL_PAGE)->assertOk();
})->with([
    'to manager' => ['manager', 'active'],
    'to BOQ lead' => ['boq_lead', 'active'],
    'to BOQ maker' => ['estimator', 'active'],
    'to sales' => ['sales', 'active'],
    'to site visitor lead' => ['site_visitor_lead', 'active'],
    'to site visitor' => ['site_visitor', 'active'],
    'to viewer' => ['viewer', 'active'],
    'suspended as owner' => ['owner', 'suspended'],
    'suspended as manager' => ['manager', 'suspended'],
]);

test('the refusal is shown on the page without the seat advice', function () {
    $company = $this->entitlementFixture(false);
    $own = teamRefusalOwnMembership($company);
    $this->signIntoPanel($company['user']);

    $this->from(TEAM_REFUSAL_PAGE)->followingRedirects()
        ->patch("http://app.atelier.test/team/members/{$own}", ['role_choice' => 'manager', 'status' => 'active'])
        ->assertOk()->assertSee(TEAM_REFUSAL_OWNER_RULE)->assertDontSee('Increase Team seats');
});

test('an owner who is not active does not count as the other owner', function (string $otherOwnerStatus) {
    $company = $this->entitlementFixture(false);
    $own = teamRefusalOwnMembership($company);
    teamRefusalMember($company['tenant'], 'owner', $otherOwnerStatus);
    $this->signIntoPanel($company['user']);

    $this->from(TEAM_REFUSAL_PAGE)->followingRedirects()
        ->patch("http://app.atelier.test/team/members/{$own}", ['role_choice' => 'manager', 'status' => 'active'])
        ->assertOk()->assertSee(TEAM_REFUSAL_OWNER_RULE)->assertDontSee('Increase Team seats');
    expect(teamRefusalState($own))->toBe('owner/active');
})->with(['suspended', 'revoked', 'invited']);

test('with a second active owner either owner can step down', function (string $role, string $status) {
    $company = $this->entitlementFixture(false);
    $own = teamRefusalOwnMembership($company);
    $second = teamRefusalMember($company['tenant'], 'owner');
    $this->signIntoPanel($company['user']);

    $this->from(TEAM_REFUSAL_PAGE)->followingRedirects()
        ->patch("http://app.atelier.test/team/members/{$second['membership']}", ['role_choice' => $role, 'status' => $status])
        ->assertOk()->assertSee('Co-worker role and access saved.')->assertDontSee(TEAM_REFUSAL_OWNER_RULE);
    expect(teamRefusalState($second['membership']))->toBe($role.'/'.$status)
        ->and(teamRefusalState($own))->toBe('owner/active');

    // Now the first owner is the last one again.
    $this->from(TEAM_REFUSAL_PAGE)->followingRedirects()
        ->patch("http://app.atelier.test/team/members/{$own}", ['role_choice' => 'manager', 'status' => 'active'])
        ->assertOk()->assertSee(TEAM_REFUSAL_OWNER_RULE)->assertDontSee('Increase Team seats');
})->with([
    'made manager' => ['manager', 'active'],
    'made viewer' => ['viewer', 'active'],
    'suspended' => ['owner', 'suspended'],
]);

test('adding the only owner again with a lower role is refused with the owner rule only', function (string $role) {
    $company = $this->entitlementFixture(false);
    $own = teamRefusalOwnMembership($company);
    $this->signIntoPanel($company['user']);

    $this->from(TEAM_REFUSAL_PAGE)->followingRedirects()
        ->post('http://app.atelier.test/team/members', ['team_form' => 'add-member', 'name' => 'Same person', 'email' => $company['user']->email, 'role_choice' => $role, 'initial_password' => 'a-long-enough-password'])
        ->assertOk()->assertSee(TEAM_REFUSAL_OWNER_RULE)->assertDontSee('Increase Team seats');
    expect(teamRefusalState($own))->toBe('owner/active')
        ->and(DB::table('memberships')->where('tenant_id', $company['tenant']->id)->count())->toBe(1);
})->with(['manager', 'sales', 'viewer']);

test('a full plan still tells the owner to add seats', function (string $role, bool $withPassword) {
    $company = $this->entitlementFixture();
    $tenantId = $company['tenant']->id;
    $used = (int) DB::table('entitlement_usage')->where('tenant_id', $tenantId)->where('resource', 'seats')->value('used');
    DB::table('plan_versions')->where('id', DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->value('plan_version_id'))->update(['seat_limit' => $used]);
    $this->signIntoPanel($company['user']);
    $email = 'full-plan-'.Str::lower(Str::random(8)).'@example.test';

    $this->from(TEAM_REFUSAL_PAGE)->followingRedirects()->post('http://app.atelier.test/team/members', array_filter([
        'team_form' => 'add-member', 'name' => 'One too many', 'email' => $email, 'role_choice' => $role, 'initial_password' => $withPassword ? 'a-long-enough-password' : null,
    ]))->assertOk()->assertSee('limit has been reached. '.TEAM_REFUSAL_SEAT_HINT);
    expect(User::query()->where('email', $email)->exists())->toBeFalse()
        ->and(DB::table('memberships')->where('tenant_id', $tenantId)->count())->toBe(1)
        ->and((int) DB::table('entitlement_usage')->where('tenant_id', $tenantId)->where('resource', 'seats')->value('used'))->toBe($used);
})->with([
    'sales with password' => ['sales', true],
    'manager with password' => ['manager', true],
    'viewer by e-mail set-up' => ['viewer', false],
    'second owner' => ['owner', true],
]);

test('re-activating a suspended co-worker on a full plan asks for seats, and one free seat lets them back', function () {
    $company = $this->entitlementFixture();
    $tenantId = $company['tenant']->id;
    $versionId = DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->value('plan_version_id');
    $suspended = teamRefusalMember($company['tenant'], 'sales', 'suspended');
    $used = (int) DB::table('entitlement_usage')->where('tenant_id', $tenantId)->where('resource', 'seats')->value('used');
    DB::table('plan_versions')->where('id', $versionId)->update(['seat_limit' => $used]);
    $this->signIntoPanel($company['user']);

    $this->from(TEAM_REFUSAL_PAGE)->followingRedirects()
        ->patch("http://app.atelier.test/team/members/{$suspended['membership']}", ['role_choice' => 'sales', 'status' => 'active'])
        ->assertOk()->assertSee('limit has been reached. '.TEAM_REFUSAL_SEAT_HINT);
    expect(teamRefusalState($suspended['membership']))->toBe('sales/suspended');

    DB::table('plan_versions')->where('id', $versionId)->update(['seat_limit' => $used + 1]);
    $this->from(TEAM_REFUSAL_PAGE)->followingRedirects()
        ->patch("http://app.atelier.test/team/members/{$suspended['membership']}", ['role_choice' => 'sales', 'status' => 'active'])
        ->assertOk()->assertSee('Co-worker role and access saved.');
    expect(teamRefusalState($suspended['membership']))->toBe('sales/active');
});

test('a co-worker without team rights cannot change access, and another studio is not found', function (string $role) {
    $company = $this->entitlementFixture(false);
    $other = $this->entitlementFixture(false);
    $own = teamRefusalOwnMembership($company);
    $actor = teamRefusalMember($company['tenant'], $role);
    $target = teamRefusalMember($company['tenant'], 'viewer');
    $this->signIntoPanel($actor['user']);

    $this->get(TEAM_REFUSAL_PAGE)->assertForbidden();
    $this->get('http://app.atelier.test/team')->assertForbidden();
    $this->patch("http://app.atelier.test/team/members/{$target['membership']}", ['role_choice' => 'manager', 'status' => 'active'])->assertForbidden();
    $this->patch("http://app.atelier.test/team/members/{$own}", ['role_choice' => 'viewer', 'status' => 'suspended'])->assertForbidden();
    $this->post('http://app.atelier.test/team/members', ['name' => 'Friend', 'email' => 'friend-'.Str::lower(Str::random(6)).'@example.test', 'role_choice' => 'owner', 'initial_password' => 'a-long-enough-password'])->assertForbidden();
    $this->post('http://app.atelier.test/team/roles', ['name' => 'Everything', 'permissions' => ['team.manage', 'company.manage']])->assertForbidden();
    expect(teamRefusalState($target['membership']))->toBe('viewer/active')
        ->and(teamRefusalState($own))->toBe('owner/active')
        ->and(DB::table('memberships')->where('tenant_id', $company['tenant']->id)->count())->toBe(3)
        ->and(DB::table('workspace_roles')->where('tenant_id', $company['tenant']->id)->count())->toBe(0);

    $this->signIntoPanel($company['user']);
    $this->patch('http://app.atelier.test/team/members/'.teamRefusalOwnMembership($other), ['role_choice' => 'viewer', 'status' => 'suspended'])->assertNotFound();
    expect(teamRefusalState(teamRefusalOwnMembership($other)))->toBe('owner/active');
})->with(['manager', 'boq_lead', 'estimator', 'sales', 'site_visitor_lead', 'site_visitor', 'viewer']);
