<?php

use App\Domain\Crm\LeadJourney;
use App\Domain\Crm\SiteVisitWorkflow;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('latest call and explicit visit choice drive separate coloured lead markers', function () {
    $tenant = $this->entitlementFixture(false);
    $this->withCredentials();
    $this->signIntoPanel($tenant['user']);
    $base = 'http://app.atelier.test';
    $id = $this->postJson($base.'/api/v1/leads', [
        'name' => 'Dot check', 'phone' => '+919876543219', 'source' => 'manual', 'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');
    $url = $base.'/api/v1/leads/'.$id.'/call-outcome';
    $this->get($base.'/leads')->assertOk()->assertSee('Colour guide')->assertSee('journey-idle" data-step="pending"', false);
    $input = ['connection' => 'Connected', 'disposition' => 'Interested', 'notes' => 'Discussed scope', 'follow_up_preset' => 'none'];
    $this->postJson($url, $input + ['request_key' => (string) Str::uuid(), 'no_site_visit' => 1,
        'schedule_site_visit' => 1, 'visit_starts_at' => now()->addDay()->format('Y-m-d\TH:i')])->assertUnprocessable();
    foreach ([
        ['Connected', 'Interested', 'green', 'picked'],
        ['Connected', 'Call Back Later', 'yellow', 'retry'],
        ['Not connected', 'Not Picked', 'yellow', 'retry'],
        ['Connected', 'Meeting Agreed', 'green', 'picked'],
        ['Connected', 'Rejected', 'red', 'rejected'],
    ] as [$connection, $result, $tone, $key]) {
        $this->postJson($url, [
            'request_key' => (string) Str::uuid(), 'connection' => $connection, 'disposition' => $result,
            'no_site_visit' => $result === 'Interested', 'follow_up_preset' => $result === 'Call Back Later' ? '2h' : 'none',
        ] + $input)->assertOk();
        $this->get($base.'/leads')->assertOk()->assertSee('journey-'.$tone.'" data-step="'.$key.'"', false)
            ->assertSee('journey-purple" data-step="skipped"', false);
    }
});

test('visit deadlines, commercial revisions and conversion do not overwrite previous dots', function () {
    $row = (object) ['completed_site_visits' => 1, 'next_site_visit' => now()->addHour()->utc()->toDateTimeString(), 'boqs' => 1];
    expect(LeadJourney::indicators($row)[2]['state'])->toBe('scheduled');
    // A visit counts as overdue only once its start time is more than the grace period behind.
    foreach ([1 => 'scheduled', SiteVisitWorkflow::OVERDUE_GRACE_MINUTES - 1 => 'scheduled', SiteVisitWorkflow::OVERDUE_GRACE_MINUTES + 1 => 'overdue', 600 => 'overdue'] as $minutesLate => $state) {
        $row->next_site_visit = now()->subMinutes($minutesLate)->utc()->toDateTimeString();
        expect(LeadJourney::indicators($row)[2]['state'])->toBe($state);
    }
    $row->next_site_visit = null;
    expect(LeadJourney::indicators($row)[2]['state'])->toBe('completed')
        ->and(LeadJourney::indicators($row)[3]['state'])->toBe('boq');
    foreach ([['draft', false, 'draft'], ['sent', false, 'sent'], ['draft', true, 'revised'], ['sent', true, 'sent'], ['accepted', true, 'final']] as [$status, $revision, $expected]) {
        $row->latest_quotation_status = $status;
        $row->latest_quotation_revised = $revision;
        $row->latest_quotation_is_final = $status === 'accepted';
        expect(LeadJourney::indicators($row)[3]['state'])->toBe($expected)
            ->and(LeadJourney::indicators($row)[4]['state'])->toBe('pending');
    }
    $row->converted = 1;
    expect(LeadJourney::indicators($row)[4]['state'])->toBe('converted');
});

test('interested call reopens a lost lead before scheduling work exactly once', function () {
    $tenant = $this->entitlementFixture(false);
    $this->withCredentials();
    $this->signIntoPanel($tenant['user']);
    $base = 'http://app.atelier.test';
    $id = $this->postJson($base.'/api/v1/leads', [
        'name' => 'Returning enquiry', 'phone' => '+919876543210', 'source' => 'manual', 'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');
    $url = $base.'/leads/'.$id.'/call-outcome';
    $this->postJson($url, ['request_key' => (string) Str::uuid(), 'connection' => 'Connected', 'disposition' => 'Rejected'])->assertOk();
    $lead = DB::table('leads')->where('public_id', $id);
    $stage = fn () => DB::table('lead_statuses')->where('id', $lead->value('status_id'))->value('stage');
    expect($stage())->toBe('closed');
    $this->postJson($url, ['request_key' => (string) Str::uuid(), 'connection' => 'Not connected',
        'disposition' => 'Busy', 'follow_up_preset' => '2h'])->assertUnprocessable()->assertJsonValidationErrors('disposition');
    expect($stage())->toBe('closed');
    $call = ['connection' => 'Connected', 'disposition' => 'Interested', 'notes' => 'Ready to proceed',
        'request_key' => (string) Str::uuid(), 'follow_up_preset' => '2h', 'from_page' => 'leads'];
    $lead->update(['archived_at' => now()]);
    $this->postJson($url, $call)->assertUnprocessable()->assertJsonValidationErrors('disposition');
    expect($stage())->toBe('closed');
    $lead->update(['archived_at' => null]);
    $this->from($base.'/leads')->post($url, $call)->assertRedirect($base.'/leads');
    $this->postJson($url, $call)->assertOk();
    expect($stage())->toBe('active')
        ->and(DB::table('lead_tasks')->where('lead_id', $lead->value('id'))->where('kind', 'follow_up')->count())->toBe(1);
});
