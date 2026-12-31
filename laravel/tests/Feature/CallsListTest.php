<?php

use App\Domain\Identity\Panel;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Support\BottomNav;
use App\Support\UiCatalogue;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

uses(DatabaseTransactions::class);

function callsTestUrl(string $path = ''): string
{
    $single = config('tenancy.single_host');
    $base = $single ? 'https://'.$single.'/app' : 'https://'.config('tenancy.workspace_host');

    return $base.$path;
}

function callsSeedWorkspace(string $role = 'owner'): array
{
    $now = now();
    $ownerId = DB::table('platform_users')->orderBy('id')->value('id');
    if ($ownerId === null) {
        $ownerId = DB::table('platform_users')->insertGetId([
            'public_id' => (string) Str::ulid(),
            'name' => 'Calls Platform Owner',
            'email' => 'cplat-'.Str::lower(Str::random(6)).'@example.test',
            'normalized_email' => 'cplat-'.Str::lower(Str::random(6)).'@example.test',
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
        'code' => 'calls-'.Str::lower(Str::random(8)),
        'name' => 'Calls Test Plan',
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
        'name' => 'Calls Test Plan v1',
        'description' => 'Test plan v1',
        'currency' => 'INR',
        'monthly_amount_minor' => 199900,
        'quarterly_amount_minor' => 559900,
        'half_yearly_amount_minor' => 1079900,
        'annual_amount_minor' => 1999000,
        'seat_limit' => 10,
        'project_limit' => 100,
        'storage_limit_bytes' => 1000000000,
        'mobile_app' => true,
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
        'name' => 'Calls Studio '.Str::random(4),
        'slug' => 'calls-'.Str::lower(Str::random(8)),
        'status' => 'active',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $subscriptionId = DB::table('tenant_subscriptions')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenantId,
        'plan_id' => $planId,
        'plan_version_id' => $planVersionId,
        'status' => 'active',
        'cycle' => 'monthly',
        'starts_at' => $now->copy()->subDay(),
        'ends_at' => $now->copy()->addMonth(),
        'grace_ends_at' => $now->copy()->addMonth()->addDays(7),
        'created_by' => $ownerId,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $email = 'cuser-'.Str::lower(Str::random(8)).'@example.test';
    $user = \App\Models\User::query()->create([
        'public_id' => (string) Str::ulid(),
        'name' => 'Calls User',
        'email' => $email,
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

function callsTestLogin($test, array $ws): array
{
    $pin = app(WorkspaceDeviceToken::class)->rotateTenantToken($ws['tenant_id'])['token'];
    $login = $test->post(callsTestUrl('/login'), [
        'email' => $ws['user']->email,
        'password' => 'StrongTestPassword123!',
    ])->assertRedirect(callsTestUrl('/login/workspace-token'));

    $verified = $test->withCookie('atelier_workspace_session', $login->getCookie('atelier_workspace_session')->getValue())
        ->post(callsTestUrl('/login/workspace-token'), ['workspace_token' => $pin])
        ->assertRedirect(callsTestUrl());

    $cookieValue = $verified->getCookie('atelier_workspace_session')->getValue();

    return [$test->withCookie('atelier_workspace_session', $cookieValue), 'atelier_workspace_session', $cookieValue];
}

function callsTestAddMember(array $ws, string $role = 'sales'): array
{
    $now = now();
    $email = Str::lower($role.'-'.Str::random(6)).'@example.test';
    $user = \App\Models\User::query()->create([
        'public_id' => (string) Str::ulid(),
        'name' => ucfirst($role).' '.Str::random(5),
        'email' => $email,
        'normalized_email' => $email,
        'password' => Hash::make('StrongTestPassword123!'),
        'status' => 'active',
        'security_version' => 1,
    ]);
    $user->forceFill(['email_verified_at' => $now])->save();

    $membershipId = DB::table('memberships')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $ws['tenant_id'],
        'user_id' => $user->id,
        'role' => $role,
        'status' => 'active',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    return [
        ...$ws,
        'user' => $user,
        'membership_id' => $membershipId,
    ];
}

function callsTestAddLead(array $ws, string $name, string $phone, ?int $assigneeId = null): int
{
    $now = now();
    $pub = (string) Str::ulid();
    $digits = preg_replace('/\D+/', '', $phone);

    return DB::table('leads')->insertGetId([
        'public_id' => $pub,
        'tenant_id' => $ws['tenant_id'],
        'status_id' => $ws['status_id'],
        'assignee_id' => $assigneeId,
        'name' => $name,
        'phone' => $phone,
        'phone_normalized' => $digits,
        'source' => 'manual',
        'request_key' => 'calls-lead-'.Str::random(10),
        'request_fingerprint' => hash('sha256', $pub),
        'created_at' => $now,
        'updated_at' => $now,
    ]);
}

function callsTestAddSyncedCall(array $ws, int $userId, int $membershipId, ?int $leadId, string $phone, string $direction, int $duration, string $startedAtUtc, string $matchStatus = 'matched'): void
{
    DB::table('call_logs')->insert([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $ws['tenant_id'],
        'user_id' => $userId,
        'membership_id' => $membershipId,
        'lead_id' => $leadId,
        'device_id' => 'android-test',
        'device_call_key' => 'key-'.Str::random(16),
        'phone_raw' => $phone,
        'phone_normalized' => preg_replace('/\D+/', '', $phone),
        'direction' => $direction,
        'duration_sec' => $duration,
        'started_at' => $startedAtUtc,
        'sim_slot' => 1,
        'match_status' => $matchStatus,
        'matched_count' => $leadId === null ? 2 : 1,
        'created_at' => now(),
    ]);
}

function callsTestAddManualCall(array $ws, int $userId, int $leadId, string $remark, string $createdAtUtc, string $disposition = 'Interested'): void
{
    DB::table('lead_activity')->insert([
        'tenant_id' => $ws['tenant_id'],
        'lead_id' => $leadId,
        'user_id' => $userId,
        'kind' => 'lead.call',
        'body' => $remark,
        'details' => json_encode([
            'connection' => 'Connected',
            'disposition' => $disposition,
        ], JSON_THROW_ON_ERROR),
        'created_at' => $createdAtUtc,
    ]);
}

it('isolates calls by tenant and restricts sales to accessible leads', function () {
    $tenantA = callsSeedWorkspace('owner');
    $salesA = callsTestAddMember($tenantA, 'sales');
    $otherSalesA = callsTestAddMember($tenantA, 'sales');
    $tenantB = callsSeedWorkspace('owner');

    $leadSalesA = callsTestAddLead($tenantA, 'Sales A Lead', '+91 90000 11111', $salesA['membership_id']);
    $leadOtherA = callsTestAddLead($tenantA, 'Other Sales Lead', '+91 90000 22222', $otherSalesA['membership_id']);
    $leadB = callsTestAddLead($tenantB, 'Tenant B Lead', '+91 90000 33333', $tenantB['membership_id']);

    $at = now()->utc()->toDateTimeString();
    callsTestAddSyncedCall($tenantA, $salesA['user']->id, $salesA['membership_id'], $leadSalesA, '+91 90000 11111', 'missed', 0, $at);
    callsTestAddManualCall($tenantA, $salesA['user']->id, $leadSalesA, 'Sales A remark', $at);
    callsTestAddSyncedCall($tenantA, $otherSalesA['user']->id, $otherSalesA['membership_id'], $leadOtherA, '+91 90000 22222', 'missed', 0, $at);
    callsTestAddManualCall($tenantA, $otherSalesA['user']->id, $leadOtherA, 'Other sales secret remark', $at);
    callsTestAddSyncedCall($tenantB, $tenantB['user']->id, $tenantB['membership_id'], $leadB, '+91 90000 33333', 'missed', 0, $at);

    // Sales A sees only their own lead's calls and missed count = 1.
    [$req] = callsTestLogin($this, $salesA);
    $req->get(callsTestUrl('/calls'))
        ->assertOk()
        ->assertSee('Sales A Lead')
        ->assertSee('Sales A remark')
        ->assertDontSee('Other Sales Lead')
        ->assertDontSee('Other sales secret remark')
        ->assertDontSee('Tenant B Lead')
        ->assertViewHas('missedCount', 1);

    // Owner A sees both Tenant A leads, never Tenant B. Missed count = 2.
    [$ownerReq] = callsTestLogin($this, $tenantA);
    $ownerReq->get(callsTestUrl('/calls'))
        ->assertOk()
        ->assertSee('Sales A Lead')
        ->assertSee('Other Sales Lead')
        ->assertDontSee('Tenant B Lead')
        ->assertViewHas('missedCount', 2);
});

it('shows ambiguous calls (no lead) strictly to the user who made them', function () {
    $owner = callsSeedWorkspace('owner');
    $sales = callsTestAddMember($owner, 'sales');
    $at = now()->utc()->toDateTimeString();

    callsTestAddSyncedCall($owner, $sales['user']->id, $sales['membership_id'], null, '+91 91111 00000', 'missed', 0, $at, 'ambiguous');

    // Sales user who made the ambiguous call sees it and missedCount = 1.
    [$salesReq] = callsTestLogin($this, $sales);
    $salesReq->get(callsTestUrl('/calls'))
        ->assertOk()
        ->assertSee('Ambiguous call (multiple leads)')
        ->assertViewHas('missedCount', 1);

    // Owner does NOT see another user's ambiguous call and missedCount = 0.
    [$ownerReq] = callsTestLogin($this, $owner);
    $ownerReq->get(callsTestUrl('/calls'))
        ->assertOk()
        ->assertDontSee('Ambiguous call (multiple leads)')
        ->assertViewHas('missedCount', 0);
});

it('filters by chip, IST date, counts missed from synced only, and paginates', function () {
    $owner = callsSeedWorkspace('owner');
    $lead = callsTestAddLead($owner, 'Filter Lead', '+91 98765 00001', $owner['membership_id']);

    $todayIst = CarbonImmutable::now('Asia/Kolkata');
    $todayUtc = $todayIst->setTime(10, 0)->utc()->toDateTimeString();
    $yesterdayIst = $todayIst->subDay();
    $yesterdayUtc = $yesterdayIst->setTime(10, 0)->utc()->toDateTimeString();

    callsTestAddSyncedCall($owner, $owner['user']->id, $owner['membership_id'], $lead, '+91 98765 00001', 'missed', 0, $todayUtc);
    callsTestAddSyncedCall($owner, $owner['user']->id, $owner['membership_id'], $lead, '+91 98765 00001', 'incoming', 45, $todayUtc);
    callsTestAddSyncedCall($owner, $owner['user']->id, $owner['membership_id'], $lead, '+91 98765 00001', 'outgoing', 120, $yesterdayUtc);
    callsTestAddManualCall($owner, $owner['user']->id, $lead, 'Manual not picked note', $todayUtc, 'No Answer');

    [$req] = callsTestLogin($this, $owner);

    // Missed count strictly from synced calls (1, not 2 despite manual "No Answer").
    $req->get(callsTestUrl('/calls?filter=missed'))
        ->assertOk()
        ->assertSee('Missed')
        ->assertDontSee('Manual not picked note')
        ->assertViewHas('missedCount', 1);

    $req->get(callsTestUrl('/calls?filter=incoming'))
        ->assertOk()
        ->assertSee('45s')
        ->assertDontSee('Manual not picked note');

    $req->get(callsTestUrl('/calls?filter=outgoing'))
        ->assertOk()
        ->assertSee('2m 0s')
        ->assertDontSee('45s');

    $req->get(callsTestUrl('/calls?filter=manual'))
        ->assertOk()
        ->assertSee('Manual not picked note')
        ->assertDontSee('45s');

    // Date filter (today IST) excludes yesterday's outgoing call.
    $req->get(callsTestUrl('/calls?date='.$todayIst->format('Y-m-d')))
        ->assertOk()
        ->assertSee('45s')
        ->assertDontSee('2m 0s');

    // Pagination: add 21 more synced calls and verify page 2.
    for ($i = 0; $i < 21; $i++) {
        callsTestAddSyncedCall($owner, $owner['user']->id, $owner['membership_id'], $lead, '+91 98765 00001', 'incoming', 10 + $i, $todayUtc);
    }

    $page1 = $req->get(callsTestUrl('/calls?filter=all'));
    $page1->assertOk();
    expect($page1->viewData('calls')->total())->toBe(25);
    expect($page1->viewData('calls')->count())->toBe(20);

    $page2 = $req->get(callsTestUrl('/calls?filter=all&page=2'));
    $page2->assertOk();
    expect($page2->viewData('calls')->count())->toBe(5);
});

it('forbids roles without leads.edit and hides the Calls tab from them', function () {
    $owner = callsSeedWorkspace('owner');
    $estimator = callsTestAddMember($owner, 'estimator');

    [$estReq] = callsTestLogin($this, $estimator);
    $estReq->get(callsTestUrl('/calls'))->assertForbidden();

    $ownerMembership = DB::table('memberships')->where('id', $owner['membership_id'])->first();
    $ownerGroups = app(UiCatalogue::class)->groups(Panel::Workspace, 'owner');
    $ownerNav = collect(BottomNav::items(Panel::Workspace, $ownerGroups, $ownerMembership))->pluck('short')->all();
    expect($ownerNav)->toContain('Calls');

    $estMembership = DB::table('memberships')->where('id', $estimator['membership_id'])->first();
    $estGroups = app(UiCatalogue::class)->groups(Panel::Workspace, 'estimator');
    $estNav = collect(BottomNav::items(Panel::Workspace, $estGroups, $estMembership))->pluck('short')->all();
    expect($estNav)->not->toContain('Calls');
});

it('binds call drawer form draft metadata to tenant, user, and lead', function () {
    $owner = callsSeedWorkspace('owner');
    $leadId = callsTestAddLead($owner, 'Draft Lead', '+91 98765 44444', $owner['membership_id']);
    $leadPub = DB::table('leads')->where('id', $leadId)->value('public_id');

    [$req] = callsTestLogin($this, $owner);
    $req->get(callsTestUrl("/leads/{$leadPub}/call-outcome"))
        ->assertOk()
        ->assertSee('data-call-tenant="'.$owner['tenant_id'].'"', false)
        ->assertSee('data-call-user="'.$owner['user']->id.'"', false)
        ->assertSee('data-call-lead="'.$leadPub.'"', false)
        ->assertSee('data-call-followup-evening', false)
        ->assertSee('data-call-discard-draft', false);
});
