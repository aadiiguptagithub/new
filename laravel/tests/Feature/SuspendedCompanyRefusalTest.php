<?php

// A company the SaaS Admin suspended: its people are refused, and they are told it is the COMPANY that is
// suspended (nobody inside the studio, not even the owner, can restore it). A member whose own access was
// taken away in a working company keeps the other sentence. Each rule is checked with several cases.

use App\Http\Middleware\ResolveTenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const STUDIO_HOME = 'http://app.atelier.test/';
const MEMBER_REFUSED = 'An active company membership is required.';

/** A member of the given fresh company: [company fixture, user, membership public id]. */
function suspendedCompanyMember(array $company, string $role): array
{
    if ($role === 'owner') {
        return [$company, $company['user'], DB::table('memberships')->where('tenant_id', $company['tenant']->id)->where('user_id', $company['user']->id)->value('public_id')];
    }
    $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $membership = (string) Str::ulid();
    DB::table('memberships')->insert(['public_id' => $membership, 'tenant_id' => $company['tenant']->id, 'user_id' => $user->id, 'role' => $role, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

    return [$company, $user, $membership];
}

it('tells every member of a suspended company that the company is suspended', function (string $role): void {
    [$company, $user] = suspendedCompanyMember($this->entitlementFixture(false), $role);
    $this->signIntoPanel($user);
    $this->get(STUDIO_HOME)->assertOk();

    DB::table('tenants')->where('id', $company['tenant']->id)->update(['status' => 'suspended']);

    $this->get(STUDIO_HOME)->assertForbidden()
        ->assertSee(ResolveTenant::COMPANY_SUSPENDED)
        ->assertSee('You can sign out to use another account.')
        ->assertSee('Sign out')
        ->assertDontSee(MEMBER_REFUSED)
        ->assertDontSee('Ask the person who manages your access');
    $this->get(STUDIO_HOME.'leads')->assertForbidden()->assertSee(ResolveTenant::COMPANY_SUSPENDED);

    DB::table('tenants')->where('id', $company['tenant']->id)->update(['status' => 'active']);
    $this->get(STUDIO_HOME)->assertOk();
})->with(['owner', 'manager', 'sales', 'site_visitor', 'boq_lead', 'viewer']);

it('keeps the other sentence for a member whose own access was taken away', function (string $status, bool $companySuspendedToo): void {
    [$company, $user, $membership] = suspendedCompanyMember($this->entitlementFixture(false), 'sales');
    $this->signIntoPanel($user);
    DB::table('memberships')->where('public_id', $membership)->update(['status' => $status]);
    if ($companySuspendedToo) {
        DB::table('tenants')->where('id', $company['tenant']->id)->update(['status' => 'suspended']);
    }

    $this->get(STUDIO_HOME)->assertForbidden()
        ->assertSee(MEMBER_REFUSED)
        ->assertSee('Ask the person who manages your access to restore it, or sign out to use another account.')
        ->assertDontSee(ResolveTenant::COMPANY_SUSPENDED);
})->with([
    'member suspended, company active' => ['suspended', false],
    'member revoked, company active' => ['revoked', false],
    'member suspended in a suspended company' => ['suspended', true],
    'member revoked in a suspended company' => ['revoked', true],
]);
