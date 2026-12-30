<?php

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\WorkspaceRoles;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PlanCatalogue;

uses(DatabaseTransactions::class, EntitlementFixture::class, PlanCatalogue::class);

/**
 * SaaS Admin > Company > Manage member access must know every built-in workspace role,
 * so a Site Visitor, Site Visitor Lead or BOQ Lead can be suspended without losing the role.
 *
 * @return array{company: Tenant, url: string, member: Closure(string): string}
 */
function memberRoleCompany(): array
{
    $company = Tenant::create(['name' => 'Member roles studio', 'slug' => 'member-roles-'.Str::lower((string) Str::ulid())]);
    $member = function (string $role) use ($company): string {
        $id = (string) Str::ulid();
        DB::table('memberships')->insert(['tenant_id' => $company->id, 'user_id' => User::factory()->create()->id, 'public_id' => $id, 'role' => $role, 'status' => 'active']);

        return $id;
    };

    return ['company' => $company, 'url' => 'http://admin.atelier.test/api/v1/platform/companies/'.$company->public_id.'/members/', 'member' => $member];
}

function memberRolePayload(int $revision, string $role, string $status): array
{
    return ['request_key' => (string) Str::uuid(), 'revision' => $revision, 'role' => $role, 'status' => $status];
}

test('the member role list is every built-in workspace role except the owner', function () {
    expect(WorkspaceRoles::memberRoles())->toBe(['manager', 'boq_lead', 'estimator', 'sales', 'site_visitor', 'site_visitor_lead', 'viewer'])
        ->and(WorkspaceRoles::memberRoles())->not->toContain('owner');
});

test('SaaS Admin can suspend and bring back a member of any built-in role without changing the role', function (string $role) {
    $this->planActor();
    ['company' => $company, 'url' => $url, 'member' => $member] = memberRoleCompany();
    $id = $member($role);
    $this->withCredentials()->patchJson($url.$id, memberRolePayload(1, $role, 'suspended'))->assertOk()->assertJsonPath('revision', 2);
    $this->assertDatabaseHas('memberships', ['public_id' => $id, 'role' => $role, 'status' => 'suspended']);
    $this->patchJson($url.$id, memberRolePayload(2, $role, 'active'))->assertOk()->assertJsonPath('revision', 3);
    $this->assertDatabaseHas('memberships', ['public_id' => $id, 'role' => $role, 'status' => 'active']);
    $this->patchJson($url.$id, memberRolePayload(3, $role, 'revoked'))->assertOk();
    $this->assertDatabaseHas('memberships', ['public_id' => $id, 'role' => $role, 'status' => 'revoked']);
    // A revoked membership stays closed here.
    $this->patchJson($url.$id, memberRolePayload(4, $role, 'active'))->assertForbidden();
    expect(DB::table('platform_audit_events')->where('tenant_id', $company->id)->where('action', 'company.member-updated')->count())->toBe(3);
})->with(['manager', 'boq_lead', 'estimator', 'sales', 'site_visitor', 'site_visitor_lead', 'viewer']);

test('SaaS Admin can move a member to any built-in role', function (string $from, string $to) {
    $this->planActor();
    ['url' => $url, 'member' => $member] = memberRoleCompany();
    $id = $member($from);
    $this->withCredentials()->patchJson($url.$id, memberRolePayload(1, $to, 'active'))->assertOk();
    $this->assertDatabaseHas('memberships', ['public_id' => $id, 'role' => $to, 'status' => 'active', 'custom_role_id' => null]);
})->with([
    'sales to site visitor' => ['sales', 'site_visitor'],
    'site visitor to visitor lead' => ['site_visitor', 'site_visitor_lead'],
    'estimator to BOQ lead' => ['estimator', 'boq_lead'],
    'BOQ lead to estimator' => ['boq_lead', 'estimator'],
    'visitor lead to manager' => ['site_visitor_lead', 'manager'],
    'manager to viewer' => ['manager', 'viewer'],
    'viewer to sales' => ['viewer', 'sales'],
]);

test('the member form refuses the owner role, unknown roles, a missing role and a wrong status', function (array $change, string $field) {
    $this->planActor();
    ['url' => $url, 'member' => $member] = memberRoleCompany();
    $id = $member('site_visitor');
    $this->withCredentials()->patchJson($url.$id, array_replace(memberRolePayload(1, 'site_visitor', 'suspended'), $change))
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->assertDatabaseHas('memberships', ['public_id' => $id, 'role' => 'site_visitor', 'status' => 'active']);
})->with([
    'owner role' => [['role' => 'owner'], 'role'],
    'unknown role' => [['role' => 'superuser'], 'role'],
    'upper case role' => [['role' => 'Site_Visitor'], 'role'],
    'empty role' => [['role' => ''], 'role'],
    'role list' => [['role' => ['sales']], 'role'],
    'invited status' => [['status' => 'invited'], 'status'],
    'empty status' => [['status' => ''], 'status'],
]);

test('the owner membership, a same-value change, a stale revision and another company are still refused', function () {
    $this->planActor();
    ['company' => $company, 'url' => $url, 'member' => $member] = memberRoleCompany();
    $owner = $member('owner');
    $visitor = $member('site_visitor');
    $this->withCredentials()->patchJson($url.$owner, memberRolePayload(1, 'manager', 'active'))->assertForbidden();
    $this->assertDatabaseHas('memberships', ['public_id' => $owner, 'role' => 'owner']);
    $this->patchJson($url.$visitor, memberRolePayload(1, 'site_visitor', 'active'))->assertConflict();
    $this->patchJson($url.$visitor, memberRolePayload(7, 'site_visitor', 'suspended'))->assertConflict();
    $other = Tenant::create(['name' => 'Other member roles studio', 'slug' => 'other-roles-'.Str::lower((string) Str::ulid())]);
    $this->patchJson('http://admin.atelier.test/api/v1/platform/companies/'.$other->public_id.'/members/'.$visitor, memberRolePayload(1, 'site_visitor', 'suspended'))->assertNotFound();
    $this->assertDatabaseHas('memberships', ['public_id' => $visitor, 'role' => 'site_visitor', 'status' => 'active']);
    expect((int) $company->fresh()->revision)->toBe(1);
});

test('only the SaaS owner may change a member: finance, support and operations are refused', function (string $staffRole) {
    $this->planActor($staffRole);
    ['url' => $url, 'member' => $member] = memberRoleCompany();
    $id = $member('boq_lead');
    $this->withCredentials()->patchJson($url.$id, memberRolePayload(1, 'boq_lead', 'suspended'))->assertForbidden();
    $this->assertDatabaseHas('memberships', ['public_id' => $id, 'role' => 'boq_lead', 'status' => 'active']);
})->with(['finance', 'support', 'operations']);

test('the company page names every role and offers every built-in role in the member drawer', function () {
    $this->planActor();
    ['company' => $company, 'member' => $member] = memberRoleCompany();
    foreach (WorkspaceRoles::memberRoles() as $role) {
        $member($role);
    }
    $page = $this->withCredentials()->get('http://admin.atelier.test/companies/'.$company->public_id)->assertOk();
    foreach (WorkspaceRoles::memberRoles() as $role) {
        $page->assertSee('<option value="'.$role.'">'.e(WorkspaceRoles::BUILTIN_ROLES[$role]['name']).'</option>', false)
            ->assertSee('<td>'.e(WorkspaceRoles::BUILTIN_ROLES[$role]['name']).'</td>', false)
            ->assertSee('data-member-role="'.$role.'"', false);
    }
    $page->assertDontSee('<option value="owner">', false)->assertDontSee('Site_visitor', false)->assertDontSee('Boq_lead', false);
});
