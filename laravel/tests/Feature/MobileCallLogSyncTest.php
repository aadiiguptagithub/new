<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Identity\Actions\ResetAccountPassword;
use App\Domain\Identity\Actions\RevokeSessions;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Tenancy\Actions\ManageCompanies;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Domain\Tenancy\TenantContext;
use App\Models\MobileAccessToken;
use App\Models\User;
use App\Support\BottomNav;
use App\Support\PhoneDigits;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

uses(DatabaseTransactions::class);

beforeEach(function () {
    $this->withCredentials();
});

function mobileHost(): string
{
    $single = config('tenancy.single_host');

    return $single ? 'https://'.$single.'/app' : 'https://'.config('tenancy.workspace_host');
}

/** @return array{tenant_id: int, tenant_public_id: string, user: User, membership_id: int, membership_public_id: string, status_id: int, plan_version_id: int, subscription_id: int} */
function seedMobileWorkspace(string $role = 'owner', bool $mobileApp = true, string $subStatus = 'active', string $tenantStatus = 'active'): array
{
    $now = now();
    $ownerId = DB::table('platform_users')->orderBy('id')->value('id');
    if ($ownerId === null) {
        $ownerId = DB::table('platform_users')->insertGetId([
            'public_id' => (string) Str::ulid(),
            'name' => 'Test Platform Owner',
            'email' => 'plat-'.Str::lower(Str::random(6)).'@example.test',
            'normalized_email' => 'plat-'.Str::lower(Str::random(6)).'@example.test',
            'password' => Hash::make('StrongTestPassword123!'),
            'role' => 'owner',
            'status' => 'active',
            'security_version' => 1,
            'email_verified_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    $planId = DB::table('plans')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'code' => 'mob-'.Str::lower(Str::random(8)),
        'name' => 'Mobile Test Plan',
        'description' => 'Test plan',
        'status' => 'draft',
        'revision' => 1,
        'created_by' => $ownerId,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $planVersionId = DB::table('plan_versions')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'plan_id' => $planId,
        'version' => 1,
        'name' => 'Mobile Test Plan v1',
        'description' => 'Test plan v1',
        'currency' => 'INR',
        'monthly_amount_minor' => 199900,
        'quarterly_amount_minor' => 559900,
        'half_yearly_amount_minor' => 1079900,
        'annual_amount_minor' => 1999000,
        'seat_limit' => 10,
        'project_limit' => 100,
        'storage_limit_bytes' => 1000000000,
        'mobile_app' => $mobileApp,
        'web_access' => true,
        'created_by' => $ownerId,
        'created_at' => $now,
    ]);

    DB::table('plans')->where('id', $planId)->update([
        'status' => 'published',
        'latest_version_id' => $planVersionId,
        'published_version_id' => $planVersionId,
    ]);

    $tenantPublicId = (string) Str::ulid();
    $tenantId = DB::table('tenants')->insertGetId([
        'public_id' => $tenantPublicId,
        'name' => 'Test Studio '.Str::random(4),
        'slug' => 'studio-'.Str::lower(Str::random(8)),
        'status' => $tenantStatus,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $subscriptionId = DB::table('tenant_subscriptions')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenantId,
        'plan_id' => $planId,
        'plan_version_id' => $planVersionId,
        'status' => $subStatus,
        'cycle' => 'monthly',
        'starts_at' => $now->copy()->subDay(),
        'ends_at' => $subStatus === 'expired' ? $now->copy()->subHour() : $now->copy()->addMonth(),
        'grace_ends_at' => $subStatus === 'expired' ? $now->copy()->subMinutes(30) : $now->copy()->addMonth()->addDays(7),
        'created_by' => $ownerId,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $user = User::query()->create([
        'public_id' => (string) Str::ulid(),
        'name' => 'Test User',
        'email' => $email = 'user-'.Str::lower(Str::random(8)).'@example.test',
        'normalized_email' => $email,
        'password' => Hash::make('StrongTestPassword123!'),
        'status' => 'active',
        'security_version' => 1,
    ]);
    $user->forceFill(['email_verified_at' => $now])->save();

    $membershipPublicId = (string) Str::ulid();
    $membershipId = DB::table('memberships')->insertGetId([
        'public_id' => $membershipPublicId,
        'tenant_id' => $tenantId,
        'user_id' => $user->id,
        'role' => $role,
        'status' => 'active',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $statusId = DB::table('lead_statuses')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenantId,
        'code' => 'new',
        'name' => 'New',
        'stage' => 'active',
        'position' => 1,
    ]);

    return [
        'tenant_id' => $tenantId,
        'tenant_public_id' => $tenantPublicId,
        'user' => $user,
        'membership_id' => $membershipId,
        'membership_public_id' => $membershipPublicId,
        'status_id' => $statusId,
        'plan_version_id' => $planVersionId,
        'subscription_id' => $subscriptionId,
    ];
}

function addMobileMember(int $tenantId, string $role = 'sales', string $status = 'active'): array
{
    $now = now();
    $user = User::query()->create([
        'public_id' => (string) Str::ulid(),
        'name' => 'Rep '.Str::random(4),
        'email' => $email = 'rep-'.Str::lower(Str::random(8)).'@example.test',
        'normalized_email' => $email,
        'password' => Hash::make('StrongTestPassword123!'),
        'status' => 'active',
        'security_version' => 1,
    ]);
    $user->forceFill(['email_verified_at' => $now])->save();

    $membershipId = DB::table('memberships')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenantId,
        'user_id' => $user->id,
        'role' => $role,
        'status' => $status,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    return ['user' => $user, 'membership_id' => $membershipId];
}

function createMobileLead(int $tenantId, int $statusId, string $phone, ?int $assigneeId = null, ?array $alternatePhones = null): int
{
    $now = now();
    $reqKey = hash('sha256', Str::uuid()->toString());

    return DB::table('leads')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenantId,
        'status_id' => $statusId,
        'name' => 'Lead '.Str::random(5),
        'phone' => $phone,
        'phone_normalized' => PhoneDigits::key($phone),
        'alternate_phones' => $alternatePhones === null ? null : json_encode($alternatePhones, JSON_THROW_ON_ERROR),
        'source' => 'manual',
        'submission_count' => $alternatePhones === null ? 1 : 2,
        'assignee_id' => $assigneeId,
        'revision' => 1,
        'request_key' => $reqKey,
        'request_fingerprint' => $reqKey,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
}

function issueTokenFor(array $ws, string $deviceId = 'android-device-0001'): array
{
    $created = MobileAccessToken::issueFor(
        $ws['user'],
        $ws['tenant_id'],
        $ws['membership_id'],
        $deviceId,
        'Test Android',
        now()->addDays(MobileAccessToken::TTL_DAYS),
    );

    return ['plain' => $created->plainTextToken, 'model' => $created->accessToken];
}

function loginOwnerWeb($test, array $ws): string
{
    $pin = app(WorkspaceDeviceToken::class)->rotateTenantToken($ws['tenant_id'])['token'];

    $login = $test->post(mobileHost().'/login', [
        'email' => $ws['user']->email,
        'password' => 'StrongTestPassword123!',
    ])->assertRedirect(mobileHost().'/login/workspace-token');

    $verified = $test->withCookie('atelier_workspace_session', $login->getCookie('atelier_workspace_session')->getValue())
        ->post(mobileHost().'/login/workspace-token', ['workspace_token' => $pin])
        ->assertRedirect(mobileHost());

    return $verified->getCookie('atelier_workspace_session')->getValue();
}

it('issues a 90-day mobile token bound to user, tenant, and device from a logged-in session', function () {
    $ws = seedMobileWorkspace();
    $cookie = loginOwnerWeb($this, $ws);

    $response = $this->withCookie('atelier_workspace_session', $cookie)
        ->postJson(mobileHost().'/api/v1/mobile/device-token', [
            'device_id' => 'pixel-8-001',
            'device_name' => 'Pixel 8',
        ]);

    $response->assertCreated()
        ->assertJsonStructure(['token', 'token_id', 'token_type', 'abilities', 'device_id', 'device_name', 'tenant', 'expires_at'])
        ->assertJsonPath('abilities', [MobileAccessToken::ABILITY])
        ->assertJsonPath('tenant', $ws['tenant_public_id']);

    $stored = MobileAccessToken::query()->findOrFail($response->json('token_id'));
    expect($stored->tenant_id)->toBe($ws['tenant_id'])
        ->and($stored->membership_id)->toBe($ws['membership_id'])
        ->and($stored->device_id)->toBe('pixel-8-001')
        ->and($stored->expires_at->isBetween(now()->addDays(89), now()->addDays(91)))->toBeTrue();
});

it('forbids token issuance when mobile_app plan flag is disabled', function () {
    $ws = seedMobileWorkspace(mobileApp: false);
    $cookie = loginOwnerWeb($this, $ws);

    $this->withCookie('atelier_workspace_session', $cookie)
        ->postJson(mobileHost().'/api/v1/mobile/device-token', [
            'device_id' => 'pixel-8-002',
        ])
        ->assertForbidden()
        ->assertJsonPath('code', 'MOBILE_APP_NOT_IN_PLAN');
});

it('does not let a mobile bearer token access non-mobile CRM API endpoints', function () {
    $ws = seedMobileWorkspace();
    $tok = issueTokenFor($ws);

    $this->withHeaders(['Authorization' => 'Bearer '.$tok['plain']])
        ->getJson(mobileHost().'/api/v1/leads')
        ->assertUnauthorized();
});

it('enforces per-request checks for revoked, expired, security_version, inactive status, subscription, and plan flag', function () {
    $ws = seedMobileWorkspace();
    $tok = issueTokenFor($ws);

    // Expired token
    $tok['model']->forceFill(['expires_at' => now()->subMinute()])->save();
    $this->withHeaders(['Authorization' => 'Bearer '.$tok['plain']])
        ->postJson(mobileHost().'/api/v1/mobile/call-logs/sync', ['calls' => [[
            'device_call_key' => 'k-exp', 'phone' => '9876543210', 'direction' => 'outgoing', 'duration_sec' => 10, 'started_at' => now()->toIso8601String(),
        ]]])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'TOKEN_EXPIRED');

    $tok['model']->forceFill(['expires_at' => now()->addDays(90)])->save();

    // Bumped security_version (password reset / revoke sessions)
    app(RevokeSessions::class)->handle($ws['user']);
    $this->withHeaders(['Authorization' => 'Bearer '.$tok['plain']])
        ->postJson(mobileHost().'/api/v1/mobile/call-logs/sync', ['calls' => [[
            'device_call_key' => 'k-sec', 'phone' => '9876543210', 'direction' => 'outgoing', 'duration_sec' => 10, 'started_at' => now()->toIso8601String(),
        ]]])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'TOKEN_REVOKED');

    $ws['user']->forceFill(['security_version' => 1])->save();

    // Suspended tenant
    DB::table('tenants')->where('id', $ws['tenant_id'])->update(['status' => 'suspended']);
    $this->withHeaders(['Authorization' => 'Bearer '.$tok['plain']])
        ->postJson(mobileHost().'/api/v1/mobile/call-logs/sync', ['calls' => [[
            'device_call_key' => 'k-ten', 'phone' => '9876543210', 'direction' => 'outgoing', 'duration_sec' => 10, 'started_at' => now()->toIso8601String(),
        ]]])
        ->assertForbidden()
        ->assertJsonPath('code', 'TENANT_INACTIVE');

    DB::table('tenants')->where('id', $ws['tenant_id'])->update(['status' => 'active']);

    // mobile_app plan flag switched off
    DB::table('plan_versions')->where('id', $ws['plan_version_id'])->update(['mobile_app' => false]);
    $this->withHeaders(['Authorization' => 'Bearer '.$tok['plain']])
        ->postJson(mobileHost().'/api/v1/mobile/call-logs/sync', ['calls' => [[
            'device_call_key' => 'k-flag', 'phone' => '9876543210', 'direction' => 'outgoing', 'duration_sec' => 10, 'started_at' => now()->toIso8601String(),
        ]]])
        ->assertForbidden()
        ->assertJsonPath('code', 'MOBILE_APP_NOT_IN_PLAN');

    DB::table('plan_versions')->where('id', $ws['plan_version_id'])->update(['mobile_app' => true]);

    // Revoked token
    $tok['model']->delete();
    $this->withHeaders(['Authorization' => 'Bearer '.$tok['plain']])
        ->postJson(mobileHost().'/api/v1/mobile/call-logs/sync', ['calls' => [[
            'device_call_key' => 'k-rev', 'phone' => '9876543210', 'direction' => 'outgoing', 'duration_sec' => 10, 'started_at' => now()->toIso8601String(),
        ]]])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'TOKEN_REVOKED');
});

it('matches primary and alternate phones, skips unmatched, marks ambiguous as null, and deduplicates across reinstalls', function () {
    $ws = seedMobileWorkspace();
    $otherWs = seedMobileWorkspace();

    $leadPrimary = createMobileLead($ws['tenant_id'], $ws['status_id'], '+91 98765 00001');
    $leadAlt = createMobileLead($ws['tenant_id'], $ws['status_id'], '9876500002', null, ['+91 99999 88888']);
    createMobileLead($ws['tenant_id'], $ws['status_id'], '9876500003');
    createMobileLead($ws['tenant_id'], $ws['status_id'], '09876500003'); // ambiguous duplicate in same tenant
    createMobileLead($otherWs['tenant_id'], $otherWs['status_id'], '9876500004'); // other tenant only

    $tok = issueTokenFor($ws, 'device-install-1');
    $payload = ['calls' => [
        ['device_call_key' => 'call-primary', 'phone' => '09876500001', 'direction' => 'outgoing', 'duration_sec' => 120, 'started_at' => '2026-12-30T10:00:00Z', 'sim_slot' => 0],
        ['device_call_key' => 'call-alt', 'phone' => '9999988888', 'direction' => 'incoming', 'duration_sec' => 45, 'started_at' => '2026-12-30T10:05:00Z'],
        ['device_call_key' => 'call-ambiguous', 'phone' => '+919876500003', 'direction' => 'missed', 'duration_sec' => 0, 'started_at' => '2026-12-30T10:10:00Z'],
        ['device_call_key' => 'call-other-tenant', 'phone' => '9876500004', 'direction' => 'outgoing', 'duration_sec' => 30, 'started_at' => '2026-12-30T10:15:00Z'],
        ['device_call_key' => 'call-unmatched', 'phone' => '9111122222', 'direction' => 'rejected', 'duration_sec' => 0, 'started_at' => '2026-12-30T10:20:00Z'],
    ]];

    $res = $this->withHeaders(['Authorization' => 'Bearer '.$tok['plain']])
        ->postJson(mobileHost().'/api/v1/mobile/call-logs/sync', $payload)
        ->assertOk()
        ->assertExactJson([
            'results' => [
                ['device_call_key' => 'call-primary', 'status' => 'accepted'],
                ['device_call_key' => 'call-alt', 'status' => 'accepted'],
                ['device_call_key' => 'call-ambiguous', 'status' => 'accepted'],
                ['device_call_key' => 'call-other-tenant', 'status' => 'accepted'],
                ['device_call_key' => 'call-unmatched', 'status' => 'accepted'],
            ],
        ]);

    // Only matched + ambiguous rows in THIS tenant should be stored (unmatched and other-tenant skipped).
    $rows = DB::table('call_logs')->where('tenant_id', $ws['tenant_id'])->get()->keyBy('device_call_key');
    expect($rows)->toHaveCount(3)
        ->and($rows['call-primary']->lead_id)->toBe($leadPrimary)
        ->and($rows['call-primary']->match_status)->toBe('matched')
        ->and($rows['call-alt']->lead_id)->toBe($leadAlt)
        ->and($rows['call-alt']->match_status)->toBe('matched')
        ->and($rows['call-ambiguous']->lead_id)->toBeNull()
        ->and($rows['call-ambiguous']->match_status)->toBe('ambiguous')
        ->and($rows['call-ambiguous']->matched_count)->toBe(2);

    // Reinstall app with a NEW device_id and re-send the exact same batch -> zero duplicates.
    $tok2 = issueTokenFor($ws, 'device-install-2');
    $this->withHeaders(['Authorization' => 'Bearer '.$tok2['plain']])
        ->postJson(mobileHost().'/api/v1/mobile/call-logs/sync', $payload)
        ->assertOk();

    expect(DB::table('call_logs')->where('tenant_id', $ws['tenant_id'])->count())->toBe(3);
});

it('rejects contact_name and raw_meta privacy fields and does not leak other reps lead details to sales', function () {
    $ws = seedMobileWorkspace();
    $ownerMembershipId = $ws['membership_id'];
    $sales = addMobileMember($ws['tenant_id'], 'sales');
    createMobileLead($ws['tenant_id'], $ws['status_id'], '9876511111', $ownerMembershipId);

    $salesToken = issueTokenFor([
        'tenant_id' => $ws['tenant_id'],
        'membership_id' => $sales['membership_id'],
        'user' => $sales['user'],
    ]);

    // Reject contact_name
    $this->withHeaders(['Authorization' => 'Bearer '.$salesToken['plain']])
        ->postJson(mobileHost().'/api/v1/mobile/call-logs/sync', ['calls' => [[
            'device_call_key' => 'k-priv1', 'phone' => '9876511111', 'direction' => 'outgoing',
            'duration_sec' => 10, 'started_at' => '2026-12-30T12:00:00Z', 'contact_name' => 'Secret Client',
        ]]])
        ->assertUnprocessable();

    // Reject raw_meta
    $this->withHeaders(['Authorization' => 'Bearer '.$salesToken['plain']])
        ->postJson(mobileHost().'/api/v1/mobile/call-logs/sync', ['calls' => [[
            'device_call_key' => 'k-priv2', 'phone' => '9876511111', 'direction' => 'outgoing',
            'duration_sec' => 10, 'started_at' => '2026-12-30T12:00:00Z', 'raw_meta' => ['foo' => 'bar'],
        ]]])
        ->assertUnprocessable();

    // Valid call matching owner's lead returns uniform accepted status with zero lead info.
    $this->withHeaders(['Authorization' => 'Bearer '.$salesToken['plain']])
        ->postJson(mobileHost().'/api/v1/mobile/call-logs/sync', ['calls' => [[
            'device_call_key' => 'k-sales-hidden', 'phone' => '9876511111', 'direction' => 'outgoing',
            'duration_sec' => 25, 'started_at' => '2026-12-30T12:00:00Z',
        ]]])
        ->assertOk()
        ->assertExactJson([
            'results' => [
                ['device_call_key' => 'k-sales-hidden', 'status' => 'accepted'],
            ],
        ]);
});

it('keeps mobile token alive on web logout and supports app revoke and web UI revoke', function () {
    $ws = seedMobileWorkspace();
    $tok = issueTokenFor($ws, 'keep-alive-device');

    // Sign in on web first.
    $cookie = loginOwnerWeb($this, $ws);

    // Web logout must NOT revoke mobile device tokens.
    $this->withCookie('atelier_workspace_session', $cookie)
        ->post(mobileHost().'/logout')
        ->assertRedirect();

    expect(MobileAccessToken::query()->whereKey($tok['model']->id)->exists())->toBeTrue();

    // Sign back in on web to revoke from the web UI.
    $cookie2 = loginOwnerWeb($this, $ws);

    // Web UI revoke works.
    $this->withCookie('atelier_workspace_session', $cookie2)
        ->delete(mobileHost().'/settings/mobile-devices/'.$tok['model']->id)
        ->assertRedirect();

    expect(MobileAccessToken::query()->whereKey($tok['model']->id)->exists())->toBeFalse();

    // App self-revoke works (fresh stateless bearer request, no web session cookie).
    $ws['user']->refresh();
    $tok2 = issueTokenFor($ws, 'app-revoke-device');
    $this->defaultCookies = [];
    $this->app['auth']->forgetGuards();
    $this->withHeaders(['Authorization' => 'Bearer '.$tok2['plain']])
        ->postJson(mobileHost().'/api/v1/mobile/device-token/revoke')
        ->assertOk()
        ->assertJsonPath('revoked', true);

    expect(MobileAccessToken::query()->whereKey($tok2['model']->id)->exists())->toBeFalse();
});

it('preserves call_logs with lead_id null when a lead is deleted', function () {
    $ws = seedMobileWorkspace();
    $leadId = createMobileLead($ws['tenant_id'], $ws['status_id'], '9876544444');
    $leadPublicId = (string) DB::table('leads')->where('id', $leadId)->value('public_id');

    $tok = issueTokenFor($ws);
    $this->withHeaders(['Authorization' => 'Bearer '.$tok['plain']])
        ->postJson(mobileHost().'/api/v1/mobile/call-logs/sync', ['calls' => [[
            'device_call_key' => 'k-del-lead', 'phone' => '9876544444', 'direction' => 'incoming',
            'duration_sec' => 60, 'started_at' => '2026-12-30T13:00:00Z',
        ]]])
        ->assertOk();

    app(TenantContext::class)->set($ws['tenant_id']);
    try {
        app(LeadDirectory::class)->deleteWithoutBoq($leadPublicId);
    } finally {
        app(TenantContext::class)->clear();
    }

    $log = DB::table('call_logs')->where('tenant_id', $ws['tenant_id'])->where('device_call_key', 'k-del-lead')->first();
    expect($log)->not->toBeNull()
        ->and($log->lead_id)->toBeNull();
});

it('rejects token issuance without a logged-in session or without a valid CSRF token', function () {
    // 1. No session at all -> 401
    $this->postJson(mobileHost().'/api/v1/mobile/device-token', [
        'device_id' => 'no-session-device',
    ])->assertUnauthorized();

    // 2. Verify CSRF middleware (PreventRequestForgery) is active on the token issue route
    //    (Laravel's PreventRequestForgery auto-skips inside unit tests unless inspected via route middleware).
    $route = app('router')->getRoutes()->getByName('workspace.api.mobile.device-token.issue');
    expect($route)->not->toBeNull();
    $middleware = $route->gatherMiddleware();
    expect($middleware)->toContain('web')
        ->and($route->excludedMiddleware())->not->toContain(PreventRequestForgery::class)
        ->and($route->excludedMiddleware())->not->toContain(StartSession::class);
});

it('rejects a mobile token when the user account is suspended', function () {
    $ws = seedMobileWorkspace();
    $tok = issueTokenFor($ws, 'suspended-user-device');

    DB::table('users')->where('id', $ws['user']->id)->update(['status' => 'suspended']);

    $this->withHeaders(['Authorization' => 'Bearer '.$tok['plain']])
        ->postJson(mobileHost().'/api/v1/mobile/call-logs/sync', ['calls' => [[
            'device_call_key' => 'k-susp-user', 'phone' => '9876543210', 'direction' => 'outgoing',
            'duration_sec' => 10, 'started_at' => '2026-12-30T14:00:00Z',
        ]]])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'ACCOUNT_INACTIVE');
});

it('revokes mobile tokens when the user resets their password', function () {
    $ws = seedMobileWorkspace();
    $tok = issueTokenFor($ws, 'pw-reset-device');

    $broker = Password::broker('users');
    $resetToken = $broker->createToken($ws['user']);
    $status = app(ResetAccountPassword::class)->handle(
        Panel::Workspace,
        [
            'token' => $resetToken,
            'email' => $ws['user']->email,
            'password' => 'NewStrongTestPassword456!',
            'password_confirmation' => 'NewStrongTestPassword456!',
        ],
    );
    expect($status)->toBe(Password::PASSWORD_RESET);

    $this->withHeaders(['Authorization' => 'Bearer '.$tok['plain']])
        ->postJson(mobileHost().'/api/v1/mobile/call-logs/sync', ['calls' => [[
            'device_call_key' => 'k-pw-reset', 'phone' => '9876543210', 'direction' => 'outgoing',
            'duration_sec' => 10, 'started_at' => '2026-12-30T14:10:00Z',
        ]]])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'TOKEN_REVOKED');
});

it('allows deleting a company that has call_logs and personal_access_tokens', function () {
    $ws = seedMobileWorkspace();
    createMobileLead($ws['tenant_id'], $ws['status_id'], '9876555555');
    $tok = issueTokenFor($ws, 'company-delete-device');

    $this->withHeaders(['Authorization' => 'Bearer '.$tok['plain']])
        ->postJson(mobileHost().'/api/v1/mobile/call-logs/sync', ['calls' => [[
            'device_call_key' => 'k-del-company', 'phone' => '9876555555', 'direction' => 'outgoing',
            'duration_sec' => 30, 'started_at' => '2026-12-30T14:20:00Z',
        ]]])
        ->assertOk();

    expect(DB::table('call_logs')->where('tenant_id', $ws['tenant_id'])->count())->toBe(1);
    expect(DB::table('personal_access_tokens')->where('tenant_id', $ws['tenant_id'])->count())->toBe(1);

    $platformOwner = PlatformUser::query()->orderBy('id')->firstOrFail();
    $companyRevision = (int) DB::table('tenants')->where('id', $ws['tenant_id'])->value('revision');
    app(ManageCompanies::class)->delete(
        $platformOwner,
        $ws['tenant_public_id'],
        ['request_key' => Str::uuid()->toString(), 'revision' => $companyRevision],
    );

    expect(DB::table('tenants')->where('id', $ws['tenant_id'])->exists())->toBeFalse()
        ->and(DB::table('call_logs')->where('tenant_id', $ws['tenant_id'])->count())->toBe(0)
        ->and(DB::table('personal_access_tokens')->where('tenant_id', $ws['tenant_id'])->count())->toBe(0);
});

it('forbids a manager (even with ManageTeam/ManageCompany) from revoking an owner device token', function () {
    $ws = seedMobileWorkspace();
    $ownerTok = issueTokenFor($ws, 'owner-phone-1');

    $customRoleId = DB::table('workspace_roles')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $ws['tenant_id'],
        'name' => 'Ops Manager',
        'slug' => 'ops-manager',
        'permissions' => json_encode(['team.manage', 'company.manage', 'leads.edit', 'leads.view_all', 'workspace.read'], JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $manager = addMobileMember($ws['tenant_id'], 'manager');
    DB::table('memberships')->where('id', $manager['membership_id'])->update(['custom_role_id' => $customRoleId]);

    $pin = app(WorkspaceDeviceToken::class)->rotateTenantToken($ws['tenant_id'])['token'];
    $login = $this->post(mobileHost().'/login', [
        'email' => $manager['user']->email,
        'password' => 'StrongTestPassword123!',
    ])->assertRedirect(mobileHost().'/login/workspace-token');
    $verified = $this->withCookie('atelier_workspace_session', $login->getCookie('atelier_workspace_session')->getValue())
        ->post(mobileHost().'/login/workspace-token', ['workspace_token' => $pin])
        ->assertRedirect(mobileHost());

    $this->withCookie('atelier_workspace_session', $verified->getCookie('atelier_workspace_session')->getValue())
        ->deleteJson(mobileHost().'/settings/mobile-devices/'.$ownerTok['model']->id)
        ->assertForbidden();

    expect(MobileAccessToken::query()->whereKey($ownerTok['model']->id)->exists())->toBeTrue();
});

it('builds permission-driven mobile bottom navigation with Calls gated by leads.edit and without Reports', function () {
    $link = static fn (string $label, string $href): array => [
        'label' => $label, 'icon' => 'home', 'href' => $href, 'current' => false, 'preview' => false,
    ];
    $groups = [
        'Overview' => [$link('Dashboard', '/'), $link('Today’s Work', '/todays-work')],
        'Sales' => [$link('Leads', '/leads'), $link('My Leads', '/leads'), $link('Follow-ups & Tasks', '/follow-ups'), $link('Calls', '/calls'), $link('Reports & Analytics', '/reports')],
        'BOQ' => [$link('BOQ Builder', '/boq-builder'), $link('Estimates & BOQ', '/boqs'), $link('Quotations', '/quotations')],
        'Visits' => [$link('Site Visits', '/site-visits'), $link('Active Site Reviews', '/site-visits/reviews')],
    ];

    $labelsFor = static fn (string $role): array => array_column(
        BottomNav::items(Panel::Workspace, $groups, (object) ['role' => $role]),
        'short',
    );

    expect($labelsFor('owner'))->toBe(['Home', 'Leads', 'Follow-ups', 'Calls'])
        ->and($labelsFor('manager'))->toBe(['Home', 'Leads', 'Follow-ups', 'Calls'])
        ->and($labelsFor('sales'))->toBe(['Today', 'Leads', 'Follow-ups', 'Calls'])
        ->and($labelsFor('site_visitor'))->toBe(['Today', 'Visits'])
        ->and($labelsFor('site_visitor_lead'))->toBe(['Today', 'Visits', 'Reviews'])
        ->and($labelsFor('estimator'))->toBe(['Work', 'BOQs', 'Quotes'])
        ->and($labelsFor('boq_lead'))->toBe(['Work', 'Assign', 'BOQs', 'Quotes'])
        ->and($labelsFor('viewer'))->toBe(['Home', 'BOQs']);

    foreach (['owner', 'manager', 'sales', 'site_visitor', 'site_visitor_lead', 'estimator', 'boq_lead', 'viewer'] as $role) {
        $tabs = $labelsFor($role);
        expect($tabs)->not->toContain('Reports');
    }
});
