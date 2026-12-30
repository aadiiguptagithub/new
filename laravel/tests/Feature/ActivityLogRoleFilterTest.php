<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

// Activity log > Filters > Staff role. The list knew five of the eight roles, and "Custom" looked for a role key that no
// membership carries (a custom-role member is stored under a built-in base role), so it never found anything.

const ACTIVITY_ROLE_URL = 'http://app.atelier.test/activity-log';

/** One note per role, each written by a member holding that role; returns the studio. */
function activityRoleStudio(array $studio): array
{
    $tenantId = $studio['tenant']->id;
    $customRoleId = DB::table('workspace_roles')->insertGetId([
        'public_id' => (string) Str::ulid(), 'tenant_id' => $tenantId, 'slug' => 'coordinator', 'name' => 'Coordinator',
        'permissions' => json_encode(['workspace.read', 'leads.edit']), 'is_system' => false, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $writers = ['owner' => $studio['user']->id];
    foreach (['manager', 'sales', 'boq_lead', 'estimator', 'site_visitor_lead', 'site_visitor', 'viewer', 'custom'] as $role) {
        $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
        DB::table('memberships')->insert([
            'public_id' => (string) Str::ulid(), 'tenant_id' => $tenantId, 'user_id' => $user->id, 'status' => 'active',
            'role' => $role === 'custom' ? 'viewer' : $role, 'custom_role_id' => $role === 'custom' ? $customRoleId : null,
        ]);
        $writers[$role] = $user->id;
    }
    $context = app(TenantContext::class);
    $context->set($tenantId);
    $leads = app(LeadDirectory::class);
    $lead = $leads->record(['name' => 'Role filter flat', 'source' => 'manual'], (string) Str::uuid(), $studio['user']->id);
    foreach ($writers as $role => $userId) {
        $leads->note($lead->public_id, $userId, 'lead.conversation', 'Written by the '.$role.' member', ['channel' => 'whatsapp'], (string) Str::uuid());
    }
    $context->clear();

    return $studio;
}

test('the staff role filter finds the activity of every role, and only of that role', function (string $role) {
    $studio = activityRoleStudio($this->entitlementFixture());
    $this->withCredentials();
    $this->signIntoPanel($studio['user']);

    $response = $this->get(ACTIVITY_ROLE_URL.'?role='.$role)->assertOk()->assertSee('Written by the '.$role.' member');
    foreach (['owner', 'manager', 'sales', 'boq_lead', 'estimator', 'site_visitor_lead', 'site_visitor', 'viewer', 'custom'] as $other) {
        if ($other !== $role) {
            $response->assertDontSee('Written by the '.$other.' member');
        }
    }
})->with(['owner', 'manager', 'sales', 'boq_lead', 'estimator', 'site_visitor_lead', 'site_visitor', 'viewer', 'custom']);

test('the filter offers all eight roles by their names, plus custom roles', function () {
    $studio = activityRoleStudio($this->entitlementFixture());
    $this->withCredentials();
    $this->signIntoPanel($studio['user']);

    $html = $this->get(ACTIVITY_ROLE_URL)->assertOk()->getContent();
    foreach (['owner' => 'Owner / Admin', 'manager' => 'Manager', 'boq_lead' => 'BOQ Lead', 'estimator' => 'Estimator (BOQ Maker)', 'sales' => 'Sales Co-worker',
        'site_visitor' => 'Site Visitor', 'site_visitor_lead' => 'Site Visitor Lead', 'viewer' => 'Viewer', 'custom' => 'Custom role'] as $value => $label) {
        expect((bool) preg_match('/<option value="'.$value.'"\s*>'.preg_quote($label, '/').'<\/option>/', $html))->toBeTrue();
    }
    $this->get(ACTIVITY_ROLE_URL.'?role=site_visitor_lead')->assertOk()->assertSee('<span class="analytics-chip">Site Visitor Lead</span>', false);
    $this->get(ACTIVITY_ROLE_URL.'?role=custom')->assertOk()->assertSee('<span class="analytics-chip">Custom role</span>', false);
});

test('a role that does not exist is refused, without all roles shown as if it matched', function (string $role) {
    $studio = activityRoleStudio($this->entitlementFixture());
    $this->withCredentials();
    $this->signIntoPanel($studio['user']);

    $this->from(ACTIVITY_ROLE_URL)->get(ACTIVITY_ROLE_URL.'?role='.urlencode($role))->assertRedirect(ACTIVITY_ROLE_URL);
})->with(['superuser', 'platform_owner', 'custom:1', 'OWNER ', "sales' OR '1'='1"]);

test('no role chosen shows everybody', function () {
    $studio = activityRoleStudio($this->entitlementFixture());
    $this->withCredentials();
    $this->signIntoPanel($studio['user']);

    $response = $this->get(ACTIVITY_ROLE_URL.'?role=')->assertOk();
    foreach (['owner', 'manager', 'boq_lead', 'site_visitor', 'custom'] as $role) {
        $response->assertSee('Written by the '.$role.' member');
    }
});
