<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\VisitSteps;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class, VisitSteps::class);

test('C03 records scoped conversations, edited requirements, visit and follow-up state', function () {
    $this->travelTo(Carbon::parse('2026-12-01 09:00:00', 'Asia/Kolkata'));
    $tenant = $this->entitlementFixture();
    $foreign = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($tenant['user']);
    $api = 'http://app.atelier.test/api/v1/leads';
    $payload = ['name' => 'First renovation', 'phone' => '+919876543210', 'source' => 'manual'];
    $id = $this->postJson($api, $payload + ['request_key' => (string) Str::uuid()])->assertCreated()->json('data.id');
    $second = $this->postJson($api, array_replace($payload, ['name' => 'Second lead', 'phone' => '+919876543211', 'request_key' => (string) Str::uuid(),
        'intake' => ['service' => 'Modular kitchen', 'city' => 'Pune', 'traffic' => 'organic', 'website_page' => 'https://example.test/kitchens',
            'property_address' => '121 Sample Lane', 'internal_notes' => 'Internal design preference', 'contact_permission' => 'recorded']]))->assertCreated()->json('data.id');
    $base = 'http://app.atelier.test';
    $this->get($base.'/leads?traffic=organic')->assertOk()->assertSee('Second lead')->assertDontSee('First renovation');
    $export = $this->get($base.'/leads?traffic=organic&export=csv')->assertOk()->assertDownload('leads.csv')->streamedContent();
    expect($export)->toContain('Second lead')->not->toContain('First renovation', 'Internal design preference');
    $this->followingRedirects()->get($base.'/leads/'.$second)->assertOk()->assertSee('Modular kitchen')->assertSee('121 Sample Lane')->assertSee('Internal design preference');
    $lead = $api.'/'.$id;
    $detail = 'http://app.atelier.test/leads/'.$id;
    $this->followingRedirects()->get($detail)->assertOk()->assertSee('Stage 1 of 4')->assertSee('Visit decision pending');
    $profile = ['name' => 'First renovation', 'email' => 'Owner@example.test', 'requirements' => '<script>alert(1)</script>', 'revision' => 1];
    $this->patchJson($lead.'/profile', $profile)->assertOk();
    $this->patchJson($lead.'/profile', $profile)->assertConflict();
    $note = ['channel' => 'whatsapp', 'notes' => '<b>Customer replied</b>', 'request_key' => (string) Str::uuid()];
    $this->postJson($lead.'/conversations', $note)->assertOk();
    $this->postJson($lead.'/conversations', $note)->assertOk();
    $this->postJson($lead.'/conversations', array_replace($note, ['notes' => 'different note']))->assertConflict();
    $outcome = ['outcome' => 'callback_requested', 'notes' => 'Phone call recorded', 'request_key' => (string) Str::uuid()];
    $this->postJson($lead.'/call-outcome', $outcome)->assertOk();
    $this->postJson($lead.'/call-outcome', $outcome)->assertOk();
    $this->followingRedirects()->get($detail)->assertOk()->assertSee('Stage 2 of 4')->assertSee('Site Visit / No Visit')->assertSee('Call recorded');
    $skipVisit = $api.'/'.$second.'/no-site-visit';
    $this->postJson($skipVisit)->assertOk();
    $this->postJson($skipVisit)->assertOk();
    $this->getJson($api.'/'.$second)->assertOk()->assertJsonCount(2, 'activity');
    $this->followingRedirects()->get('http://app.atelier.test/leads/'.$second)->assertOk()->assertSee('No visit required');

    $member = DB::table('memberships')->where('tenant_id', $tenant['tenant']->id)->value('public_id');
    $foreignMember = DB::table('memberships')->where('tenant_id', $foreign['tenant']->id)->value('public_id');
    $task = ['kind' => 'site_visit', 'starts_at' => '2026-12-03T12:00', 'assignee' => $member,
        'location' => 'North entrance', 'request_key' => (string) Str::uuid()];
    $this->postJson($lead.'/tasks', array_replace($task, ['location' => null]))->assertUnprocessable();
    // A visit scheduled from the lead page is never assigned there, whoever is named: not a member of this
    // studio, and not a member of another one. The Site Visitor Lead or the Owner assigns it on Site Visits.
    $visit = $this->postJson($lead.'/tasks', array_replace($task, ['assignee' => $foreignMember]))->assertCreated()->json('data.id');
    expect(DB::table('lead_tasks')->where('public_id', $visit)->value('assignee_id'))->toBeNull();
    $task['request_key'] = (string) Str::uuid();
    // One open visit per lead: a second one is refused until the first is done.
    $this->postJson($lead.'/tasks', $task)->assertUnprocessable();
    $this->postJson($lead.'/no-site-visit')->assertConflict();
    $secondVisit = $this->postJson($api.'/'.$second.'/tasks', array_replace($task, ['request_key' => (string) Str::uuid()]))->assertCreated()->json('data.id');
    $this->followingRedirects()->get('http://app.atelier.test/leads/'.$second)->assertOk()
        ->assertSee('Visit scheduled');
    $this->postJson($lead.'/tasks', ['kind' => 'follow_up', 'starts_at' => '2026-12-02T12:00', 'assignee' => $member,
        'request_key' => (string) Str::uuid()])->assertCreated();
    $this->patchJson($api.'/'.$second.'/tasks/'.$visit, ['state' => 'complete'])->assertNotFound();
    $this->patchJson($lead.'/tasks/'.$visit, ['state' => 'complete'])->assertUnprocessable();
    $visitWorkflow = 'http://app.atelier.test/site-visits/'.$id.'/'.$visit.'/workflow';
    // A visit starts only after the client confirmed it, and is submitted only from the site.
    $this->postJson($visitWorkflow.'/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertStatus(422);
    $this->confirmVisit('http://app.atelier.test/site-visits/'.$id.'/'.$visit);
    $this->postJson($visitWorkflow.'/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
    $this->postJson($visitWorkflow.'/submit', ['boq_answer' => 'yes', 'gps_lat' => 25.4359, 'gps_lng' => 81.8464])->assertStatus(422);
    $this->reachSite('http://app.atelier.test/site-visits/'.$id.'/'.$visit);
    $this->postJson($visitWorkflow.'/submit', ['boq_answer' => 'yes', 'gps_lat' => 25.4359, 'gps_lng' => 81.8464])->assertOk();
    $this->patchJson($lead.'/tasks/'.$visit, ['state' => 'cancelled'])->assertConflict();
    $this->followingRedirects()->get($detail)->assertOk()->assertSee('Visit completed');
    $this->get('http://app.atelier.test/site-visits/completed')->assertOk()->assertSee('North entrance');
    $this->followingRedirects()->get('http://app.atelier.test/leads/'.$id)->assertOk()->assertDontSee($profile['requirements'], escape: false)
        ->assertSee('&lt;b&gt;Customer replied&lt;/b&gt;', escape: false);
    $this->getJson($lead)->assertOk()->assertJsonPath('data.email', 'owner@example.test')->assertJsonCount(2, 'tasks');
    $visitEditor = 'http://app.atelier.test/site-visits/'.$second.'/'.$secondVisit;
    $editedVisit = ['starts_at' => '2026-12-06T02:21', 'location' => 'Updated studio', 'notes' => 'Completed walkthrough', 'state' => 'complete'];
    $this->patchJson($visitEditor, $editedVisit)->assertUnprocessable();
    $this->patchJson($visitEditor, array_replace($editedVisit, ['state' => 'open']))->assertOk();
    $this->confirmVisit($visitEditor);
    $this->postJson($visitEditor.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
    $this->reachSite($visitEditor);
    $this->postJson($visitEditor.'/workflow/submit', ['boq_answer' => 'yes', 'gps_lat' => 25.4359, 'gps_lng' => 81.8464])->assertOk();
    $this->assertDatabaseHas('lead_tasks', ['public_id' => $secondVisit, 'starts_at' => '2026-12-05 20:51:00',
        'location' => 'Updated studio', 'notes' => 'Completed walkthrough', 'state' => 'complete']);
    $this->get('http://app.atelier.test/site-visits/completed?search=Updated')->assertOk()->assertSee('Updated studio');
    $this->patchJson($visitEditor, array_replace($editedVisit, ['state' => 'open']))->assertConflict();
    $this->signIntoPanel($foreign['user']);
    $this->get('http://app.atelier.test/site-visits')->assertOk()->assertDontSee('North entrance');
    $this->patchJson($lead.'/tasks/'.$visit, ['state' => 'complete'])->assertNotFound();
    $this->postJson($skipVisit)->assertNotFound();
    $this->patchJson($visitEditor, $editedVisit)->assertNotFound();
});

test('C03 call questionnaire publication is atomic, scoped and idempotent', function () {
    $company = $this->entitlementFixture(false);
    $other = $this->entitlementFixture(false);
    $this->withCredentials();
    $this->signIntoPanel($company['user']);
    $api = 'http://app.atelier.test/api/v1/leads';
    $lead = $this->postJson($api, ['name' => 'Finish consultation', 'phone' => '+919876543210',
        'source' => 'manual', 'request_key' => (string) Str::uuid()])->assertCreated()->json('data.id');
    $url = $api.'/'.$lead.'/call-outcome';
    $payload = ['outcome' => 'connected', 'notes' => 'Discussed finish options', 'questionnaire' => 'custom',
        'definition' => 'Preferred finish | select | required | Matte, Gloss', 'request_key' => (string) Str::uuid()];
    $this->postJson($url, array_replace($payload, ['definition' => 'Preferred finish | select | required | Matte']))
        ->assertUnprocessable()->assertJsonValidationErrors('definition');
    $this->assertDatabaseMissing('lead_forms', ['tenant_id' => $company['tenant']->id]);
    $link = $this->postJson($url, $payload)->assertOk()->json('url');
    expect(parse_url($link, PHP_URL_FRAGMENT))->toMatch('/^[0-9a-f]{64}$/');
    $this->postJson($url, $payload)->assertOk()->assertJsonMissingPath('url');
    $this->postJson($url, array_replace($payload, ['notes' => 'Changed call details']))->assertConflict();
    expect(DB::table('lead_forms')->where('tenant_id', $company['tenant']->id)->count())->toBe(1)
        ->and(DB::table('lead_questionnaire_shares')->where('tenant_id', $company['tenant']->id)->count())->toBe(1);
    $this->signIntoPanel($other['user']);
    $this->postJson($url, $payload)->assertNotFound();
});

test('C03 reschedules open follow-ups with history and paginates unlimited Q&A responses', function () {
    $this->travelTo(Carbon::parse('2026-12-01 09:00:00', 'Asia/Kolkata'));
    $company = $this->entitlementFixture();
    $other = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($company['user']);
    $api = 'http://app.atelier.test/api/v1/leads';

    $leadId = $this->postJson($api, [
        'name' => 'Paginated Q&A Lead',
        'phone' => '+919876543210',
        'source' => 'manual',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    $member = DB::table('memberships')->where('tenant_id', $company['tenant']->id)->value('public_id');
    $foreignMember = DB::table('memberships')->where('tenant_id', $other['tenant']->id)->value('public_id');

    $followUp = $this->postJson($api.'/'.$leadId.'/tasks', [
        'kind' => 'follow_up',
        'starts_at' => '2026-12-04T10:00',
        'assignee' => $member,
        'notes' => 'Initial follow-up',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    $this->patchJson($api.'/'.$leadId.'/tasks/'.$followUp.'/reschedule', [
        'starts_at' => '2026-12-05T14:30',
        'assignee' => $foreignMember,
    ])->assertNotFound();

    $this->patchJson($api.'/'.$leadId.'/tasks/'.$followUp.'/reschedule', [
        'starts_at' => '2026-12-05T14:30',
        'assignee' => $member,
        'notes' => 'Moved to afternoon',
    ])->assertOk();

    $visit = $this->postJson($api.'/'.$leadId.'/tasks', [
        'kind' => 'site_visit',
        'starts_at' => now('Asia/Kolkata')->addDays(2)->setTime(9, 0)->format('Y-m-d\TH:i'),
        'assignee' => $member,
        'location' => 'Main gate',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    $this->patchJson($api.'/'.$leadId.'/tasks/'.$visit.'/reschedule', [
        'starts_at' => now('Asia/Kolkata')->addDays(2)->setTime(11, 0)->format('Y-m-d\TH:i'),
        'assignee' => $member,
        'location' => '',
    ])->assertUnprocessable()->assertJsonValidationErrors('location');

    $this->patchJson($api.'/'.$leadId.'/tasks/'.$followUp, ['state' => 'complete'])->assertOk();
    $this->patchJson($api.'/'.$leadId.'/tasks/'.$followUp.'/reschedule', [
        'starts_at' => '2026-12-07T10:00',
        'assignee' => $member,
    ])->assertConflict();

    $leadRow = DB::table('leads')->where('tenant_id', $company['tenant']->id)->where('public_id', $leadId)->firstOrFail();
    $formId = DB::table('lead_forms')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $company['tenant']->id,
        'kind' => 'questionnaire',
        'revision' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $versionId = DB::table('lead_form_versions')->insertGetId([
        'tenant_id' => $company['tenant']->id,
        'form_id' => $formId,
        'revision' => 1,
        'title' => 'Scope Q&A',
        'fields' => json_encode([['key' => 'room', 'label' => 'Room', 'type' => 'text', 'required' => true]], JSON_THROW_ON_ERROR),
        'origins' => json_encode([], JSON_THROW_ON_ERROR),
        'theme' => 'light',
        'created_at' => now(),
    ]);
    for ($i = 1; $i <= 16; $i++) {
        $answers = json_encode(['room' => 'Room '.$i], JSON_THROW_ON_ERROR);
        DB::table('lead_form_responses')->insert([
            'tenant_id' => $company['tenant']->id,
            'lead_id' => $leadRow->id,
            'version_id' => $versionId,
            'submission_key' => hash('sha256', 'qa-page-'.$i),
            'fingerprint' => hash('sha256', $answers),
            'answers' => $answers,
            'created_at' => now(),
        ]);
    }

    $this->getJson($api.'/'.$leadId.'?responses_page=1')->assertOk()
        ->assertJsonCount(15, 'responses')
        ->assertJsonPath('responses_pagination.total', 16)
        ->assertJsonPath('responses_pagination.last', 2);

    $this->getJson($api.'/'.$leadId.'?responses_page=2')->assertOk()
        ->assertJsonCount(1, 'responses');

    $this->followingRedirects()->get('http://app.atelier.test/leads/'.$leadId.'?responses_page=2&notes_page=1')
        ->assertOk()
        ->assertSee('Room 1')
        ->assertSee('Task rescheduled');

    $this->signIntoPanel($other['user']);
    $this->patchJson($api.'/'.$leadId.'/tasks/'.$visit.'/reschedule', [
        'starts_at' => '2026-12-08T10:00',
        'assignee' => $foreignMember,
        'location' => 'Other',
    ])->assertNotFound();
});

test('V61 interested calls prepare scoped questionnaires whose numeric and date answers appear on the lead', function () {
    $company = $this->entitlementFixture(false);
    $this->withCredentials();
    $this->signIntoPanel($company['user']);
    $lead = $this->postJson('http://app.atelier.test/api/v1/leads', ['name' => 'Call workflow fixture', 'phone' => '+12025550145', 'source' => 'manual', 'request_key' => (string) Str::uuid()])->assertCreated()->json('data.id');
    $url = 'http://app.atelier.test/api/v1/leads/'.$lead.'/call-outcome';
    $payload = ['connection' => 'Connected', 'disposition' => 'Interested', 'notes' => 'Discussed interiors', 'prepare_questionnaire' => true,
        'custom_form_title' => 'Client scope', 'definition' => "Project area | number | required\nStart date | date | required\nStyle | select | required | Modern|Classic",
        'follow_up_preset' => 'none', 'request_key' => (string) Str::uuid()];
    $this->postJson($url, array_replace($payload, ['notes' => '']))->assertUnprocessable();
    $link = $this->postJson($url, $payload)->assertOk()->json('url');
    $share = basename(parse_url($link, PHP_URL_PATH));
    $token = parse_url($link, PHP_URL_FRAGMENT);
    $public = 'http://forms.atelier.test/q/'.$share;
    $this->withHeaders(['Origin' => 'http://forms.atelier.test'])->postJson($public.'/fields', ['token' => $token])->assertOk()->assertJsonPath('title', 'Client scope');
    $this->postJson($public.'/answers', ['token' => $token, 'answers' => ['field_1' => 'wrong', 'field_2' => '2027-01-10', 'field_3' => 'Modern']])->assertUnprocessable();
    $answers = ['token' => $token, 'answers' => ['field_1' => '1250', 'field_2' => '2027-01-10', 'field_3' => 'Modern']];
    $this->postJson($public.'/answers', $answers)->assertOk()->assertJsonPath('received', true);
    $this->postJson($public.'/answers', $answers)->assertOk();
    $this->followingRedirects()->get('http://app.atelier.test/leads/'.$lead.'?tab=requirements')->assertOk()->assertSee('1250')->assertSee('2027-01-10');
    $this->assertDatabaseHas('leads', ['public_id' => $lead]);
});

test('V61 rejection keeps feedback internal and not connected calls keep the lead open', function () {
    $company = $this->entitlementFixture(false);
    $this->withCredentials();
    $this->signIntoPanel($company['user']);
    $lead = $this->postJson('http://app.atelier.test/api/v1/leads', ['name' => 'Rejection fixture', 'phone' => '+12025550146', 'source' => 'manual', 'request_key' => (string) Str::uuid()])->assertCreated()->json('data.id');
    $url = 'http://app.atelier.test/api/v1/leads/'.$lead.'/call-outcome';
    $this->postJson($url, ['connection' => 'Not connected', 'disposition' => 'Busy', 'follow_up_preset' => '2h', 'request_key' => (string) Str::uuid()])->assertOk();
    $retry = ['connection' => 'Not connected', 'disposition' => 'Busy', 'follow_up_preset' => '2h', 'request_key' => (string) Str::uuid()];
    $this->postJson($url, $retry)->assertOk();
    $this->travel(3)->seconds();
    $this->postJson($url, $retry)->assertOk();
    expect(DB::table('lead_tasks')->where('tenant_id', $company['tenant']->id)->count())->toBe(2);
    $this->assertDatabaseHas('lead_tasks', ['tenant_id' => $company['tenant']->id, 'state' => 'open', 'kind' => 'follow_up']);
    $this->postJson($url, ['connection' => 'Connected', 'disposition' => 'Not Interested', 'record_internal_feedback' => true,
        'prepare_questionnaire' => true, 'definition' => 'Reason | textarea | required', 'internal_answers' => ['field_1' => 'Budget unsuitable'], 'request_key' => (string) Str::uuid()])->assertOk()->assertJsonMissingPath('url');
    expect(DB::table('lead_questionnaire_shares')->where('tenant_id', $company['tenant']->id)->count())->toBe(0);
    $this->followingRedirects()->get('http://app.atelier.test/leads/'.$lead.'?tab=conversation')->assertOk()->assertSee('Budget unsuitable');
    $this->assertDatabaseMissing('lead_tasks', ['tenant_id' => $company['tenant']->id, 'state' => 'open']);
});

test('logging a call closes the follow-up it answers and keeps the callback date in step', function () {
    $company = $this->entitlementFixture(false);
    $this->withCredentials();
    $this->signIntoPanel($company['user']);
    $lead = $this->postJson('http://app.atelier.test/api/v1/leads', ['name' => 'Follow-up fixture', 'phone' => '+12025550171', 'source' => 'manual', 'request_key' => (string) Str::uuid()])->assertCreated()->json('data.id');
    $url = 'http://app.atelier.test/api/v1/leads/'.$lead.'/call-outcome';
    $call = fn (array $fields) => $this->postJson($url, $fields + ['request_key' => (string) Str::uuid()])->assertOk();
    $tasks = fn (string $state) => DB::table('lead_tasks')->where('tenant_id', $company['tenant']->id)->where('kind', 'follow_up')->where('state', $state)->count();
    $callback = fn () => DB::table('leads')->where('public_id', $lead)->value('callback_at');

    $call(['connection' => 'Not connected', 'disposition' => 'Busy', 'follow_up_preset' => '1h']);
    expect($tasks('open'))->toBe(1);

    // The lead still has to be reached: a missed call sent without a follow-up choice closes nothing.
    DB::table('lead_tasks')->where('tenant_id', $company['tenant']->id)->update(['starts_at' => now()->subMinutes(5)]);
    $call(['connection' => 'Not connected', 'disposition' => 'RNR']);
    expect($tasks('open'))->toBe(1)->and($callback())->not->toBeNull();

    // Reaching the customer is the follow-up being done.
    $call(['connection' => 'Connected', 'disposition' => 'Send More Info', 'notes' => 'Shared the catalogue', 'follow_up_preset' => 'none']);
    expect($tasks('open'))->toBe(0)->and($tasks('complete'))->toBe(1)->and($callback())->toBeNull();

    // A new follow-up replaces the open one instead of stacking a second task.
    $call(['connection' => 'Connected', 'disposition' => 'Call Back Later', 'follow_up_preset' => '2d']);
    $call(['connection' => 'Connected', 'disposition' => 'Call Back Later', 'follow_up_preset' => 'next']);
    expect($tasks('open'))->toBe(1)->and($tasks('complete'))->toBe(2);

    // "No follow-up" leaves the lead with no follow-up, also when one was planned for later.
    $call(['connection' => 'Connected', 'disposition' => 'Send More Info', 'notes' => 'Quick check-in', 'follow_up_preset' => 'none']);
    expect($tasks('open'))->toBe(0)->and($tasks('complete'))->toBe(3)->and($callback())->toBeNull();
});
