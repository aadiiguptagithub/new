<?php

use App\Domain\Crm\LeadDirectoryFilters;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('advanced lead filters use the displayed latest activity and apply before pagination and CSV export', function () {
    // A working morning: late in the day the 2-hour follow-up moves to the next one.
    $this->travelTo(now('Asia/Kolkata')->next('Wednesday')->setTime(11, 0));
    $fixture = $this->entitlementFixture(false);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $base = 'http://app.atelier.test';
    $api = $base.'/api/v1/leads';
    foreach (['Other enquiry', 'Garden house'] as $i => $name) {
        $lead = $this->postJson($api, ['name' => $name, 'phone' => '+91987651234'.$i, 'source' => 'manual',
            'request_key' => (string) Str::uuid()])->assertCreated()->json('data.id');
    }
    foreach (['Initial discussion', 'Confirmed balcony'] as $note) {
        $this->postJson($api.'/'.$lead.'/call-outcome', ['connection' => 'Connected', 'disposition' => 'Interested',
            'notes' => $note, 'follow_up_preset' => '2h', 'request_key' => (string) Str::uuid()])->assertOk();
    }
    $today = now('Asia/Kolkata')->toDateString();
    $follow = now('Asia/Kolkata')->addHours(2)->toDateString();
    $params = ['calls' => 'two', 'call_status' => 'picked', 'disposition' => 'Interested', 'contact' => 'phone',
        'follow_up' => 'scheduled', 'visit_state' => 'pending', 'remark' => 'balcony', 'work_state' => 'yes',
        'created_from' => $today, 'created_to' => $today, 'submitted_from' => $today, 'worked_to' => $today,
        'follow_from' => $follow, 'follow_to' => $follow, 'boq_state' => 'no', 'converted' => 'no', 'quotation' => 'none'];
    $this->get($base.'/leads')->assertOk()->assertSee('Advanced filters')
        ->assertSeeInOrder(['Source, status & owner', 'Lead & pipeline', 'Calls & activity', 'Schedule & conversion', 'Date ranges (IST)'])
        ->assertSee('name="source"', false)->assertSee('name="call_status"', false);
    $url = $base.'/leads?'.http_build_query($params);
    $response = $this->get($url, ['X-Lead-Table-Ajax' => '1'])->assertOk()->assertJsonPath('total', 1);
    expect($response->json('html'))->toContain('Garden house', 'Clear all filters', 'Remove Latest call filter')->not->toContain('Other enquiry');
    $csv = $this->get($response->json('export_current_url'))->assertOk()->streamedContent();
    expect($csv)->toContain('Garden house')->not->toContain('Other enquiry');
    $this->getJson($api.'?remark=Initial')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson($api.'?calls=none')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson($api.'?created_from=2026-01-02&created_to=2026-01-01')->assertUnprocessable();
    $this->getJson($api.'?stage=invalid')->assertUnprocessable();
    $this->getJson($api.'?visit_from='.$today.'&visit_to='.$today)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson($api.'?calls=two&page=2')->assertOk()->assertJsonCount(0, 'data');
    foreach (LeadDirectoryFilters::OPTIONS as $key => [, $options]) {
        foreach (array_keys($options) as $value) {
            $this->getJson($api.'?'.http_build_query([$key => $value]))->assertOk();
        }
    }
});
