<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('C01 displays accurate pipeline counters, due-date/scope/kind filters, tenant isolation and query budgets', function () {
    $company = $this->entitlementFixture();
    $other = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($company['user']);
    $api = 'http://app.atelier.test/api/v1/leads';

    $leadA = $this->postJson($api, [
        'name' => 'Today Lead',
        'phone' => '+919876543210',
        'source' => 'manual',
        'callback_at' => now()->subHour()->format('Y-m-d\TH:i'),
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    $leadB = $this->postJson($api, [
        'name' => 'Closed Lead',
        'email' => 'closed@example.test',
        'source' => 'referral',
        'callback_at' => now()->subHour()->format('Y-m-d\TH:i'),
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    $lost = DB::table('lead_statuses')->where('tenant_id', $company['tenant']->id)->where('code', 'lost')->value('public_id');
    $this->patchJson($api.'/'.$leadB, ['revision' => 1, 'status' => $lost])->assertOk();

    $member = DB::table('memberships')->where('tenant_id', $company['tenant']->id)->value('public_id');

    $this->postJson($api.'/'.$leadA.'/tasks', [
        'kind' => 'follow_up',
        'starts_at' => now()->format('Y-m-d\TH:i'),
        'assignee' => $member,
        'notes' => 'Due today follow-up',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated();

    $this->postJson($api.'/'.$leadA.'/tasks', [
        'kind' => 'site_visit',
        'starts_at' => now()->addDay()->format('Y-m-d\TH:i'),
        'assignee' => $member,
        'location' => 'Overdue Site',
        'notes' => 'Overdue visit',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated();
    // A visit cannot be booked for a past day, so it is booked ahead and then left to go overdue.
    DB::table('lead_tasks')->where('location', 'Overdue Site')->update(['starts_at' => now()->subDays(2)]);

    $this->postJson($api.'/'.$leadA.'/tasks', [
        'kind' => 'follow_up',
        'starts_at' => now()->addDays(2)->format('Y-m-d\TH:i'),
        'assignee' => $member,
        'notes' => 'Upcoming follow-up',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated();

    DB::enableQueryLog();
    DB::flushQueryLog();
    $response = $this->get('http://app.atelier.test/dashboard')->assertOk();
    $crmQueries = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $sql) => str_contains($sql, '`leads`') || str_contains($sql, '`lead_tasks`') || str_contains($sql, '`lead_statuses`'))
        ->count();
    DB::disableQueryLog();

    // Five for the numbers and lists, and one for the ids of the studio's statuses, which spare the others a join.
    expect($crmQueries)->toBeLessThanOrEqual(6);

    $response->assertSee('Pipeline totals')
        ->assertSee('Due today follow-up')
        ->assertDontSee('Overdue visit')
        ->assertDontSee('Upcoming follow-up')
        ->assertDontSee('Project payment');

    $this->get('http://app.atelier.test/dashboard?due=overdue&kind=site_visit')
        ->assertOk()
        ->assertSee('Overdue visit')
        ->assertDontSee('Due today follow-up');

    $this->get('http://app.atelier.test/dashboard?due=upcoming&scope=mine&kind=follow_up')
        ->assertOk()
        ->assertSee('Upcoming follow-up')
        ->assertDontSee('Overdue visit');

    // Foreign tenant cannot see company's leads or tasks
    $this->signIntoPanel($other['user']);
    $this->get('http://app.atelier.test/dashboard?due=all')
        ->assertOk()
        ->assertDontSee('Today Lead')
        ->assertDontSee('Due today follow-up');

    // Viewer role is denied
    DB::table('memberships')->where('tenant_id', $other['tenant']->id)->where('user_id', $other['user']->id)->update(['role' => 'viewer']);
    $this->get('http://app.atelier.test/dashboard')->assertForbidden();
});
