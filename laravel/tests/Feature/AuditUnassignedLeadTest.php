<?php

// A lead that nobody handles, and who it can be given to by hand.
//  1. A lead is left without a handler when everyone in the auto-distribution rule has reached the daily limit, when the
//     plan no longer includes auto-distribution, when it waits in a first-come line, or when no rule matches it.
//  2. The Owner and a Manager can give such a lead to any active co-worker who may hold leads: the Owner, a Manager,
//     Sales, or a custom role with lead access. Co-workers who are in an auto-distribution rule are no exception.
//  3. Nobody else can hand out leads, and a lead never goes to someone who cannot hold one.
// Every rule is checked with several cases.

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadDistributor;
use App\Domain\Crm\LeadHandlers;
use App\Domain\Crm\LeadIntake;
use App\Domain\Integrations\IntegrationPlan;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const AUDIT_UNASSIGNED_APP = 'http://app.atelier.test';

// Why the lead has no handler.
const AUDIT_UNASSIGNED_REASONS = ['everyone at the daily limit', 'plan without auto-distribution', 'waiting in the first-come line', 'no rule matches'];

// The co-workers of the studio who may hold a lead. The two "in the rule" receive leads from auto-distribution.
const AUDIT_UNASSIGNED_HANDLERS = ['Owner', 'Manager', 'Sales in the rule', 'second Sales in the rule', 'Sales outside the rules', 'custom role with lead access'];

// The two ways a lead is given to someone: the Owner picker, and the lead's status form.
const AUDIT_UNASSIGNED_WAYS = ['owner picker', 'status form'];

beforeEach(function () {
    $this->withCredentials();
    $this->withoutMiddleware(ThrottleRequests::class);
});

/**
 * A co-worker of the studio. $permissions makes it a custom role with exactly those permissions.
 *
 * @param  list<string>|null  $permissions
 */
function auditUnassignedMember(int $tenant, string $name, string $role, string $status = 'active', ?array $permissions = null): object
{
    $user = User::factory()->create(['name' => $name, 'password' => 'acceptance-test-passphrase']);
    $customRole = $permissions === null ? null : DB::table('workspace_roles')->insertGetId([
        'public_id' => (string) Str::ulid(), 'tenant_id' => $tenant, 'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)), 'name' => $name.' role',
        'permissions' => json_encode($permissions, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $publicId = (string) Str::ulid();
    $id = DB::table('memberships')->insertGetId([
        'public_id' => $publicId, 'tenant_id' => $tenant, 'user_id' => $user->id, 'role' => $role, 'custom_role_id' => $customRole,
        'status' => $status, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return (object) ['id' => $id, 'public_id' => $publicId, 'user' => $user, 'name' => $name];
}

/** Signs the co-worker in. Null signs out: the next requests come from a browser that is signed in to nothing. */
function auditUnassignedSignIn(TestCase $test, ?User $user): void
{
    app('auth')->forgetGuards();
    if ($user === null) {
        (fn () => $this->defaultCookies = [])->call($test);

        return;
    }
    (fn () => $this->signIntoPanel($user))->call($test);
}

/**
 * A studio with an auto-distribution rule for two of its Sales co-workers, and website enquiries arriving until
 * one is left without a handler for the given reason. That last enquiry is the lead of the test.
 */
function auditUnassignedStudio(TestCase $test, string $reason): array
{
    $fixture = (fn () => $this->entitlementFixture())->call($test);
    $tenant = (int) $fixture['tenant']->id;
    $planIncludesDistribution = fn (bool $included) => DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)
        ->update(['automation_level' => $included ? 'standard' : 'none']);
    $planIncludesDistribution(true);

    $owner = DB::table('memberships')->where('tenant_id', $tenant)->where('user_id', $fixture['user']->id)->first();
    $team = [
        'Owner' => (object) ['id' => (int) $owner->id, 'public_id' => (string) $owner->public_id, 'user' => $fixture['user'], 'name' => (string) $fixture['user']->name],
        'Manager' => auditUnassignedMember($tenant, 'Mohan Manager', 'manager'),
        'Sales in the rule' => auditUnassignedMember($tenant, 'Sana Ruled', 'sales'),
        'second Sales in the rule' => auditUnassignedMember($tenant, 'Sunil Ruled', 'sales'),
        'Sales outside the rules' => auditUnassignedMember($tenant, 'Simran Free', 'sales'),
        'custom role with lead access' => auditUnassignedMember($tenant, 'Tara Telecaller', 'viewer', permissions: ['leads.edit']),
    ];

    auditUnassignedSignIn($test, $team['Owner']->user);
    $test->post(AUDIT_UNASSIGNED_APP.'/lead-distribution/rules', [
        'name' => 'Website enquiries', 'priority' => 10,
        'method' => $reason === 'waiting in the first-come line' ? 'fifo' : 'round_robin', 'fifo_max_active' => 1,
        'conditions' => $reason === 'no rule matches' ? [['field_key' => 'source_platform', 'operator' => 'equals', 'value' => 'META']] : [],
        'targets' => array_map(
            fn (object $member): array => ['member' => $member->public_id, 'is_active' => 1] + ($reason === 'everyone at the daily limit' ? ['daily_cap' => 1] : []),
            [$team['Sales in the rule'], $team['second Sales in the rule']],
        ),
    ])->assertRedirect(AUDIT_UNASSIGNED_APP.'/lead-distribution');
    if ($reason === 'plan without auto-distribution') {
        $planIncludesDistribution(false);
    }

    // With a daily limit of one lead each, or one open lead each in the first-come line, the third enquiry finds nobody free.
    $enquiries = in_array($reason, ['everyone at the daily limit', 'waiting in the first-come line'], true) ? 3 : 1;
    $handlers = [];
    app(TenantContext::class)->set($tenant);
    for ($number = 1; $number <= $enquiries; $number++) {
        $lead = app(LeadDirectory::class)->record([
            'name' => 'Website Enquiry '.$number, 'phone' => '+91981110000'.$number, 'source' => 'organic_website',
            'intake' => LeadIntake::encode(['source_platform' => 'WEBSITE']),
        ], 'audit-unassigned:'.Str::uuid(), null, deduplicate: true);
        $handlers[] = $lead->assignee_id === null ? null : (int) $lead->assignee_id;
    }
    app(TenantContext::class)->clear();

    return ['tenant' => $tenant, 'team' => $team, 'lead' => $lead, 'handlers' => $handlers];
}

/** The lead of the test as it is stored now. */
function auditUnassignedLead(array $studio): object
{
    return DB::table('leads')->where('id', $studio['lead']->id)->firstOrFail();
}

/** Gives the lead of the test to a co-worker, the way the signed-in person would do it on screen. */
function auditUnassignedGive(TestCase $test, array $studio, string $receiver, string $way): TestResponse
{
    $lead = auditUnassignedLead($studio);
    $url = AUDIT_UNASSIGNED_APP.'/leads/'.$lead->public_id;

    return $way === 'owner picker'
        ? $test->patchJson($url.'/assign', ['assignee' => $receiver])
        : $test->patchJson($url, ['assignee' => $receiver, 'revision' => (int) $lead->revision,
            'status' => DB::table('lead_statuses')->where('id', $lead->status_id)->value('public_id')]);
}

// ── Rule 1: when a lead is left without a handler ───────────────────────────────────────────────────────────────────

it('leaves the lead without a handler', function (string $reason, array $handlers, ?string $logged, bool $waiting, bool $planIncludesDistribution) {
    $studio = auditUnassignedStudio($this, $reason);
    $lead = auditUnassignedLead($studio);
    $names = array_map(fn (?int $id): ?string => $id === null ? null : array_search($id, array_map(fn (object $member): int => $member->id, $studio['team']), true), $studio['handlers']);
    $inTheRule = [$studio['team']['Sales in the rule']->id, $studio['team']['second Sales in the rule']->id];

    expect($names)->toBe($handlers)
        ->and($lead->assignee_id)->toBeNull()
        ->and($lead->assigned_at)->toBeNull()
        ->and($lead->distribution_queued_at !== null)->toBe($waiting)
        ->and(DB::table('lead_distribution_logs')->where('lead_id', $lead->id)->value('outcome'))->toBe($logged)
        ->and(IntegrationPlan::allows($studio['tenant'], 'automation'))->toBe($planIncludesDistribution)
        ->and(collect(app(LeadDistributor::class)->distributedMemberIds($studio['tenant']))->sort()->values()->all())->toBe($inTheRule);
})->with([
    // reason, who got each enquiry in turn (null: nobody), what auto-distribution logged for the last one,
    // whether it waits in a line, whether the plan includes auto-distribution
    'everyone at the daily limit' => ['everyone at the daily limit', ['Sales in the rule', 'second Sales in the rule', null], 'skipped_cap', false, true],
    'plan without auto-distribution' => ['plan without auto-distribution', [null], null, false, false],
    'waiting in the first-come line' => ['waiting in the first-come line', ['Sales in the rule', 'second Sales in the rule', null], 'queued_fifo', true, true],
    'no rule matches' => ['no rule matches', [null], null, false, true],
]);

// ── Rule 2: the Owner and a Manager give it to any co-worker who may hold leads ─────────────────────────────────────

it('lets the Owner and a Manager give the lead to any co-worker who may hold leads', function (string $reason, string $giver, string $receiver, string $way) {
    $studio = auditUnassignedStudio($this, $reason);
    auditUnassignedSignIn($this, $studio['team'][$giver]->user);

    auditUnassignedGive($this, $studio, $studio['team'][$receiver]->public_id, $way)->assertOk();

    $lead = auditUnassignedLead($studio);
    expect((int) $lead->assignee_id)->toBe($studio['team'][$receiver]->id)
        ->and($lead->assigned_at)->not->toBeNull()
        ->and($lead->distribution_queued_at)->toBeNull()
        ->and((int) $lead->revision)->toBe((int) $studio['lead']->revision + 1);
})->with(AUDIT_UNASSIGNED_REASONS)->with(['Owner', 'Manager'])->with(AUDIT_UNASSIGNED_HANDLERS)->with(AUDIT_UNASSIGNED_WAYS);

it('opens the lead for the co-worker it was given to', function (string $reason, string $receiver) {
    $studio = auditUnassignedStudio($this, $reason);
    $page = AUDIT_UNASSIGNED_APP.'/leads/'.auditUnassignedLead($studio)->url_reference;
    auditUnassignedSignIn($this, $studio['team'][$receiver]->user);
    $this->get($page)->assertForbidden();

    auditUnassignedSignIn($this, $studio['team']['Owner']->user);
    auditUnassignedGive($this, $studio, $studio['team'][$receiver]->public_id, 'owner picker')->assertOk();

    auditUnassignedSignIn($this, $studio['team'][$receiver]->user);
    $this->get($page)->assertOk()->assertSeeText('Website Enquiry');
})->with(AUDIT_UNASSIGNED_REASONS)->with(['Sales in the rule', 'second Sales in the rule', 'Sales outside the rules', 'custom role with lead access']);

it('offers every co-worker who may hold leads, and nobody else, where the lead is given out', function (string $reason, string $viewer) {
    $studio = auditUnassignedStudio($this, $reason);
    $others = [
        auditUnassignedMember($studio['tenant'], 'Esha Estimator', 'estimator'),
        auditUnassignedMember($studio['tenant'], 'Vikram Visitor', 'site_visitor'),
        auditUnassignedMember($studio['tenant'], 'Sara Suspended', 'sales', 'suspended'),
    ];
    auditUnassignedSignIn($this, $studio['team'][$viewer]->user);

    $page = (string) $this->get(AUDIT_UNASSIGNED_APP.'/leads/'.auditUnassignedLead($studio)->url_reference)->assertOk()->getContent();
    expect(preg_match('/<form[^>]*ld-hero-owner-form.*?<\/form>/s', $page, $picker))->toBe(1);
    // The lead table carries its owner choices once, for all rows.
    $list = (string) $this->get(AUDIT_UNASSIGNED_APP.'/leads')->assertOk()->getContent();
    expect(preg_match('/data-owner-picks="([^"]*)"/', $list, $choices))->toBe(1);
    $offered = array_column(json_decode(html_entity_decode($choices[1]), true, flags: JSON_THROW_ON_ERROR), 'value');

    foreach ($studio['team'] as $member) {
        expect($picker[0])->toContain('value="'.$member->public_id.'"')
            ->and($offered)->toContain($member->public_id);
    }
    foreach ($others as $member) {
        expect($picker[0])->not->toContain($member->public_id)
            ->and($offered)->not->toContain($member->public_id);
    }
})->with(AUDIT_UNASSIGNED_REASONS)->with(['Owner', 'Manager']);

// ── Rule 3: nobody else hands out leads, and a lead never goes to someone who cannot hold one ───────────────────────

it('lets nobody else hand out the lead', function (string $reason, string $giver, int $pickerStatus, int $formStatus, string $way) {
    $studio = auditUnassignedStudio($this, $reason);
    $outsider = str_starts_with($giver, 'Owner of another company') ? (fn () => $this->entitlementFixture())->call($this)['user'] : null;
    auditUnassignedSignIn($this, match ($giver) {
        'Estimator' => auditUnassignedMember($studio['tenant'], 'Esha Estimator', 'estimator')->user,
        'Site visitor' => auditUnassignedMember($studio['tenant'], 'Vikram Visitor', 'site_visitor')->user,
        'Viewer' => auditUnassignedMember($studio['tenant'], 'Veena Viewer', 'viewer')->user,
        'nobody signed in' => null,
        default => $outsider ?? $studio['team'][$giver]->user,
    });
    // Everyone tries to give the lead to a Sales co-worker of the lead's own studio, who may hold it.
    // The outsider also tries with themselves, who may hold leads in their own company.
    $receiver = $giver === 'Owner of another company, to themselves'
        ? (string) DB::table('memberships')->where('user_id', $outsider->id)->value('public_id')
        : $studio['team']['Sales outside the rules']->public_id;

    auditUnassignedGive($this, $studio, $receiver, $way)->assertStatus($way === 'owner picker' ? $pickerStatus : $formStatus);

    $lead = auditUnassignedLead($studio);
    expect($lead->assignee_id)->toBeNull()
        ->and((int) $lead->revision)->toBe((int) $studio['lead']->revision)
        ->and($lead->distribution_queued_at)->toBe($studio['lead']->distribution_queued_at);
})->with(['everyone at the daily limit', 'plan without auto-distribution', 'waiting in the first-come line'])->with([
    // who tries, response of the owner picker, response of the status form
    'Sales in the rule' => ['Sales in the rule', 403, 403],
    'Sales outside the rules, to themselves' => ['Sales outside the rules', 403, 403],
    'custom role with lead access' => ['custom role with lead access', 403, 403],
    'Estimator' => ['Estimator', 403, 403],
    'Site visitor' => ['Site visitor', 403, 403],
    'Viewer' => ['Viewer', 403, 403],
    // In the outsider's company there is no such lead (404) and no such co-worker (422, checked first by the picker).
    'Owner of another company' => ['Owner of another company', 422, 404],
    'Owner of another company, to themselves' => ['Owner of another company, to themselves', 404, 404],
    'nobody signed in' => ['nobody signed in', 401, 401],
])->with(AUDIT_UNASSIGNED_WAYS);

it('never gives the lead to someone who cannot hold one', function (string $reason, string $giver, string $receiver, string $way) {
    $studio = auditUnassignedStudio($this, $reason);
    $receiverId = match ($receiver) {
        'Estimator' => auditUnassignedMember($studio['tenant'], 'Esha Estimator', 'estimator')->public_id,
        'Site visitor' => auditUnassignedMember($studio['tenant'], 'Vikram Visitor', 'site_visitor')->public_id,
        'Viewer' => auditUnassignedMember($studio['tenant'], 'Veena Viewer', 'viewer')->public_id,
        'custom role without lead access' => auditUnassignedMember($studio['tenant'], 'Bina Drafter', 'viewer', permissions: ['boq.edit', 'boq.view'])->public_id,
        'suspended Sales' => auditUnassignedMember($studio['tenant'], 'Sara Suspended', 'sales', 'suspended')->public_id,
        'removed Sales' => auditUnassignedMember($studio['tenant'], 'Ravi Removed', 'sales', 'revoked')->public_id,
        'invited Sales who has not joined' => auditUnassignedMember($studio['tenant'], 'Isha Invited', 'sales', 'invited')->public_id,
        'Sales of another company' => auditUnassignedMember((int) (fn () => $this->entitlementFixture())->call($this)['tenant']->id, 'Omar Outsider', 'sales')->public_id,
        'Owner of another company' => (string) DB::table('memberships')->where('user_id', (fn () => $this->entitlementFixture())->call($this)['user']->id)->value('public_id'),
        'a co-worker who does not exist' => (string) Str::ulid(),
    };
    auditUnassignedSignIn($this, $studio['team'][$giver]->user);

    auditUnassignedGive($this, $studio, $receiverId, $way)->assertStatus(422)->assertJsonPath('errors.assignee.0', LeadHandlers::REFUSAL);

    $lead = auditUnassignedLead($studio);
    expect($lead->assignee_id)->toBeNull()
        ->and((int) $lead->revision)->toBe((int) $studio['lead']->revision)
        ->and($lead->distribution_queued_at)->toBe($studio['lead']->distribution_queued_at);
})->with(['everyone at the daily limit', 'plan without auto-distribution'])->with(['Owner', 'Manager'])->with([
    'Estimator', 'Site visitor', 'Viewer', 'custom role without lead access', 'suspended Sales', 'removed Sales',
    'invited Sales who has not joined', 'Sales of another company', 'Owner of another company', 'a co-worker who does not exist',
])->with(AUDIT_UNASSIGNED_WAYS);
