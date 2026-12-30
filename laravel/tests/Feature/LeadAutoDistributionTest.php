<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadDistributor;
use App\Domain\Crm\LeadIntake;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, PanelSession::class, EntitlementFixture::class);

function makeWorkspaceMember(int $tenantId, string $name, string $role = 'sales'): object
{
    $user = User::create([
        'public_id' => (string) Str::ulid(),
        'name' => $name,
        'email' => strtolower(Str::slug($name)).'+'.Str::random(6).'@example.test',
        'password' => Hash::make('Str0ng!Pass#2026'),
        'email_verified_at' => now(),
    ]);

    $pub = (string) Str::ulid();
    $id = DB::table('memberships')->insertGetId([
        'public_id' => $pub,
        'tenant_id' => $tenantId,
        'user_id' => $user->id,
        'role' => $role,
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return (object) ['id' => $id, 'public_id' => $pub, 'user' => $user, 'name' => $name];
}

test('round robin matches deep meta, google, custom field and custom url param conditions in priority order', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    // Auto Distribution is a paid-plan feature.
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['automation_level' => 'standard']);
    $tenantId = (int) $fixture['tenant']->id;
    $this->signIntoPanel($fixture['user']);

    $repA = makeWorkspaceMember($tenantId, 'Rahul Sales');
    $repB = makeWorkspaceMember($tenantId, 'Priya Sales');

    // Create Round Robin rule matching Meta ad_name contains_any + custom_field + custom_param
    $this->post('http://app.atelier.test/lead-distribution/rules', [
        'name' => 'Meta Ecommerce Deep Rule',
        'priority' => 10,
        'match_mode' => 'all',
        'method' => 'round_robin',
        'conditions' => [
            ['field_key' => 'source_platform', 'operator' => 'equals', 'value' => 'META'],
            ['field_key' => 'ad_name', 'operator' => 'contains_any', 'value' => 'ecoome, ar_course'],
            ['field_key' => 'campaign_id', 'operator' => 'starts_with', 'value' => '120251'],
            ['field_key' => 'custom_field', 'custom_key' => 'course', 'operator' => 'is_not_empty', 'value' => ''],
            ['field_key' => 'custom_param', 'custom_key' => 'branch', 'operator' => 'in', 'value' => 'delhi, noida'],
        ],
        'targets' => [
            ['member' => $repA->public_id, 'weight' => 0, 'is_active' => 1],
            ['member' => $repB->public_id, 'weight' => 0, 'is_active' => 1],
        ],
    ])->assertRedirect('http://app.atelier.test/lead-distribution');

    app(TenantContext::class)->set($tenantId);
    $leads = app(LeadDirectory::class);

    $assignedSequence = [];
    for ($i = 1; $i <= 4; $i++) {
        $intake = LeadIntake::encode([
            'source_platform' => 'META',
            'ad_name' => 'Promo_Ecoome_V'.$i,
            'form_id' => '908622802081001',
            'custom_url_params' => ['branch' => 'Delhi'],
        ]);
        $lead = $leads->record([
            'name' => 'Meta Lead '.$i,
            'phone' => '+91980000010'.$i,
            'source' => 'facebook',
            'campaign_id' => '120251363128150388',
            'intake' => $intake,
        ], 'meta:rr:'.$i, null, deduplicate: true, routingFields: ['course' => 'Digital Marketing']);
        $assignedSequence[] = (int) $lead->assignee_id;
    }
    app(TenantContext::class)->clear();

    expect($assignedSequence)->toBe([$repA->id, $repB->id, $repA->id, $repB->id]);
});

test('percentage enforces exact deficit split and supports same member across multiple sources and rules', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    // Auto Distribution is a paid-plan feature.
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['automation_level' => 'standard']);
    $tenantId = (int) $fixture['tenant']->id;
    $this->signIntoPanel($fixture['user']);

    $repA = makeWorkspaceMember($tenantId, 'Ankit Closer');
    $repB = makeWorkspaceMember($tenantId, 'Neha Closer');

    // Rule 1: Facebook 70/30 split
    $this->post('http://app.atelier.test/lead-distribution/rules', [
        'name' => 'FB 70-30 Split',
        'priority' => 20,
        'method' => 'percentage',
        'conditions' => [
            ['field_key' => 'source', 'operator' => 'is_any_of' === 'in' ? 'in' : 'in', 'value' => 'facebook, instagram'],
        ],
        'targets' => [
            ['member' => $repA->public_id, 'weight' => 70, 'is_active' => 1],
            ['member' => $repB->public_id, 'weight' => 30, 'is_active' => 1],
        ],
    ])->assertRedirect();

    // Rule 2: Same repA also receives Widget leads (multiple sources/rules per user)
    $this->post('http://app.atelier.test/lead-distribution/rules', [
        'name' => 'Widget Dedicated Rep A',
        'priority' => 30,
        'method' => 'round_robin',
        'conditions' => [
            ['field_key' => 'source_platform', 'operator' => 'equals', 'value' => 'WIDGET'],
        ],
        'targets' => [
            ['member' => $repA->public_id, 'weight' => 100, 'is_active' => 1],
        ],
    ])->assertRedirect();

    app(TenantContext::class)->set($tenantId);
    $leads = app(LeadDirectory::class);

    $counts = [$repA->id => 0, $repB->id => 0];
    for ($i = 1; $i <= 10; $i++) {
        $lead = $leads->record([
            'name' => 'FB Split '.$i,
            'phone' => '+9198111000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT),
            'source' => 'facebook',
        ], 'fb:pct:'.$i, null, deduplicate: true);
        $counts[(int) $lead->assignee_id]++;
    }

    // Widget lead goes to repA too
    $widgetLead = $leads->record([
        'name' => 'Widget Prospect',
        'phone' => '+919822200001',
        'source' => 'organic_website',
        'intake' => LeadIntake::encode(['source_platform' => 'WIDGET', 'form_name' => 'Kitchen Estimator']),
    ], 'widget:multi:1', null, deduplicate: true);
    app(TenantContext::class)->clear();

    expect($counts[$repA->id])->toBe(7);
    expect($counts[$repB->id])->toBe(3);
    expect((int) $widgetLead->assignee_id)->toBe($repA->id);
});

test('least busy first respects daily cap and skips capped reps automatically', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    // Auto Distribution is a paid-plan feature.
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['automation_level' => 'standard']);
    $tenantId = (int) $fixture['tenant']->id;
    $this->signIntoPanel($fixture['user']);

    $repA = makeWorkspaceMember($tenantId, 'Cap Rep A');
    $repB = makeWorkspaceMember($tenantId, 'Unlimited Rep B');

    $this->post('http://app.atelier.test/lead-distribution/rules', [
        'name' => 'Website Least Busy',
        'priority' => 15,
        'method' => 'least_busy',
        'conditions' => [
            ['field_key' => 'source_platform', 'operator' => 'in', 'value' => 'WEBSITE, WORDPRESS'],
        ],
        'targets' => [
            ['member' => $repA->public_id, 'daily_cap' => 1, 'is_active' => 1],
            ['member' => $repB->public_id, 'is_active' => 1],
        ],
    ])->assertRedirect();

    app(TenantContext::class)->set($tenantId);
    $leads = app(LeadDirectory::class);
    $owners = [];
    for ($i = 1; $i <= 4; $i++) {
        $lead = $leads->record([
            'name' => 'Web Lead '.$i,
            'phone' => '+91983330000'.$i,
            'source' => 'organic_website',
            'intake' => LeadIntake::encode(['source_platform' => 'WORDPRESS', 'site_domain' => 'studio.example.com']),
        ], 'wp:lb:'.$i, null, deduplicate: true);
        $owners[] = (int) $lead->assignee_id;
    }
    app(TenantContext::class)->clear();

    // Lead 1 -> A (cap=1 reached), Leads 2, 3, 4 -> all go to B
    expect($owners)->toBe([$repA->id, $repB->id, $repB->id, $repB->id]);
});

test('fifs queues excess leads, tracks completion time and delay notes, and dispatches oldest queued lead to whoever finishes first', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    // Auto Distribution is a paid-plan feature.
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['automation_level' => 'standard']);
    $tenantId = (int) $fixture['tenant']->id;
    $this->signIntoPanel($fixture['user']);

    $repA = makeWorkspaceMember($tenantId, 'FIFS Agent A');
    $repB = makeWorkspaceMember($tenantId, 'FIFS Agent B');

    $this->post('http://app.atelier.test/lead-distribution/rules', [
        'name' => 'FIFS Website Queue',
        'priority' => 10,
        'method' => 'fifo',
        'fifo_max_active' => 1,
        'sla_minutes' => 30,
        'conditions' => [
            ['field_key' => 'source', 'operator' => 'equals', 'value' => 'organic_website'],
        ],
        'targets' => [
            ['member' => $repA->public_id, 'is_active' => 1],
            ['member' => $repB->public_id, 'is_active' => 1],
        ],
    ])->assertRedirect();

    app(TenantContext::class)->set($tenantId);
    $leads = app(LeadDirectory::class);

    $lead1 = $leads->record(['name' => 'FIFS One', 'phone' => '+919844400001', 'source' => 'organic_website'], 'fifs:1', null);
    $lead2 = $leads->record(['name' => 'FIFS Two', 'phone' => '+919844400002', 'source' => 'organic_website'], 'fifs:2', null);
    $lead3 = $leads->record(['name' => 'FIFS Three', 'phone' => '+919844400003', 'source' => 'organic_website'], 'fifs:3', null);
    app(TenantContext::class)->clear();

    expect((int) $lead1->assignee_id)->toBe($repA->id);
    expect((int) $lead2->assignee_id)->toBe($repB->id);
    expect($lead3->assignee_id)->toBeNull();
    expect($lead3->distribution_queued_at)->not->toBeNull();

    // Simulate Lead 2 was assigned 45 minutes ago (exceeds 30m SLA)
    DB::table('leads')->where('id', $lead2->id)->update(['assigned_at' => now()->subMinutes(45)]);

    // Rep B completes Lead 2 first with delay reason + experience note
    $this->post('http://app.atelier.test/leads/'.$lead2->public_id.'/complete', [
        'delay_reason' => 'callback_later',
        'closing_notes' => 'Client requested evening callback; shared 3BHK estimate cleanly.',
    ])->assertRedirect();

    $lead2After = DB::table('leads')->where('id', $lead2->id)->first();
    $lead3After = DB::table('leads')->where('id', $lead3->id)->first();

    expect($lead2After->completed_at)->not->toBeNull();
    expect((int) $lead2After->handling_seconds)->toBeGreaterThanOrEqual(2600);
    expect($lead2After->closing_delay_reason)->toBe('callback_later');
    expect($lead2After->closing_notes)->toContain('evening callback');

    // Lead 3 automatically dispatched to Rep B (who finished first!)
    expect((int) $lead3After->assignee_id)->toBe($repB->id);
    expect($lead3After->distribution_queued_at)->toBeNull();

    // Admin sees completion report with delay reason and experience notes
    $this->get('http://app.atelier.test/lead-distribution?tab=completions')
        ->assertOk()
        ->assertSee('FIFS Two')
        ->assertSee('Customer requested callback later')
        ->assertSee('evening callback')
        ->assertSee('Delayed');
});

test('the Owner can assign by hand to a co-worker inside an auto rule, and a lead without an owner still follows the rule', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    // Auto Distribution is a paid-plan feature.
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['automation_level' => 'standard']);
    $tenantId = (int) $fixture['tenant']->id;
    $this->signIntoPanel($fixture['user']);

    $distMember = makeWorkspaceMember($tenantId, 'Distributed Rep');
    $newJoiner = makeWorkspaceMember($tenantId, 'New Joiner');

    // Put only Distributed Rep into a Catch-All Fallback rule
    $this->post('http://app.atelier.test/lead-distribution/rules', [
        'name' => 'Default Fallback',
        'is_fallback' => 1,
        'method' => 'round_robin',
        'targets' => [
            ['member' => $distMember->public_id, 'is_active' => 1],
        ],
    ])->assertRedirect();

    // 1. A lead created with Distributed Rep picked by hand goes to them, although a rule manages that co-worker
    $handRes = $this->postJson('http://app.atelier.test/leads', [
        'name' => 'Hand Picked Lead',
        'phone' => '+919855500001',
        'source' => 'manual',
        'assignee' => $distMember->public_id,
        'request_key' => (string) Str::uuid(),
    ])->assertStatus(201);
    expect((int) DB::table('leads')->where('public_id', $handRes->json('data.id'))->value('assignee_id'))->toBe($distMember->id);

    // 2. Creating a lead with NO assignee -> auto-assigned to Distributed Rep via Fallback rule
    $autoRes = $this->postJson('http://app.atelier.test/leads', [
        'name' => 'Auto Routed Lead',
        'phone' => '+919855500002',
        'source' => 'manual',
        'request_key' => (string) Str::uuid(),
    ])->assertStatus(201);
    $autoLeadId = $autoRes->json('data.id');
    $autoLead = DB::table('leads')->where('public_id', $autoLeadId)->first();
    expect((int) $autoLead->assignee_id)->toBe($distMember->id);

    // 3. The Owner can take a lead away from Distributed Rep by hand
    $this->patchJson('http://app.atelier.test/leads/'.$autoLeadId.'/assign', [
        'assignee' => null,
    ])->assertOk();
    expect(DB::table('leads')->where('public_id', $autoLeadId)->value('assignee_id'))->toBeNull();

    // 4. Creating a manual lead assigned to New Joiner (not in any distribution rule) -> ALLOWED!
    $newJoinerRes = $this->postJson('http://app.atelier.test/leads', [
        'name' => 'New Joiner Manual Lead',
        'phone' => '+919855500003',
        'source' => 'manual',
        'assignee' => $newJoiner->public_id,
        'request_key' => (string) Str::uuid(),
    ])->assertStatus(201);
    $manualLead = DB::table('leads')->where('public_id', $newJoinerRes->json('data.id'))->first();
    expect((int) $manualLead->assignee_id)->toBe($newJoiner->id);

    // 5. Duplicate submission preserves original owner (does not re-distribute)
    app(TenantContext::class)->set($tenantId);
    $dedupLead = app(LeadDirectory::class)->record([
        'name' => 'New Joiner Manual Lead',
        'phone' => '+919855500003',
        'source' => 'facebook',
    ], 'dup:preserve:1', null, deduplicate: true);
    app(TenantContext::class)->clear();
    expect((int) $dedupLead->assignee_id)->toBe($newJoiner->id);

    // 6. Simulator dry-run works without mutating counters
    $beforeTotal = (int) DB::table('lead_distribution_rules')->where('tenant_id', $tenantId)->value('total_assigned');
    $this->postJson('http://app.atelier.test/lead-distribution/simulate', [
        'source_platform' => 'META',
        'source' => 'facebook',
        'form_name' => 'Test Form',
    ])->assertOk()->assertJsonPath('matched', true)->assertJsonPath('assignee_name', 'Distributed Rep');
    $afterTotal = (int) DB::table('lead_distribution_rules')->where('tenant_id', $tenantId)->value('total_assigned');
    expect($afterTotal)->toBe($beforeTotal);
});

test('auto distribution rules are strictly isolated per tenant and render page cleanly', function () {
    $this->withCredentials();
    $tenantA = $this->entitlementFixture();
    $tenantB = $this->entitlementFixture();

    $repA = makeWorkspaceMember((int) $tenantA['tenant']->id, 'Tenant A Rep');
    $ruleA = app(LeadDistributor::class)->saveRule((int) $tenantA['tenant']->id, null, [
        'name' => 'Tenant A Secret Rule',
        'method' => 'round_robin',
        'is_fallback' => true,
        'targets' => [['member' => $repA->public_id, 'is_active' => true]],
    ], (int) $tenantA['user']->id);

    $this->signIntoPanel($tenantB['user']);
    $this->get('http://app.atelier.test/lead-distribution')
        ->assertOk()
        ->assertSee('New auto-assign rule')
        ->assertDontSee('Tenant A Secret Rule');

    $this->delete('http://app.atelier.test/lead-distribution/rules/'.$ruleA->public_id)
        ->assertStatus(409);

    expect(DB::table('lead_distribution_rules')->where('public_id', $ruleA->public_id)->exists())->toBeTrue();
});

test('fifs hands a free rep the longest-waiting lead and never lets a new lead jump the queue', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    // Auto Distribution is a paid-plan feature.
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['automation_level' => 'standard']);
    $tenantId = (int) $fixture['tenant']->id;
    $this->signIntoPanel($fixture['user']);

    $repA = makeWorkspaceMember($tenantId, 'Queue Agent A');
    $repB = makeWorkspaceMember($tenantId, 'Queue Agent B');

    $this->post('http://app.atelier.test/lead-distribution/rules', [
        'name' => 'FIFS Fair Queue',
        'priority' => 10,
        'method' => 'fifo',
        'fifo_max_active' => 1,
        'sla_minutes' => 30,
        'conditions' => [
            ['field_key' => 'source', 'operator' => 'equals', 'value' => 'organic_website'],
        ],
        'targets' => [
            ['member' => $repA->public_id, 'is_active' => 1],
            ['member' => $repB->public_id, 'is_active' => 1],
        ],
    ])->assertRedirect();

    app(TenantContext::class)->set($tenantId);
    $leads = app(LeadDirectory::class);
    $record = fn (int $n) => $leads->record(['name' => 'Queue '.$n, 'phone' => '+91984550000'.$n, 'source' => 'organic_website'], 'queue:'.$n, null);
    $owner = fn (object $lead) => DB::table('leads')->where('id', $lead->id)->value('assignee_id');

    $lead1 = $record(1);
    $lead2 = $record(2);
    $lead3 = $record(3);
    expect((int) $owner($lead1))->toBe($repA->id)
        ->and((int) $owner($lead2))->toBe($repB->id)
        ->and($owner($lead3))->toBeNull();

    // Rep A becomes free without the "finished a lead" hook firing (the lead left their list).
    DB::table('leads')->where('id', $lead1->id)->update(['archived_at' => now()]);

    // The next enquiry must not overtake lead 3, which has waited longer.
    $this->travel(1)->minutes();
    $lead4 = $record(4);
    expect((int) $owner($lead3))->toBe($repA->id)
        ->and($owner($lead4))->toBeNull()
        ->and($lead4->distribution_queued_at)->not->toBeNull();

    // Rep B frees up the same way; the periodic drain hands over the waiting lead.
    DB::table('leads')->where('id', $lead2->id)->update(['archived_at' => now()]);
    expect(app(LeadDistributor::class)->drainFifoQueuesNow($tenantId))->toBe(1)
        ->and((int) $owner($lead4))->toBe($repB->id)
        ->and(DB::table('leads')->where('id', $lead4->id)->value('distribution_queued_at'))->toBeNull()
        ->and(app(LeadDistributor::class)->drainFifoQueuesNow($tenantId))->toBe(0);
    app(TenantContext::class)->clear();

    expect(DB::table('lead_distribution_logs')->where('tenant_id', $tenantId)->where('outcome', 'assigned')->count())->toBe(4);
});

test('the rule form has no priority or SLA box and editing a rule keeps its saved order and SLA', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['automation_level' => 'standard']);
    $tenantId = (int) $fixture['tenant']->id;
    $rep = makeWorkspaceMember($tenantId, 'Order Rep');
    $distributor = app(LeadDistributor::class);
    $targets = [['member' => $rep->public_id, 'is_active' => true]];

    $older = $distributor->saveRule($tenantId, null, [
        'name' => 'Older rule', 'priority' => 10, 'sla_minutes' => 30, 'method' => 'round_robin', 'targets' => $targets,
    ], (int) $fixture['user']->id);

    $this->signIntoPanel($fixture['user']);
    $this->get('http://app.atelier.test/lead-distribution')
        ->assertOk()
        ->assertDontSee('Priority (lower = first)')
        ->assertDontSee('Expected close SLA')
        ->assertDontSee('name="priority"', false)
        ->assertDontSee('name="sla_minutes"', false);

    // The form now posts neither field: the saved rule keeps its place and its SLA.
    $this->patch('http://app.atelier.test/lead-distribution/rules/'.$older->public_id, [
        'name' => 'Older rule renamed', 'method' => 'round_robin', 'targets' => $targets,
    ])->assertRedirect('http://app.atelier.test/lead-distribution');

    // A new rule goes after the existing ones.
    $this->post('http://app.atelier.test/lead-distribution/rules', [
        'name' => 'Newer rule', 'method' => 'round_robin', 'targets' => $targets,
    ])->assertRedirect('http://app.atelier.test/lead-distribution');

    $rules = DB::table('lead_distribution_rules')->where('tenant_id', $tenantId)
        ->orderBy('is_fallback')->orderBy('priority')->orderBy('id')->get(['name', 'priority', 'sla_minutes']);

    expect($rules->pluck('name')->all())->toBe(['Older rule renamed', 'Newer rule'])
        ->and((int) $rules[0]->priority)->toBe(10)
        ->and((int) $rules[0]->sla_minutes)->toBe(30)
        ->and((int) $rules[1]->priority)->toBe(100)
        ->and($rules[1]->sla_minutes)->toBeNull();
});
