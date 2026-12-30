<?php

use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

// Team & Roles has many drawers that post the same field names. A refused form comes back with its own drawer open, its own
// input, and each message next to the field it is about; the other drawers stay closed and untouched.

const TEAM_FIELDS_PAGE = 'http://app.atelier.test/settings/team-and-roles';
const TEAM_FIELDS_ROLE_REFUSAL = 'Select a valid built-in or custom role.';

function teamFieldsMember(Tenant $tenant, string $role = 'sales', string $name = 'Field Member'): string
{
    $user = User::factory()->create(['name' => $name, 'password' => 'acceptance-test-passphrase']);
    $publicId = (string) Str::ulid();
    DB::table('memberships')->insert([
        'public_id' => $publicId, 'tenant_id' => $tenant->id, 'user_id' => $user->id,
        'role' => $role, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $publicId;
}

function teamFieldsRole(Tenant $tenant, string $name, array $permissions = ['workspace.read']): string
{
    $publicId = (string) Str::ulid();
    DB::table('workspace_roles')->insert([
        'public_id' => $publicId, 'tenant_id' => $tenant->id, 'slug' => Str::slug($name).'-'.Str::lower(Str::random(5)), 'name' => $name,
        'description' => 'Kept description', 'permissions' => json_encode($permissions), 'is_system' => false, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $publicId;
}

/** The markup of one drawer of the page. */
function teamFieldsDrawer(string $html, string $id): string
{
    preg_match('/<dialog\b[^>]*\bid="'.preg_quote($id, '/').'"[^>]*>.*?<\/dialog>/s', $html, $found);

    return $found[0] ?? '';
}

/** The ids of the drawers the page opens by itself. */
function teamFieldsOpenDrawers(string $html): array
{
    preg_match_all('/<dialog\b[^>]*>/', $html, $tags);
    $open = [];
    foreach ($tags[0] as $tag) {
        if (preg_match('/\sopen[\s>]/', $tag) && preg_match('/\bid="([^"]+)"/', $tag, $id)) {
            $open[] = $id[1];
        }
    }

    return $open;
}

/** The message printed for one field: the element with id "{field}-error". */
function teamFieldsMessage(string $drawer, string $errorId): string
{
    preg_match('/<p class="field-error"[^>]*\bid="'.preg_quote($errorId, '/').'"[^>]*>(.*?)<\/p>/s', $drawer, $found);

    return html_entity_decode(trim($found[1] ?? ''), ENT_QUOTES);
}

test('create custom role: each refusal is shown in the drawer next to its field', function (array $input, string $errorId, string $expected) {
    $company = $this->entitlementFixture(false);
    $other = teamFieldsRole($company['tenant'], 'Existing Role', ['workspace.read', 'boq.view']);
    $this->signIntoPanel($company['user']);

    $html = $this->from(TEAM_FIELDS_PAGE)->followingRedirects()
        ->post('http://app.atelier.test/team/roles', ['team_form' => 'create-role'] + $input)
        ->assertOk()->getContent();

    expect(teamFieldsOpenDrawers($html))->toBe(['create-custom-role']);
    $drawer = teamFieldsDrawer($html, 'create-custom-role');
    expect(teamFieldsMessage($drawer, $errorId))->toContain($expected);
    // what was typed is still there, and only there
    if (isset($input['name']) && $input['name'] !== '' && mb_strlen($input['name']) <= 60) {
        expect($drawer)->toContain('value="'.e($input['name']).'"');
        expect(teamFieldsDrawer($html, 'add-coworker'))->not->toContain('value="'.e($input['name']).'"');
    }
    expect(teamFieldsDrawer($html, 'edit-role-'.$other))->toContain('value="Existing Role"')->toContain('value="Kept description"')
        ->not->toContain('field-error');
    expect(teamFieldsDrawer($html, 'add-coworker'))->not->toContain('field-error');
    expect(DB::table('workspace_roles')->where('tenant_id', $company['tenant']->id)->count())->toBe(1);
})->with([
    'no permission ticked' => [['name' => 'Fresh Role', 'description' => 'd'], 'custom-role-permissions-error', 'Tick at least one permission for this role.'],
    'permissions sent as text' => [['name' => 'Fresh Role', 'permissions' => 'boq.view'], 'custom-role-permissions-error', 'Tick at least one permission for this role.'],
    'unknown permission' => [['name' => 'Fresh Role', 'permissions' => ['workspace.read', 'banana.eat']], 'custom-role-permissions-error', 'One of the ticked permissions is not available.'],
    'SaaS Admin permission' => [['name' => 'Fresh Role', 'permissions' => ['platform.manage']], 'custom-role-permissions-error', 'One of the ticked permissions is not available.'],
    'no name' => [['name' => '', 'permissions' => ['workspace.read']], 'custom-role-name-error', 'name field is required'],
    'name of 61 characters' => [['name' => str_repeat('n', 61), 'permissions' => ['workspace.read']], 'custom-role-name-error', 'not be greater than 60'],
    'description of 201 characters' => [['name' => 'Fresh Role', 'description' => str_repeat('d', 201), 'permissions' => ['workspace.read']], 'custom-role-description-error', 'not be greater than 200'],
]);

test('edit custom role: each refusal re-opens that role and leaves the other role alone', function (array $input, string $errorField, string $expected) {
    $company = $this->entitlementFixture(false);
    $role = teamFieldsRole($company['tenant'], 'Edited Role', ['workspace.read', 'boq.view']);
    $other = teamFieldsRole($company['tenant'], 'Other Role');
    $this->signIntoPanel($company['user']);

    $html = $this->from(TEAM_FIELDS_PAGE)->followingRedirects()
        ->patch("http://app.atelier.test/team/roles/{$role}", ['team_form' => 'edit-role:'.$role] + $input)
        ->assertOk()->getContent();

    expect(teamFieldsOpenDrawers($html))->toBe(['edit-role-'.$role]);
    $drawer = teamFieldsDrawer($html, 'edit-role-'.$role);
    $errorId = $errorField === 'permissions' ? 'edit-role-permissions-error-'.$role : 'edit-role-'.$errorField.'-'.$role.'-error';
    expect(teamFieldsMessage($drawer, $errorId))->toContain($expected);
    expect(teamFieldsDrawer($html, 'edit-role-'.$other))->toContain('value="Other Role"')->not->toContain('field-error');
    expect(teamFieldsDrawer($html, 'create-custom-role'))->not->toContain('field-error')->not->toContain('value="Renamed"');
    $saved = DB::table('workspace_roles')->where('public_id', $role)->first();
    expect($saved->name)->toBe('Edited Role')->and(json_decode($saved->permissions, true))->toBe(['workspace.read', 'boq.view']);
})->with([
    'every permission unticked' => [['name' => 'Renamed', 'description' => 'd'], 'permissions', 'Tick at least one permission for this role.'],
    'unknown permission' => [['name' => 'Renamed', 'permissions' => ['nope.nope']], 'permissions', 'One of the ticked permissions is not available.'],
    'no name' => [['name' => '', 'permissions' => ['workspace.read']], 'name', 'name field is required'],
    'name of 61 characters' => [['name' => str_repeat('n', 61), 'permissions' => ['workspace.read']], 'name', 'not be greater than 60'],
    'description of 201 characters' => [['name' => 'Renamed', 'description' => str_repeat('d', 201), 'permissions' => ['workspace.read']], 'desc', 'not be greater than 200'],
]);

test('edit custom role: the refused form keeps what was typed and ticked', function () {
    $company = $this->entitlementFixture(false);
    $role = teamFieldsRole($company['tenant'], 'Edited Role', ['workspace.read', 'boq.view']);
    $this->signIntoPanel($company['user']);

    $html = $this->from(TEAM_FIELDS_PAGE)->followingRedirects()
        ->patch("http://app.atelier.test/team/roles/{$role}", ['team_form' => 'edit-role:'.$role, 'name' => 'Typed Name', 'permissions' => ['leads.edit', 'made.up']])
        ->assertOk()->getContent();

    $drawer = teamFieldsDrawer($html, 'edit-role-'.$role);
    expect($drawer)->toContain('value="Typed Name"');
    expect((bool) preg_match('/value="leads\.edit"\s+checked/', $drawer))->toBeTrue();
    expect((bool) preg_match('/value="boq\.view"\s+checked/', $drawer))->toBeFalse();
    // the page itself (the roles table) still shows the saved name
    expect($html)->toContain('Edit role · Edited Role');
});

test('manage access: a refused role or status re-opens that member with the message under the field', function (string $case, string $errorField, string $expected) {
    $company = $this->entitlementFixture(false);
    $member = teamFieldsMember($company['tenant'], 'sales', 'Managed Member');
    $bystander = teamFieldsMember($company['tenant'], 'viewer', 'Bystander Member');
    $elsewhere = Tenant::create(['name' => 'Elsewhere', 'slug' => 'elsewhere-'.Str::ulid()]);
    $foreignRole = teamFieldsRole($elsewhere, 'Foreign Role');
    $goneRole = teamFieldsRole($company['tenant'], 'Gone Role');
    DB::table('workspace_roles')->where('public_id', $goneRole)->delete();
    $input = [
        'unknown built-in role' => ['role_choice' => 'superuser', 'status' => 'active'],
        'role deleted in another tab' => ['role_choice' => 'custom:'.$goneRole, 'status' => 'active'],
        'custom role of another studio' => ['role_choice' => 'custom:'.$foreignRole, 'status' => 'active'],
        'custom role without an id' => ['role_choice' => 'custom:', 'status' => 'suspended'],
        'SaaS Admin role' => ['role_choice' => 'platform_owner', 'status' => 'active'],
        'no role' => ['role_choice' => '', 'status' => 'active'],
        'status revoked' => ['role_choice' => 'manager', 'status' => 'revoked'],
        'status invited' => ['role_choice' => 'manager', 'status' => 'invited'],
        'no status' => ['role_choice' => 'manager', 'status' => ''],
    ][$case];
    $this->signIntoPanel($company['user']);

    $html = $this->from(TEAM_FIELDS_PAGE)->followingRedirects()
        ->patch("http://app.atelier.test/team/members/{$member}", ['team_form' => 'edit-member:'.$member] + $input)
        ->assertOk()->getContent();

    expect(teamFieldsOpenDrawers($html))->toBe(['edit-member-'.$member]);
    $drawer = teamFieldsDrawer($html, 'edit-member-'.$member);
    expect(teamFieldsMessage($drawer, 'edit-member-'.$errorField.'-'.$member.'-error'))->toContain($expected);
    expect($drawer)->toContain('aria-describedby="edit-member-'.$errorField.'-'.$member.'-error"');
    expect(teamFieldsDrawer($html, 'edit-member-'.$bystander))->not->toContain('field-error');
    expect(teamFieldsDrawer($html, 'add-coworker'))->not->toContain('field-error');
    $row = DB::table('memberships')->where('public_id', $member)->first();
    expect($row->role.'/'.$row->status.'/'.($row->custom_role_id ?? '-'))->toBe('sales/active/-');
})->with([
    ['unknown built-in role', 'role', TEAM_FIELDS_ROLE_REFUSAL],
    ['role deleted in another tab', 'role', TEAM_FIELDS_ROLE_REFUSAL],
    ['custom role of another studio', 'role', TEAM_FIELDS_ROLE_REFUSAL],
    ['custom role without an id', 'role', TEAM_FIELDS_ROLE_REFUSAL],
    ['SaaS Admin role', 'role', TEAM_FIELDS_ROLE_REFUSAL],
    ['no role', 'role', 'role choice field is required'],
    ['status revoked', 'status', 'selected status is invalid'],
    ['status invited', 'status', 'selected status is invalid'],
    ['no status', 'status', 'status field is required'],
]);

test('manage access: the refused drawer shows the choice that was refused, a valid one stays selected', function () {
    $company = $this->entitlementFixture(false);
    $member = teamFieldsMember($company['tenant'], 'sales');
    $this->signIntoPanel($company['user']);

    $html = $this->from(TEAM_FIELDS_PAGE)->followingRedirects()
        ->patch("http://app.atelier.test/team/members/{$member}", ['team_form' => 'edit-member:'.$member, 'role_choice' => 'manager', 'status' => 'revoked'])
        ->assertOk()->getContent();

    $drawer = teamFieldsDrawer($html, 'edit-member-'.$member);
    expect((bool) preg_match('/<option value="manager"\s+selected/', $drawer))->toBeTrue();
    expect((bool) preg_match('/<option value="active"\s+selected/', $drawer))->toBeTrue();
});

test('add co-worker: each refusal is shown in the drawer next to its field', function (array $input, string $errorId, string $expected) {
    $company = $this->entitlementFixture(false);
    $role = teamFieldsRole($company['tenant'], 'Existing Role');
    $this->signIntoPanel($company['user']);
    $before = DB::table('memberships')->where('tenant_id', $company['tenant']->id)->count();

    $html = $this->from(TEAM_FIELDS_PAGE)->followingRedirects()
        ->post('http://app.atelier.test/team/members', ['team_form' => 'add-member'] + $input + ['name' => 'New Person', 'email' => 'new.person@example.test', 'role_choice' => 'sales', 'initial_password' => 'a-long-first-password'])
        ->assertOk()->getContent();

    expect(teamFieldsOpenDrawers($html))->toBe(['add-coworker']);
    $drawer = teamFieldsDrawer($html, 'add-coworker');
    expect(teamFieldsMessage($drawer, $errorId))->toContain($expected);
    expect($drawer)->not->toContain('a-long-first-password');
    // the role drawers did not take the co-worker's name
    expect(teamFieldsDrawer($html, 'edit-role-'.$role))->toContain('value="Existing Role"')->not->toContain('field-error');
    expect(teamFieldsDrawer($html, 'create-custom-role'))->not->toContain('value="New Person"')->not->toContain('field-error');
    expect(DB::table('memberships')->where('tenant_id', $company['tenant']->id)->count())->toBe($before);
})->with([
    'unknown role' => [['role_choice' => 'superuser'], 'member-role-error', TEAM_FIELDS_ROLE_REFUSAL],
    'custom role that is gone' => [['role_choice' => 'custom:01HZZZZZZZZZZZZZZZZZZZZZZZ'], 'member-role-error', TEAM_FIELDS_ROLE_REFUSAL],
    'no role' => [['role_choice' => ''], 'member-role-error', 'role choice field is required'],
    'no name' => [['name' => ''], 'member-name-error', 'name field is required'],
    'name of 121 characters' => [['name' => str_repeat('n', 121)], 'member-name-error', 'not be greater than 120'],
    'e-mail without @' => [['email' => 'not-an-email'], 'member-email-error', 'valid email address'],
    'no e-mail' => [['email' => ''], 'member-email-error', 'email field is required'],
    'password of 11 characters' => [['initial_password' => 'elevenchars'], 'member-password-error', 'at least 12 characters'],
    'password of 73 characters' => [['initial_password' => str_repeat('p', 73)], 'member-password-error', 'not be greater than 72'],
]);

test('add co-worker: the refused drawer keeps the name, e-mail and role that were typed', function () {
    $company = $this->entitlementFixture(false);
    $this->signIntoPanel($company['user']);

    $html = $this->from(TEAM_FIELDS_PAGE)->followingRedirects()
        ->post('http://app.atelier.test/team/members', ['team_form' => 'add-member', 'name' => 'Kept Name', 'email' => 'kept@example.test', 'role_choice' => 'estimator', 'initial_password' => 'short'])
        ->assertOk()->getContent();

    $drawer = teamFieldsDrawer($html, 'add-coworker');
    expect($drawer)->toContain('value="Kept Name"')->toContain('value="kept@example.test"');
    expect((bool) preg_match('/<option value="estimator"\s+selected/', $drawer))->toBeTrue();
});

test('send credentials: a refused password re-opens that member with the message under the field', function (array $input, string $needle) {
    $company = $this->entitlementFixture(false);
    $member = teamFieldsMember($company['tenant'], 'sales', 'Credential Member');
    $bystander = teamFieldsMember($company['tenant'], 'viewer', 'Bystander Member');
    $hash = DB::table('users')->where('id', DB::table('memberships')->where('public_id', $member)->value('user_id'))->value('password');
    $this->signIntoPanel($company['user']);

    $html = $this->from(TEAM_FIELDS_PAGE)->followingRedirects()
        ->post("http://app.atelier.test/team/members/{$member}/send-credentials", ['team_form' => 'send-creds:'.$member] + $input)
        ->assertOk()->getContent();

    expect(teamFieldsOpenDrawers($html))->toBe(['send-creds-'.$member]);
    $drawer = teamFieldsDrawer($html, 'send-creds-'.$member);
    expect($drawer)->toContain('field-error')->toContain($needle)->not->toContain('a-new-long-password')->not->toContain('value="short"');
    expect(teamFieldsDrawer($html, 'edit-member-'.$member))->not->toContain('field-error');
    // nothing was changed for the member
    expect(DB::table('users')->where('id', DB::table('memberships')->where('public_id', $member)->value('user_id'))->value('password'))->toBe($hash);
    expect($bystander)->not->toBe($member);
})->with([
    'wrong own password' => [['new_password' => 'a-new-long-password', 'admin_password' => 'not-my-password'], 'Incorrect current password'],
    'wrong own password, no new password' => [['admin_password' => 'not-my-password'], 'Incorrect current password'],
    'new password of 11 characters' => [['new_password' => 'elevenchars', 'admin_password' => 'acceptance-test-passphrase'], 'at least 12 characters'],
    'new password of 73 characters' => [['new_password' => str_repeat('p', 73), 'admin_password' => 'acceptance-test-passphrase'], 'not be greater than 72'],
]);

test('a refusal that belongs to no field is listed on the page and opens no drawer', function (string $teamForm) {
    $company = $this->entitlementFixture(false);
    $own = (string) DB::table('memberships')->where('tenant_id', $company['tenant']->id)->where('user_id', $company['user']->id)->value('public_id');
    $this->signIntoPanel($company['user']);

    // the last owner stepping down: a rule of the studio, not of one field
    $html = $this->from(TEAM_FIELDS_PAGE)->followingRedirects()
        ->patch("http://app.atelier.test/team/members/{$own}", ['team_form' => $teamForm === 'own' ? 'edit-member:'.$own : $teamForm, 'role_choice' => 'manager', 'status' => 'active'])
        ->assertOk()->assertSee('At least one active workspace owner is required.')->getContent();

    expect(teamFieldsOpenDrawers($html))->toBe([]);
    expect((bool) preg_match('/<div class="notice" role="alert">\s*<ul>\s*<li>At least one active workspace owner is required\.<\/li>/', $html))->toBeTrue();
})->with(['own', 'add-member', 'made-up', '']);

test('a refused form whose drawer is not on this page lists its messages on the page instead', function (string $teamForm) {
    $company = $this->entitlementFixture(false);
    $member = teamFieldsMember($company['tenant'], 'sales');
    $this->signIntoPanel($company['user']);

    $html = $this->from(TEAM_FIELDS_PAGE)->followingRedirects()
        ->patch("http://app.atelier.test/team/members/{$member}", ['team_form' => $teamForm, 'role_choice' => 'superuser', 'status' => 'active'])
        ->assertOk()->getContent();

    expect(teamFieldsOpenDrawers($html))->toBe([]);
    expect((bool) preg_match('/<div class="notice" role="alert">\s*<ul>\s*<li>'.preg_quote(TEAM_FIELDS_ROLE_REFUSAL, '/').'<\/li>/', $html))->toBeTrue();
})->with([
    'a member id that is not listed' => ['edit-member:01HZZZZZZZZZZZZZZZZZZZZZZZ'],
    'a role id that is not listed' => ['edit-role:01HZZZZZZZZZZZZZZZZZZZZZZZ'],
    'no marker (an old tab)' => [''],
    'a made-up marker' => ['<script>alert(1)</script>'],
    'add-member with an id' => ['add-member:x'],
]);

test('a saved form shows no message and opens no drawer', function () {
    $company = $this->entitlementFixture(false);
    $member = teamFieldsMember($company['tenant'], 'sales');
    $role = teamFieldsRole($company['tenant'], 'Edited Role');
    $this->signIntoPanel($company['user']);

    $html = $this->from(TEAM_FIELDS_PAGE)->followingRedirects()
        ->patch("http://app.atelier.test/team/members/{$member}", ['team_form' => 'edit-member:'.$member, 'role_choice' => 'manager', 'status' => 'active'])
        ->assertOk()->assertSee('Co-worker role and access saved.')->getContent();
    expect(teamFieldsOpenDrawers($html))->toBe([])->and($html)->not->toContain('field-error');

    $html = $this->from(TEAM_FIELDS_PAGE)->followingRedirects()
        ->patch("http://app.atelier.test/team/roles/{$role}", ['team_form' => 'edit-role:'.$role, 'name' => 'Renamed Role', 'permissions' => ['workspace.read', 'boq.view']])
        ->assertOk()->assertSee('Role "Renamed Role" updated.')->getContent();
    expect(teamFieldsOpenDrawers($html))->toBe([])->and($html)->not->toContain('field-error');
    expect(teamFieldsDrawer($html, 'edit-role-'.$role))->toContain('value="Renamed Role"');
});
