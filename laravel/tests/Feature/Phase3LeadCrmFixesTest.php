<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadDistributor;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\WorkScheduleClock;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, PanelSession::class, EntitlementFixture::class);

/** @param list<string>|null $permissions */
function phase3Member(int $tenantId, string $name, string $role = 'sales', ?array $permissions = null): object
{
    $user = User::factory()->create(['name' => $name, 'password' => 'acceptance-test-passphrase']);
    $customRoleId = $permissions === null ? null : DB::table('workspace_roles')->insertGetId([
        'public_id' => (string) Str::ulid(), 'tenant_id' => $tenantId, 'slug' => Str::slug($name.' role'), 'name' => $name.' role',
        'description' => 'Phase 3 test role', 'permissions' => json_encode($permissions, JSON_THROW_ON_ERROR),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $publicId = (string) Str::ulid();
    $id = DB::table('memberships')->insertGetId([
        'public_id' => $publicId, 'tenant_id' => $tenantId, 'user_id' => $user->id, 'role' => $role,
        'custom_role_id' => $customRoleId, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return (object) ['id' => $id, 'public_id' => $publicId, 'user' => $user, 'name' => $name];
}

/** @param array<string, mixed> $fields */
function phase3Task(int $tenantId, int $leadId, int $assigneeId, array $fields = []): int
{
    return DB::table('lead_tasks')->insertGetId($fields + [
        'public_id' => (string) Str::ulid(), 'tenant_id' => $tenantId, 'lead_id' => $leadId, 'assignee_id' => $assigneeId,
        'kind' => 'follow_up', 'state' => 'open', 'starts_at' => now()->addHour(), 'priority' => 'normal',
        'request_key' => hash('sha256', (string) Str::uuid()), 'request_fingerprint' => hash('sha256', (string) Str::uuid()),
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

function phase3Lead(LeadDirectory $leads, string $name): object
{
    return $leads->record(['name' => $name, 'phone' => '+9198'.random_int(10000000, 99999999), 'source' => 'manual'], (string) Str::uuid(), null);
}

test('open follow-ups follow a lead to its new owner, and a suspended visitor\'s visit waits for a new visitor', function () {
    $fixture = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;
    $rahul = phase3Member($tenantId, 'Rahul Rep');
    $priya = phase3Member($tenantId, 'Priya Rep');
    $surveyor = phase3Member($tenantId, 'Sunil Surveyor');
    app(TenantContext::class)->set($tenantId);
    $leads = app(LeadDirectory::class);
    $actor = (int) $fixture['user']->id;

    $lead = phase3Lead($leads, 'Handover Lead');
    $leads->assign($lead->public_id, $rahul->id, $rahul->name, $actor);
    $followUp = phase3Task($tenantId, (int) $lead->id, $rahul->id);
    $visit = phase3Task($tenantId, (int) $lead->id, $surveyor->id, ['kind' => 'site_visit', 'location' => 'Plot 14, Sector 9', 'on_behalf_of_id' => $rahul->id]);
    $done = phase3Task($tenantId, (int) $lead->id, $rahul->id, ['state' => 'complete', 'finished_at' => now()]);

    $leads->assign($lead->public_id, $priya->id, $priya->name, $actor);

    $task = fn (int $id) => DB::table('lead_tasks')->where('id', $id)->first();
    expect((int) $task($followUp)->assignee_id)->toBe($priya->id)
        ->and((int) $task($visit)->assignee_id)->toBe($surveyor->id)
        ->and((int) $task($visit)->on_behalf_of_id)->toBe($priya->id)
        // Finished work stays in the name of whoever did it.
        ->and((int) $task($done)->assignee_id)->toBe($rahul->id)
        ->and(DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'task.handed_over')->count())->toBe(1);
    app(TenantContext::class)->clear();

    // Suspending the surveyor puts the visit back on the unassigned list: a lead's owner does not go on site.
    $this->signIntoPanel($fixture['user']);
    $this->patch('http://app.atelier.test/team/members/'.$surveyor->public_id, ['role_choice' => 'sales', 'status' => 'suspended'])
        ->assertRedirect()->assertSessionHasNoErrors();
    expect(DB::table('memberships')->where('id', $surveyor->id)->value('status'))->toBe('suspended')
        ->and($task($visit)->assignee_id)->toBeNull()
        ->and($task($visit)->on_behalf_of_id)->toBeNull()
        ->and($task($visit)->state)->toBe('open');
});

test('a reopened lead keeps its earlier handling time and adds only the new spell', function () {
    $fixture = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;
    app(TenantContext::class)->set($tenantId);
    $leads = app(LeadDirectory::class);
    $actor = (int) $fixture['user']->id;
    $lead = phase3Lead($leads, 'Reopened Lead');
    $status = fn (string $code) => (string) DB::table('lead_statuses')->where('tenant_id', $tenantId)->where('code', $code)->value('public_id');
    $row = fn () => DB::table('leads')->where('id', $lead->id)->first();

    // Worked for an hour ten days ago, then closed.
    DB::table('leads')->where('id', $lead->id)->update(['assigned_at' => now()->subDays(10), 'created_at' => now()->subDays(10)]);
    $leads->quickStatus($lead->public_id, $status('lost'), $actor);
    DB::table('leads')->where('id', $lead->id)->update(['handling_seconds' => 3600]);

    $leads->quickStatus($lead->public_id, $status('contacted'), $actor);
    expect($row()->completed_at)->toBeNull()
        ->and((int) $row()->handling_seconds)->toBe(3600)
        ->and($row()->handling_resumed_at)->not->toBeNull();

    // Half an hour of new work, not ten more days.
    DB::table('leads')->where('id', $lead->id)->update(['handling_resumed_at' => now()->subMinutes(30)]);
    $leads->quickStatus($lead->public_id, $status('won'), $actor);
    expect((int) $row()->handling_seconds)->toBeGreaterThanOrEqual(5400)->toBeLessThan(5460)
        ->and($row()->handling_resumed_at)->toBeNull()
        ->and($row()->completed_at)->not->toBeNull();
    app(TenantContext::class)->clear();
});

test('completing a lead needs a closed status and a lead that is not archived', function () {
    $fixture = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;
    app(TenantContext::class)->set($tenantId);
    $leads = app(LeadDirectory::class);
    $distributor = app(LeadDistributor::class);
    $actor = (int) $fixture['user']->id;
    $lead = phase3Lead($leads, 'Completion Lead');
    $status = fn (string $code) => (string) DB::table('lead_statuses')->where('tenant_id', $tenantId)->where('code', $code)->value('public_id');

    expect(fn () => $distributor->completeLead($tenantId, $lead->public_id, $actor, null, null, $status('contacted')))->toThrow(PlanConflict::class);
    expect(DB::table('leads')->where('id', $lead->id)->value('completed_at'))->toBeNull();

    $leads->setArchived($lead->public_id, true, $actor);
    expect(fn () => $distributor->completeLead($tenantId, $lead->public_id, $actor, null, null, $status('lost')))->toThrow(PlanConflict::class);
    expect(DB::table('leads')->where('id', $lead->id)->value('completed_at'))->toBeNull();

    $leads->setArchived($lead->public_id, false, $actor);
    $distributor->completeLead($tenantId, $lead->public_id, $actor, null, null, $status('lost'));
    expect(DB::table('leads')->where('id', $lead->id)->value('completed_at'))->not->toBeNull();
    app(TenantContext::class)->clear();
});

test('distribution headline numbers count every lead, not only the latest hundred shown', function () {
    $fixture = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;
    app(TenantContext::class)->set($tenantId);
    $leads = app(LeadDirectory::class);
    for ($i = 0; $i < 103; $i++) {
        phase3Lead($leads, 'Bulk Lead '.$i);
    }
    $ids = DB::table('leads')->where('tenant_id', $tenantId)->orderBy('id')->pluck('id');
    DB::table('leads')->whereIn('id', $ids->take(102))->update(['completed_at' => now(), 'handling_seconds' => 600]);
    // One slow lead among the oldest: an average over only the latest 100 would miss it.
    DB::table('leads')->where('id', $ids->first())->update(['completed_at' => now()->subDay(), 'handling_seconds' => 600 + 102 * 60]);
    DB::table('leads')->where('id', $ids->last())->update(['distribution_queued_at' => now()]);

    $data = app(LeadDistributor::class)->dashboardData($tenantId);
    expect($data['kpis']['completed_count'])->toBe(102)
        ->and($data['kpis']['queued_fifo'])->toBe(1)
        ->and($data['kpis']['avg_handling_label'])->toBe(LeadDistributor::formatDuration(660))
        ->and($data['completions'])->toHaveCount(100);
    app(TenantContext::class)->clear();
});

test('a rep returning to a percentage rule gets a short catch-up, not every new lead', function () {
    $fixture = $this->entitlementFixture();
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['automation_level' => 'standard']);
    $tenantId = (int) $fixture['tenant']->id;
    $this->signIntoPanel($fixture['user']);
    $ankit = phase3Member($tenantId, 'Ankit Closer');
    $neha = phase3Member($tenantId, 'Neha Closer');
    $this->post('http://app.atelier.test/lead-distribution/rules', [
        'name' => 'Half and half', 'priority' => 20, 'method' => 'percentage',
        'conditions' => [['field_key' => 'source', 'operator' => 'in', 'value' => 'facebook']],
        'targets' => [
            ['member' => $ankit->public_id, 'weight' => 50, 'is_active' => 1],
            ['member' => $neha->public_id, 'weight' => 50, 'is_active' => 1],
        ],
    ])->assertRedirect();
    // Neha was away while Ankit took forty leads.
    DB::table('lead_distribution_targets')->where('tenant_id', $tenantId)->where('membership_id', $ankit->id)->update(['assigned_count' => 40]);

    app(TenantContext::class)->set($tenantId);
    $leads = app(LeadDirectory::class);
    $counts = [$ankit->id => 0, $neha->id => 0];
    for ($i = 1; $i <= 12; $i++) {
        $lead = $leads->record(['name' => 'Returning '.$i, 'phone' => '+9198111222'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'source' => 'facebook'], 'fb:return:'.$i, null, deduplicate: true);
        $counts[(int) $lead->assignee_id]++;
    }
    app(TenantContext::class)->clear();

    // Three catch-up leads, then the two share the rest evenly.
    expect($counts[$neha->id])->toBeGreaterThanOrEqual(7)->toBeLessThanOrEqual(8)
        ->and($counts[$ankit->id])->toBeGreaterThanOrEqual(4);
});

test('bulk archive is all or nothing when one selected lead is not allowed', function () {
    $fixture = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;
    $rep = phase3Member($tenantId, 'Archiving Rep', 'sales', ['leads.edit', 'leads.delete']);
    $other = phase3Member($tenantId, 'Other Rep');
    app(TenantContext::class)->set($tenantId);
    $leads = app(LeadDirectory::class);
    $actor = (int) $fixture['user']->id;
    $mine = phase3Lead($leads, 'My Lead');
    $theirs = phase3Lead($leads, 'Their Lead');
    $leads->assign($mine->public_id, $rep->id, $rep->name, $actor);
    $leads->assign($theirs->public_id, $other->id, $other->name, $actor);
    app(TenantContext::class)->clear();

    $this->signIntoPanel($rep->user);
    $this->post('http://app.atelier.test/leads/bulk-archive', ['lead_ids' => [$mine->public_id, $theirs->public_id]])->assertForbidden();
    expect(DB::table('leads')->where('id', $mine->id)->value('archived_at'))->toBeNull();

    $this->post('http://app.atelier.test/leads/bulk-archive', ['lead_ids' => [$mine->public_id]])->assertRedirect();
    expect(DB::table('leads')->where('id', $mine->id)->value('archived_at'))->not->toBeNull();
});

test('a co-worker allowed to see all team leads gets the team view without being the owner', function () {
    $fixture = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;
    $lead = phase3Member($tenantId, 'Team Lead', 'sales', ['leads.edit', 'leads.view_all']);
    $rep = phase3Member($tenantId, 'Plain Rep');
    $other = phase3Member($tenantId, 'Busy Rep');
    app(TenantContext::class)->set($tenantId);
    $leads = app(LeadDirectory::class);
    $record = phase3Lead($leads, 'Zebra Crossing Villa');
    $leads->assign($record->public_id, $other->id, $other->name, (int) $fixture['user']->id);
    phase3Task($tenantId, (int) $record->id, $other->id, ['title' => 'Call about Zebra', 'starts_at' => now()->subMinutes(10)]);
    app(TenantContext::class)->clear();

    $this->signIntoPanel($lead->user);
    $this->get('http://app.atelier.test/follow-ups?due=open')->assertOk()->assertSee('Zebra Crossing Villa');

    $this->signIntoPanel($rep->user);
    $this->get('http://app.atelier.test/follow-ups?due=open')->assertOk()->assertDontSee('Zebra Crossing Villa');
});

test('work due today is counted by the India day everywhere and skips snoozed or archived work', function () {
    $fixture = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;
    $rep = phase3Member($tenantId, 'Night Rep');
    app(TenantContext::class)->set($tenantId);
    $leads = app(LeadDirectory::class);
    $actor = (int) $fixture['user']->id;
    $open = phase3Lead($leads, 'Open Lead');
    $archived = phase3Lead($leads, 'Archived Lead');
    $leads->assign($open->public_id, $rep->id, $rep->name, $actor);

    // 01:30 at night in India on the 23rd, still the 22nd in UTC.
    Carbon::setTestNow(CarbonImmutable::parse('2026-12-22 20:00:00', 'UTC'));
    try {
        $at = fn (string $ist) => CarbonImmutable::parse($ist, 'Asia/Kolkata')->utc();
        phase3Task($tenantId, (int) $open->id, $rep->id, ['starts_at' => $at('2026-12-23 10:00')]);          // today (IST)
        phase3Task($tenantId, (int) $open->id, $rep->id, ['starts_at' => $at('2026-12-22 15:00')]);          // overdue
        phase3Task($tenantId, (int) $open->id, $rep->id, ['starts_at' => $at('2026-12-24 00:30')]);          // tomorrow (IST)
        phase3Task($tenantId, (int) $open->id, $rep->id, ['starts_at' => $at('2026-12-23 09:00'), 'snoozed_until' => $at('2026-12-23 08:00')]); // snoozed
        phase3Task($tenantId, (int) $open->id, $actor > 0 ? DB::table('memberships')->where('tenant_id', $tenantId)->where('role', 'owner')->value('id') : 0, ['starts_at' => $at('2026-12-23 11:00')]); // owner's own
        phase3Task($tenantId, (int) $archived->id, $rep->id, ['starts_at' => $at('2026-12-23 10:00')]);
        DB::table('leads')->where('id', $archived->id)->update(['archived_at' => now()]);

        $clock = WorkScheduleClock::current();
        expect($clock->dueByTonight($tenantId, $rep->id)->count())->toBe(2)
            ->and($clock->dueByTonight($tenantId)->count())->toBe(3);
    } finally {
        Carbon::setTestNow();
        app(TenantContext::class)->clear();
    }
});
