<?php

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

// A member whose access was suspended or removed is refused on the dashboard itself. The 403 page used to offer only
// "Go to dashboard", which brought the same page back: no way out, not even signing out.

function wayOutMember(array $company, string $role = 'sales'): array
{
    $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $publicId = (string) Str::ulid();
    DB::table('memberships')->insert([
        'public_id' => $publicId, 'tenant_id' => $company['tenant']->id, 'user_id' => $user->id,
        'role' => $role, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return ['user' => $user, 'membership' => $publicId];
}

test('a member who lost access is offered Sign out on the refused dashboard, and it works', function (string $status, string $role) {
    $company = $this->entitlementFixture(false);
    $member = wayOutMember($company, $role);
    $this->signIntoPanel($member['user']);
    $this->get('http://app.atelier.test/')->assertOk();

    // the membership stops counting while the browser still holds its session
    DB::table('memberships')->where('public_id', $member['membership'])->update(['status' => $status]);

    $html = $this->get('http://app.atelier.test/')->assertForbidden()
        ->assertSee('An active company membership is required.')
        ->assertSee('sign out to use another account')
        ->assertDontSee('Go to dashboard')
        ->getContent();
    expect((bool) preg_match('/<form method="post" action="\/logout">.*name="_token".*<button type="submit" class="button button-primary">Sign out<\/button><\/form>/s', $html))->toBeTrue();

    $this->post('http://app.atelier.test/logout')->assertRedirect();
    $this->get('http://app.atelier.test/')->assertRedirect('http://app.atelier.test/login');
})->with([
    'suspended sales' => ['suspended', 'sales'],
    'revoked sales' => ['revoked', 'sales'],
    'suspended manager' => ['suspended', 'manager'],
    'revoked site visitor' => ['revoked', 'site_visitor'],
    'invited again (not yet accepted)' => ['invited', 'estimator'],
]);

test('a deeper page refused for the same reason still leads to the dashboard, where Sign out is offered', function (string $path) {
    $company = $this->entitlementFixture(false);
    $member = wayOutMember($company);
    $this->signIntoPanel($member['user']);
    DB::table('memberships')->where('public_id', $member['membership'])->update(['status' => 'suspended']);

    $this->get('http://app.atelier.test'.$path)->assertForbidden()->assertSee('Go to dashboard')->assertDontSee('Sign out');
    $this->get('http://app.atelier.test/')->assertForbidden()->assertSee('Sign out')->assertDontSee('Go to dashboard');
})->with(['/leads', '/help', '/settings/team-and-roles']);

test('an active member refused on a page they may not open keeps the plain way back', function (string $role, string $path) {
    $company = $this->entitlementFixture(false);
    $member = wayOutMember($company, $role);
    $this->signIntoPanel($member['user']);

    $this->get('http://app.atelier.test'.$path)->assertForbidden()
        ->assertSee('Go to dashboard')->assertDontSee('Sign out')->assertDontSee('sign out to use another account');
    $this->get('http://app.atelier.test/')->assertOk();
})->with([
    'sales on Team & Roles' => ['sales', '/settings/team-and-roles'],
    'viewer on Team & Roles' => ['viewer', '/settings/team-and-roles'],
    'site visitor on the activity log' => ['site_visitor', '/activity-log'],
]);
