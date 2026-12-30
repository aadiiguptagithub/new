<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('work schedule creates real lead tasks, filters by date and search, and completes them from the schedule', function () {
    $fixture = $this->entitlementFixture(false);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $base = 'http://app.atelier.test';
    $this->post($base.'/leads', ['name' => 'Schedule fixture lead', 'email' => 'schedule@example.test', 'source' => 'manual',
        'request_key' => (string) Str::uuid()])->assertRedirect();
    $tenantId = $fixture['tenant']->id;
    $record = DB::table('leads')->where('tenant_id', $tenantId)->firstOrFail(['public_id', 'url_reference']);
    $lead = $record->public_id;
    $reference = $base.'/leads/'.$record->url_reference;
    $this->get($base.'/leads/'.$lead.'?tab=requirements')->assertRedirect($reference.'?tab=requirements');
    $this->get($reference)->assertOk()->assertSee('Lead journey')->assertSee('BOQ & quotation');
    $this->get($base.'/')->assertOk()->assertSee('Recent Enquiries &amp; Projects', false)
        ->assertSee('Team Performance Leaderboard')->assertSee('Schedule fixture lead');
    $member = DB::table('memberships')->where('tenant_id', $tenantId)->where('user_id', $fixture['user']->id)->value('public_id');
    $this->post($base.'/work', ['lead' => $lead, 'kind' => 'follow_up', 'assignee' => $member,
        'starts_at' => now()->subDay()->format('Y-m-d\TH:i'), 'notes' => 'Discuss revised wardrobes', 'request_key' => (string) Str::uuid()])
        ->assertRedirect($base);
    // New work cannot start in the past. A task becomes overdue only when its time passes.
    expect(DB::table('lead_tasks')->where('tenant_id', $tenantId)->exists())->toBeFalse();
    $this->post($base.'/work', ['lead' => $lead, 'kind' => 'follow_up', 'assignee' => $member,
        'starts_at' => now()->addDay()->format('Y-m-d\TH:i'), 'notes' => 'Discuss revised wardrobes', 'request_key' => (string) Str::uuid()])
        ->assertRedirect($base.'/work?due=all');
    DB::table('lead_tasks')->where('tenant_id', $tenantId)->update(['starts_at' => now()]);
    $this->get($base.'/work')->assertOk()->assertSee('Discuss revised wardrobes')->assertSee('Scheduled for');
    DB::table('lead_tasks')->where('tenant_id', $tenantId)->update(['starts_at' => now()->subDay()]);
    $this->get($base.'/work?due=overdue&search=wardrobes')->assertOk()->assertSee('Schedule fixture lead');
    $this->get($base.'/work?due=overdue&search=kitchen')->assertOk()->assertDontSee('Discuss revised wardrobes');
    $task = DB::table('lead_tasks')->where('tenant_id', $tenantId)->value('public_id');
    $this->patch($base.'/leads/'.$lead.'/tasks/'.$task, ['state' => 'complete', 'from_work' => 1])->assertRedirect($base.'/work?due=all');
    $this->get($base.'/work?due=completed')->assertOk()->assertSee('Discuss revised wardrobes');
    $this->get($base.'/work')->assertOk()->assertDontSee('Discuss revised wardrobes');
    $this->get($base.'/work?new_task=1&schedule_for='.$lead.'&purpose=quotation')->assertOk()->assertSee('Send quotation');
    $date = now()->addDay()->format('Y-m-d');
    $this->post($base.'/work', ['lead' => $lead, 'task_type' => 'quotation', 'title' => 'Send kitchen quotation', 'assignee' => $member,
        'work_form' => 'new', 'work_date' => $date, 'request_key' => (string) Str::uuid()])->assertRedirect($base.'/work?due=all');
    $this->assertDatabaseHas('lead_tasks', ['tenant_id' => $tenantId, 'kind' => 'follow_up', 'task_type' => 'quotation', 'title' => 'Send kitchen quotation',
        'starts_at' => $date.' 09:00:00']);
    $this->get($base.'/work?due=all&task_type=quotation')->assertOk()->assertSee('Send kitchen quotation')->assertDontSee('Discuss revised wardrobes');
    $midnight = now('Asia/Kolkata')->startOfDay()->addDay();
    $this->post($base.'/work', [
        'lead' => $lead, 'kind' => 'follow_up', 'assignee' => $member,
        'tz' => 'Asia/Kolkata', 'starts_at' => $midnight->format('Y-m-d\TH:i'),
        'notes' => 'IST boundary', 'request_key' => (string) Str::uuid(),
    ])->assertRedirect($base.'/work?due=all');
    $row = DB::table('lead_tasks')->where('tenant_id', $tenantId)->where('notes', 'IST boundary')->firstOrFail();
    expect($row->starts_at)->toBe($midnight->copy()->utc()->toDateTimeString());
    $this->get($base.'/work?due=upcoming')->assertOk()->assertSee('IST boundary')->assertSee($midnight->format('Y-m-d\TH:i'));
    $this->get($base.'/work')->assertOk()->assertDontSee('IST boundary');
    $today = $midnight->copy()->subDay()->addHour();
    $this->patchJson($base.'/leads/'.$lead.'/tasks/'.$row->public_id.'/reschedule', [
        'starts_at' => $today->format('Y-m-d\TH:i'), 'tz' => 'Asia/Kolkata',
        'assignee' => $member, 'notes' => 'IST boundary',
    ])->assertSuccessful();
    $this->assertDatabaseHas('lead_tasks', ['id' => $row->id, 'starts_at' => $today->copy()->utc()->toDateTimeString()]);
    $this->get($base.'/work')->assertOk()->assertSee('IST boundary')->assertSee('1:00 am IST');
    $this->get($base.'/work?due=overdue')->assertOk()->assertDontSee('IST boundary');

    $other = $this->entitlementFixture(false);
    $this->signIntoPanel($other['user']);
    $this->get($reference)->assertNotFound();
    $this->get($base.'/')->assertOk()->assertDontSee('Schedule fixture lead');
});
