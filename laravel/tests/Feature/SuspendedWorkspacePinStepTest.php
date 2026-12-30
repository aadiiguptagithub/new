<?php

// Signing in on a new device asks for the workspace PIN. A person whose company (or own access) is suspended
// has no PIN that would work: they are told why, are sent back to sign-in, and no wrong attempt is counted,
// instead of "Wrong workspace PIN" for the right PIN. Everyone else keeps the PIN step exactly as it was.
// Each rule is checked with several cases.

use App\Domain\Identity\Panel;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Domain\Tenancy\Models\Tenant;
use App\Http\Middleware\ResolveTenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, PanelSession::class);

const PIN_STEP_BASE = 'http://app.atelier.test';
const PIN_STEP_URL = PIN_STEP_BASE.'/login/workspace-token';
const ACCESS_SUSPENDED = 'Your access to this workspace is suspended. Ask the person who manages your access to restore it.';

/** A fresh studio with one member: [user, tenant, the studio's PIN, a PIN that is not the studio's]. */
function pinStepStudio(string $role = 'sales', string $memberStatus = 'active', ?User $user = null): array
{
    $user ??= User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $tenant = Tenant::create(['name' => 'PIN step studio', 'slug' => 'pin-step-'.Str::ulid()]);
    DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $user->id, 'role' => $role, 'status' => $memberStatus]);
    $pin = app(WorkspaceDeviceToken::class)->ensureTenantToken($tenant->id)['token'];

    return [$user, $tenant, $pin, $pin === '0000' ? '0001' : '0000'];
}

function suspendCompany(Tenant $tenant, string $status = 'suspended'): void
{
    DB::table('tenants')->where('id', $tenant->id)->update(['status' => $status]);
}

/** @return list<string> the PIN-step events recorded for this person */
function pinStepEvents(User $user): array
{
    return DB::table('security_events')->where('actor_id', $user->id)->where('action', 'like', 'login.workspace_token.%')
        ->orderBy('id')->pluck('action')->all();
}

beforeEach(function (): void {
    $this->withCredentials();
    // The password step of a new device: it ends on the PIN page for everyone.
    $this->startPinStep = function (User $user): void {
        $this->travel(2)->minutes();
        $cookie = Panel::Workspace->cookie();
        $login = $this->post(PIN_STEP_BASE.'/login', ['email' => $user->email, 'password' => 'acceptance-test-passphrase'])
            ->assertRedirect('/login/workspace-token');
        $this->withCookie($cookie, $login->getCookie($cookie)->getValue());
    };
});

it('does not ask a member of a suspended company for the PIN and says the company is suspended', function (string $role): void {
    [$user, $tenant] = pinStepStudio($role);
    suspendCompany($tenant);

    ($this->startPinStep)($user);
    $this->get(PIN_STEP_URL)->assertRedirect('/login');
    $this->get(PIN_STEP_BASE.'/login')->assertOk()
        ->assertSee(ResolveTenant::COMPANY_SUSPENDED)
        ->assertDontSee('Wrong workspace PIN')
        ->assertDontSee(ACCESS_SUSPENDED);

    expect(pinStepEvents($user))->toBe(['login.workspace_token.required', 'login.workspace_token.company_suspended']);
})->with(['owner', 'manager', 'sales', 'site_visitor', 'site_visitor_lead', 'boq_lead', 'estimator', 'viewer']);

it('answers a PIN typed after the company was suspended with the reason and counts no wrong attempt', function (string $typed): void {
    [$user, $tenant, $pin, $wrong] = pinStepStudio('owner');
    ($this->startPinStep)($user);
    $this->get(PIN_STEP_URL)->assertOk()->assertSee('Enter workspace PIN');

    suspendCompany($tenant);
    $this->post(PIN_STEP_URL, ['workspace_token' => $typed === 'right' ? $pin : $wrong])->assertRedirect('/login');
    $this->get(PIN_STEP_BASE.'/login')->assertOk()->assertSee(ResolveTenant::COMPANY_SUSPENDED)->assertDontSee('Wrong workspace PIN');

    expect(pinStepEvents($user))->not->toContain('login.workspace_token.failed')
        ->and(pinStepEvents($user))->toContain('login.workspace_token.company_suspended')
        ->and(app(WorkspaceDeviceToken::class)->locked($user))->toBeFalse();

    // The PIN step is over: a second PIN on the same page starts from sign-in again.
    $this->post(PIN_STEP_URL, ['workspace_token' => $pin])->assertRedirect('/login');

    // Once the company is restored the same PIN lets the person in at the first try.
    suspendCompany($tenant, 'active');
    ($this->startPinStep)($user);
    $this->get(PIN_STEP_URL)->assertOk()->assertSee('Enter workspace PIN');
    $this->post(PIN_STEP_URL, ['workspace_token' => $pin])->assertRedirect('/');
})->with(['right', 'wrong']);

it('tells a member whose own access is suspended to ask the person who manages their access', function (string $role, bool $companySuspendedToo): void {
    [$user, $tenant, $pin] = pinStepStudio($role, 'suspended');
    if ($companySuspendedToo) {
        suspendCompany($tenant);
    }

    ($this->startPinStep)($user);
    $this->get(PIN_STEP_URL)->assertRedirect('/login');
    $this->get(PIN_STEP_BASE.'/login')->assertOk()
        ->assertSee(ACCESS_SUSPENDED)
        ->assertDontSee(ResolveTenant::COMPANY_SUSPENDED)
        ->assertDontSee('Wrong workspace PIN');
    expect(pinStepEvents($user))->toBe(['login.workspace_token.required', 'login.workspace_token.access_suspended']);

    // Access restored (and the company working): the PIN step is back and the PIN works.
    DB::table('memberships')->where('tenant_id', $tenant->id)->where('user_id', $user->id)->update(['status' => 'active']);
    suspendCompany($tenant, 'active');
    ($this->startPinStep)($user);
    $this->post(PIN_STEP_URL, ['workspace_token' => $pin])->assertRedirect('/');
})->with([
    'sales, company active' => ['sales', false],
    'manager, company active' => ['manager', false],
    'site visitor, company active' => ['site_visitor', false],
    'boq maker, company active' => ['estimator', false],
    'sales, company suspended too' => ['sales', true],
    'viewer, company suspended too' => ['viewer', true],
]);

it('keeps the PIN step for a person who still has a workspace to enter', function (string $otherMember, string $otherCompany): void {
    // One working studio, and a second one that is suspended in some way.
    [$user, , $pin] = pinStepStudio('sales');
    [, $other, $otherPin] = pinStepStudio('sales', $otherMember, $user);
    suspendCompany($other, $otherCompany);

    ($this->startPinStep)($user);
    $this->get(PIN_STEP_URL)->assertOk()->assertSee('Enter workspace PIN');
    if ($otherPin !== $pin) {
        // The PIN of the studio that cannot be entered stays a wrong PIN.
        $this->postJson(PIN_STEP_URL, ['workspace_token' => $otherPin])
            ->assertJsonValidationErrors(['workspace_token' => 'Wrong workspace PIN. 4 attempt(s) remaining.']);
    }
    $this->post(PIN_STEP_URL, ['workspace_token' => $pin])->assertRedirect('/');
    expect(pinStepEvents($user))->not->toContain('login.workspace_token.company_suspended')
        ->and(pinStepEvents($user))->not->toContain('login.workspace_token.access_suspended');
})->with([
    'second company suspended' => ['active', 'suspended'],
    'access to the second studio suspended' => ['suspended', 'active'],
    'both suspended in the second studio' => ['suspended', 'suspended'],
    'access to the second studio revoked' => ['revoked', 'active'],
]);

it('leaves the PIN step as it was for people who are not suspended', function (string $memberStatus, string $companyStatus): void {
    [$user, $tenant, $pin, $wrong] = pinStepStudio('sales', $memberStatus);
    suspendCompany($tenant, $companyStatus);

    ($this->startPinStep)($user);
    $this->get(PIN_STEP_URL)->assertOk()->assertSee('Enter workspace PIN');
    $this->postJson(PIN_STEP_URL, ['workspace_token' => $wrong])
        ->assertJsonValidationErrors(['workspace_token' => 'Wrong workspace PIN. 4 attempt(s) remaining.']);
    if ($memberStatus === 'active') {
        $this->post(PIN_STEP_URL, ['workspace_token' => $pin])->assertRedirect('/');
    }
    expect(pinStepEvents($user))->toContain('login.workspace_token.failed');
})->with([
    'active member of a working company' => ['active', 'active'],
    'invitation still open' => ['invited', 'active'],
    'access revoked' => ['revoked', 'active'],
    'invitation open in a suspended company' => ['invited', 'suspended'],
]);

it('reports why no PIN can work, straight from the memberships', function (array $memberships, ?string $expected): void {
    $user = User::factory()->create();
    foreach ($memberships as [$memberStatus, $companyStatus]) {
        [, $tenant] = pinStepStudio('sales', $memberStatus, $user);
        suspendCompany($tenant, $companyStatus);
    }

    expect(app(WorkspaceDeviceToken::class)->refusedBeforePin($user))->toBe($expected);
})->with([
    'no membership at all' => [[], null],
    'active in a working company' => [[['active', 'active']], null],
    'active in a suspended company' => [[['active', 'suspended']], 'company_suspended'],
    'suspended in a working company' => [[['suspended', 'active']], 'access_suspended'],
    'suspended in a suspended company' => [[['suspended', 'suspended']], 'access_suspended'],
    'invited in a working company' => [[['invited', 'active']], null],
    'invited in a suspended company' => [[['invited', 'suspended']], null],
    'revoked only' => [[['revoked', 'active']], null],
    'revoked in a suspended company' => [[['revoked', 'suspended']], null],
    'suspended company and a working one' => [[['active', 'suspended'], ['active', 'active']], null],
    'suspended access and a working studio' => [[['suspended', 'active'], ['active', 'active']], null],
    'suspended company and suspended access' => [[['active', 'suspended'], ['suspended', 'active']], 'company_suspended'],
    'suspended company and an open invitation elsewhere' => [[['active', 'suspended'], ['invited', 'active']], null],
    'two suspended companies' => [[['active', 'suspended'], ['active', 'suspended']], 'company_suspended'],
]);
