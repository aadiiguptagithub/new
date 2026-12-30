<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('the follow-up hub schedules, filters, snoozes, resumes and completes a task', function () {
    $fixture = $this->entitlementFixture();
    $base = 'http://app.atelier.test';
    $hub = $base.'/follow-ups';
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $lead = $this->postJson($base.'/api/v1/leads', [
        'name' => 'Follow-up hub lead', 'email' => 'follow-up@example.test', 'source' => 'manual', 'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');
    $member = DB::table('memberships')->where('tenant_id', $fixture['tenant']->id)->value('public_id');
    $this->post($hub, [
        'lead' => $lead, 'assignee' => $member, 'work_form' => 'new', 'tz' => 'Asia/Kolkata',
        'task_type' => 'whatsapp', 'title' => 'Send material samples', 'priority' => 'high',
        'work_date' => now('Asia/Kolkata')->addDay()->toDateString(), 'work_time' => '10:00',
        'request_key' => (string) Str::uuid(),
    ])->assertRedirect($hub.'?due=open');
    $task = DB::table('lead_tasks')->where('tenant_id', $fixture['tenant']->id)->firstOrFail();
    $this->get($hub.'?due=tomorrow&task_type=whatsapp&priority=high&view=agenda')
        ->assertOk()->assertSee('Send material samples')->assertSee('High priority')->assertSee('follow-up-agenda-date', false);
    $this->get($hub.'?priority=low')->assertOk()->assertDontSee('Send material samples');
    $this->patch($hub.'/'.$lead.'/'.$task->public_id.'/snooze')->assertRedirect($hub.'?due=snoozed');
    $this->get($hub)->assertOk()->assertDontSee('Send material samples');
    $this->get($hub.'?due=snoozed')->assertOk()->assertSee('Send material samples')->assertSee('Resume');
    $this->patch($hub.'/'.$lead.'/'.$task->public_id.'/snooze', ['resume' => 1])->assertRedirect($hub.'?due=open');
    $this->get($hub)->assertOk()->assertSee('Send material samples');
    $this->patch($base.'/leads/'.$lead.'/tasks/'.$task->public_id, ['state' => 'complete', 'from_follow_ups' => 1])->assertRedirect($hub);
    $this->get($hub.'?due=completed_today')->assertOk()->assertSee('Send material samples');
});

test('lead detail schedules a call inline and returns to the follow-up card', function () {
    $fixture = $this->entitlementFixture();
    $base = 'http://app.atelier.test';
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $leadId = $this->postJson($base.'/api/v1/leads', [
        'name' => 'Inline lead', 'email' => 'inline@example.test', 'source' => 'manual',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');
    $lead = DB::table('leads')->where('public_id', $leadId)->firstOrFail();
    $member = DB::table('memberships')->where('tenant_id', $fixture['tenant']->id)->value('public_id');
    $leadUrl = $base.'/leads/'.$lead->url_reference;
    $this->get($leadUrl)->assertOk()->assertSee('id="lead-follow-ups"', false)->assertSee('Save follow-up');
    $this->post($base.'/follow-ups', [
        'work_form' => 'lead-follow-up', 'lead' => $leadId, 'assignee' => $member,
        'task_type' => 'call', 'title' => 'Discuss estimate', 'tz' => 'Asia/Kolkata',
        'starts_at' => now('Asia/Kolkata')->addDay()->format('Y-m-d\TH:i'), 'request_key' => (string) Str::uuid(),
    ])->assertRedirect($leadUrl.'#lead-follow-ups');
    $this->assertDatabaseHas('lead_tasks', ['lead_id' => $lead->id, 'task_type' => 'call', 'title' => 'Discuss estimate']);
    $this->get($leadUrl)->assertOk()->assertSee('id="lead-task-history"', false)->assertSee('Discuss estimate');
});
