<?php

use App\Support\DisplayTime;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\EntitlementFixture;
use Tests\Support\PlanCatalogue;

uses(DatabaseTransactions::class, EntitlementFixture::class, PlanCatalogue::class);

test('S03 platform counters match MySQL and renewal refresh converges on one current work item', function () {
    $this->freezeTime();
    $before = DB::table('tenant_subscriptions as s')->join('tenants as t', 't.id', '=', 's.tenant_id')->where('t.status', 'active');
    $trialsBefore = (clone $before)->where('s.status', 'trial')->where('s.starts_at', '<=', now())->where('s.ends_at', '>', now())->count();
    $endingBefore = (clone $before)->whereIn('s.status', ['active', 'trial'])->whereBetween('s.ends_at', [now(), now()->addDays(14)])->count();
    ['tenant' => $tenant, 'actor' => $actor] = $this->entitlementFixture();
    $this->signIntoPanel($actor);
    $url = 'http://admin.atelier.test/api/v1/platform/';
    DB::enableQueryLog();
    $response = $this->withCredentials()->getJson($url.'dashboard');
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    DB::flushQueryLog();
    expect(collect($queries)->filter(fn (array $entry) => str_contains($entry['query'], 'count(*)')
        && (str_contains($entry['query'], 'from `tenants`') || str_contains($entry['query'], 'from `tenant_subscriptions`'))))->toHaveCount(1);
    $response->assertOk()
        ->assertJsonPath('metrics.Companies', DB::table('tenants')->count())
        ->assertJsonPath('metrics.Active companies', DB::table('tenants')->where('status', 'active')->count())
        ->assertJsonPath('metrics.Current trials', $trialsBefore + 1)->assertJsonPath('metrics.Periods ending in 14 days', $endingBefore + 1);
    $this->get('http://admin.atelier.test/')->assertOk()->assertSee('Current trials');
    $this->artisan('renewals:refresh')->expectsOutputToContain('Renewal work created:')->assertSuccessful();
    $this->artisan('renewals:refresh')->expectsOutputToContain('created: 0')->assertSuccessful();
    $this->getJson($url.'renewals?kind=trial-end&to='.DisplayTime::now()->addDays(14)->toDateString().'&per_page=100')->assertOk()->assertJsonFragment(['company' => $tenant->public_id, 'kind' => 'trial-end']);
    $this->getJson($url.'renewals?from='.DisplayTime::now()->addDays(15)->toDateString())->assertOk()->assertJsonCount(0, 'data');
    $this->get('http://admin.atelier.test/renewals')->assertOk()->assertSee('Trial end')
        ->assertSeeInOrder(['Renewals due', 'Trials ending', 'Payment follow-ups', 'Open tickets', 'Renewal queue'])
        ->assertSee('View finance report')->assertSee('Review / renew');
    $this->getJson($url.'renewals?per_page=101')->assertUnprocessable();
    DB::table('tenants')->where('id', $tenant->id)->update(['status' => 'suspended']);
    $this->getJson($url.'renewals')->assertOk()->assertJsonMissing(['company' => $tenant->public_id]);
    $this->artisan('renewals:refresh')->expectsOutputToContain('Resolved:')->assertSuccessful();
    expect(DB::table('renewal_work')->where('tenant_id', $tenant->id)->count())->toBe(1);
    expect(DB::table('renewal_work')->where('tenant_id', $tenant->id)->value('resolved_at'))->not->toBeNull();
    $this->getJson($url.'renewals?state=resolved&per_page=100')->assertOk()->assertJsonFragment(['company' => $tenant->public_id]);
    $this->planActor('finance');
    $this->getJson($url.'dashboard')->assertOk()->assertJsonMissingPath('metrics.Companies');
    $this->get('http://admin.atelier.test/')->assertOk()->assertSee('Revenue overview')->assertDontSee('Customer workspaces');
    $this->getJson($url.'renewals')->assertForbidden();
    $this->planActor('operations');
    $this->get('http://admin.atelier.test/renewals')->assertOk()->assertSee('Finance access required')->assertDontSee('View finance report');
    $this->planActor('support');
    $this->getJson($url.'dashboard')->assertForbidden();
});

test('Renewals & Today’s work supports task CRUD, live attention feed, manual sync, and role isolation', function () {
    ['tenant' => $tenant, 'actor' => $actor] = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($actor);

    $admin = 'http://admin.atelier.test';
    $today = now('Asia/Kolkata')->toDateString();

    // 1. Page renders upgraded layout with Today’s work + Needs attention today + Sync queue
    $this->get($admin.'/renewals')
        ->assertOk()
        ->assertSee('Today’s work')
        ->assertSee('Needs attention today')
        ->assertSee('Add today’s work')
        ->assertSee('Sync queue')
        ->assertSee('Renewal queue');

    // 2. Create Today’s work task linked to studio
    $this->post($admin.'/renewals/tasks', [
        'title' => 'Call studio owner before annual renewal',
        'category' => 'renewal',
        'priority' => 'high',
        'due_date' => $today,
        'due_time' => '11:30',
        'company' => $tenant->public_id,
        'notes' => 'Confirm GST invoice email before issuing renewal.',
    ])->assertRedirect($admin.'/renewals');

    $task = DB::table('platform_work_tasks')->where('tenant_id', $tenant->id)->firstOrFail();
    expect($task->status)->toBe('open')->and($task->priority)->toBe('high');
    $this->assertDatabaseHas('platform_audit_events', ['action' => 'platform.work_task.created', 'subject' => $task->public_id]);

    $this->get($admin.'/renewals')
        ->assertOk()
        ->assertSee('Call studio owner before annual renewal')
        ->assertSee($tenant->name)
        ->assertSee('11:30');

    // 3. Complete task -> appears under Completed tab
    $this->patch($admin.'/renewals/tasks/'.$task->public_id, ['task_view' => 'today'])
        ->assertRedirect($admin.'/renewals?task_view=today');
    expect(DB::table('platform_work_tasks')->where('id', $task->id)->value('status'))->toBe('completed');

    $this->get($admin.'/renewals?task_view=completed')
        ->assertOk()
        ->assertSee('Call studio owner before annual renewal');

    // 4. Reopen task -> returns to Today tab
    $this->patch($admin.'/renewals/tasks/'.$task->public_id, ['task_view' => 'completed'])
        ->assertRedirect($admin.'/renewals?task_view=completed');
    expect(DB::table('platform_work_tasks')->where('id', $task->id)->value('status'))->toBe('open');

    // 5. Delete task
    $this->delete($admin.'/renewals/tasks/'.$task->public_id)
        ->assertRedirect($admin.'/renewals');
    $this->assertDatabaseMissing('platform_work_tasks', ['id' => $task->id]);

    // 6. On-demand renewal sync works and records audit event
    $this->post($admin.'/renewals/sync')->assertRedirect($admin.'/renewals');
    $this->assertDatabaseHas('platform_audit_events', ['action' => 'platform.renewals.synced', 'actor_id' => $actor->id]);

    // 7. Finance & support roles cannot create tasks or sync renewals (403)
    foreach (['finance', 'support'] as $role) {
        $this->planActor($role);
        $this->post($admin.'/renewals/tasks', [
            'title' => 'Unauthorized task',
            'category' => 'general',
            'priority' => 'normal',
            'due_date' => $today,
        ])->assertForbidden();
        $this->post($admin.'/renewals/sync')->assertForbidden();
    }
});
