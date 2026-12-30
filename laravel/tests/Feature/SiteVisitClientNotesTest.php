<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Crm\LeadWork;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\VisitSteps;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class, VisitSteps::class);

function siteNotesVisit(array $fixture): array
{
    $tenant = (int) $fixture['tenant']->id;
    app(TenantContext::class)->set($tenant);
    $visitor = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $member = (string) Str::ulid();
    $memberId = DB::table('memberships')->insertGetId(['public_id' => $member, 'tenant_id' => $tenant, 'user_id' => $visitor->id, 'role' => 'site_visitor', 'status' => 'active']);
    $lead = app(LeadDirectory::class)->record(['name' => 'Visitor notes client', 'phone' => '+9198'.random_int(10000000, 99999999), 'source' => 'manual'], (string) Str::uuid(), null);
    $task = app(LeadWork::class)->schedule($lead->public_id, [
        'kind' => 'site_visit', 'starts_at' => now()->addDay()->toDateTimeString(), 'assignee' => $member,
        'location' => 'Interior site', 'request_key' => (string) Str::uuid(),
    ], $fixture['user']->id);
    $url = 'http://app.atelier.test/site-visits/'.$lead->public_id.'/'.$task->public_id;

    return compact('tenant', 'visitor', 'memberId', 'lead', 'task', 'url');
}

test('assigned visitors read only their client CRM questionnaires and remarks without CRM navigation', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    extract(siteNotesVisit($fixture));
    app(LeadDirectory::class)->activity($lead, $fixture['user']->id, 'lead.conversation', 'CRM requested warm wood finish', ['channel' => 'phone']);
    app(LeadDirectory::class)->activity($lead, $fixture['user']->id, 'lead.call', 'Morning site visit preferred', ['internal_feedback' => 'Confirm window dimensions']);
    $otherLead = app(LeadDirectory::class)->record(['name' => 'Unrelated CRM client', 'phone' => '+9198'.random_int(10000000, 99999999), 'source' => 'manual'], (string) Str::uuid(), null);
    app(LeadDirectory::class)->activity($otherLead, $fixture['user']->id, 'lead.conversation', 'Do not show unrelated remarks');
    $fields = app(LeadFormSchema::class)->fields("Room size | text\nExtra charges | number\nFinishes | text");
    $form = app(LeadForms::class)->publish(['kind' => 'questionnaire', 'title' => 'CRM design preferences', 'fields' => $fields]);
    DB::table('lead_form_responses')->insert([
        'tenant_id' => $tenant, 'lead_id' => $lead->id, 'version_id' => $form->version_id,
        'submission_key' => hash('sha256', (string) Str::uuid()), 'fingerprint' => hash('sha256', (string) Str::uuid()),
        'answers' => json_encode(['field_1' => '12 x 14 ft', 'field_2' => 0, 'field_3' => ['Wood', 'Stone']]), 'created_at' => now(),
    ]);
    $pending = app(LeadForms::class)->publish(['kind' => 'questionnaire', 'title' => 'Pending CRM survey', 'fields' => app(LeadFormSchema::class)->fields('Ceiling height | text')]);
    DB::table('lead_questionnaire_shares')->insert([
        'public_id' => (string) Str::ulid(), 'tenant_id' => $tenant, 'lead_id' => $lead->id, 'version_id' => $pending->version_id,
        'token_hash' => hash('sha256', (string) Str::uuid()), 'expires_at' => now()->addDay(), 'created_at' => now(),
    ]);
    $this->signIntoPanel($visitor);
    $this->get($url.'?section=crm')->assertOk()->assertSee('CRM requested warm wood finish')->assertSee('Confirm window dimensions')
        ->assertSee('CRM design preferences')->assertSee('12 x 14 ft')->assertSee('Wood, Stone')->assertSee('<dd>0</dd>', false)
        ->assertSee('Pending CRM survey')->assertSee('Ceiling height')->assertSee($fixture['user']->name)
        ->assertDontSee('Do not show unrelated remarks')->assertDontSee('aria-label="Lead detail sections"', false);
    $this->get('http://app.atelier.test/leads/'.$lead->public_id)->assertForbidden();
});

test('visitor questionnaires and remarks save once survive start and submit and become read only', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    extract(siteNotesVisit($fixture));
    $this->signIntoPanel($visitor);
    $payload = ['title' => 'Bedroom measurements', 'questions' => "Wall length?\nSocket position?", 'request_key' => (string) Str::uuid()];
    $questionnaire = $this->postJson($url.'/notes/questionnaire', $payload)->assertOk()->json('id');
    $this->postJson($url.'/notes/questionnaire', $payload)->assertOk()->assertJsonPath('id', $questionnaire);
    $this->postJson($url.'/notes/questionnaire', array_replace($payload, ['title' => 'Different title']))->assertConflict();
    $answers = ['questionnaire_id' => $questionnaire, 'revision' => 1, 'answers' => ['0' => '14 ft', '1' => 'South wall']];
    $this->postJson($url.'/notes/answers', $answers)->assertOk();
    $this->postJson($url.'/notes/answers', $answers)->assertConflict();
    $this->postJson($url.'/notes/answers', array_replace($answers, ['revision' => 2, 'answers' => ['9' => 'Unknown question']]))->assertUnprocessable();
    $remark = ['body' => 'Laser measurement completed', 'request_key' => (string) Str::uuid()];
    $this->postJson($url.'/notes/remark', $remark)->assertOk();
    $this->postJson($url.'/notes/remark', $remark)->assertOk();
    $this->confirmVisit($url);
    $this->postJson($url.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
    $this->get($url.'?section=questionnaires')->assertOk()->assertSee('Bedroom measurements')->assertSee('14 ft')->assertSee('Save answers');
    $this->get($url.'?section=remarks')->assertOk()->assertSee('Laser measurement completed')->assertSee($visitor->name);
    $this->reachSite($url);
    $this->postJson($url.'/workflow/submit', ['boq_answer' => 'yes', 'gps_lat' => 25.4359, 'gps_lng' => 81.8464])->assertOk();
    $report = json_decode(DB::table('lead_tasks')->where('id', $task->id)->value('visit_report'), true);
    expect($report['visitor_questionnaires'])->toHaveCount(1)->and($report['visitor_questionnaires'][0]['answers'][0])->toBe('14 ft')
        ->and($report['visitor_remarks'])->toHaveCount(1)->and($report['visitor_remarks'][0]['body'])->toBe('Laser measurement completed');
    $this->postJson($url.'/notes/questionnaire', array_replace($payload, ['request_key' => (string) Str::uuid()]))->assertUnprocessable();
    $this->postJson($url.'/notes/answers', array_replace($answers, ['revision' => 2]))->assertUnprocessable();
    $this->postJson($url.'/notes/remark', ['body' => 'Late edit', 'request_key' => (string) Str::uuid()])->assertUnprocessable();
    $this->get($url.'?section=questionnaires')->assertOk()->assertSee('14 ft')->assertDontSee('Save answers');
    expect(DB::table('lead_form_responses')->where('tenant_id', $tenant)->where('lead_id', $lead->id)->count())->toBe(0);
    $this->signIntoPanel($fixture['user']);
    $this->get($url.'?section=questionnaires')->assertOk()->assertSee('14 ft');
    $this->get($url.'?section=remarks')->assertOk()->assertSee('Laser measurement completed');
});

test('visit questionnaire builder preserves field types choices and reusable templates', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    extract(siteNotesVisit($fixture));
    $this->signIntoPanel($visitor);
    $this->get($url.'?section=report')->assertOk()->assertSee('data-form-field-builder', false)
        ->assertSee('Add new question')->assertSee('Existing Site Visit templates');
    $payload = [
        'title' => 'Typed visitor survey', 'save_as_template' => true, 'request_key' => (string) Str::uuid(),
        'definition' => "Room | text\nMeasurements | textarea\nWall width | number\nNext visit | date\nFinish | select | required | Wood, Stone\nAddress | location",
    ];
    $id = $this->postJson($url.'/notes/questionnaire', $payload)->assertOk()->json('id');
    $this->postJson($url.'/notes/questionnaire', $payload)->assertOk()->assertJsonPath('id', $id);
    $report = json_decode(DB::table('lead_tasks')->where('id', $task->id)->value('visit_report'), true);
    $entry = $report['visitor_questionnaires'][0];
    expect(array_column($entry['fields'], 'type'))->toBe(['text', 'textarea', 'number', 'date', 'select', 'location'])
        ->and($entry['fields'][4]['options'])->toBe(['Wood', 'Stone'])
        ->and(array_column($entry['fields'], 'required'))->toBe([false, false, false, false, false, false]);
    $saved = DB::table('lead_form_versions as version')->join('lead_forms as form', 'form.id', '=', 'version.form_id')
        ->where('form.tenant_id', $tenant)->where('form.public_id', $entry['template_id'])->first(['version.fields', 'form.questionnaire_for_site_visits']);
    expect(json_decode($saved->fields, true))->toBe($entry['fields'])->and((bool) $saved->questionnaire_for_site_visits)->toBeTrue();
    $this->get($url.'?section=report')->assertOk()->assertSee('Typed visitor survey')->assertSee('value="number"', false);
    $answers = ['questionnaire_id' => $id, 'revision' => 1, 'answers' => ['0' => 'Kitchen', '2' => '12.5', '3' => '2026-12-26', '4' => 'Wood']];
    foreach (['2' => 'wide', '3' => 'tomorrow', '4' => 'Unknown'] as $index => $invalid) {
        $this->postJson($url.'/notes/answers', array_replace($answers, ['answers' => array_replace($answers['answers'], [$index => $invalid])]))->assertUnprocessable();
    }
    $this->postJson($url.'/notes/answers', $answers)->assertOk();
    $this->postJson($url.'/notes/questionnaire', array_replace($payload, ['definition' => 'Bad | select | | Single', 'request_key' => (string) Str::uuid()]))->assertUnprocessable();
    $this->postJson($url.'/notes/questionnaire', array_replace($payload, ['definition' => 'Bad | file', 'request_key' => (string) Str::uuid()]))->assertUnprocessable();
    $this->confirmVisit($url);
    $this->postJson($url.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
    $this->reachSite($url);
    $this->postJson($url.'/workflow/submit', ['boq_answer' => 'yes', 'gps_lat' => 25.4359, 'gps_lng' => 81.8464])->assertOk();
    $this->get($url.'?section=report')->assertOk()->assertSee('12.5')->assertDontSee('Add new question')->assertDontSee('Save answers');
});

test('remark authors delete only their own open visit remarks and owner can delete other authors remarks', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    extract(siteNotesVisit($fixture));
    $this->signIntoPanel($visitor);
    $id = $this->postJson($url.'/notes/remark', ['body' => 'Delete this draft', 'request_key' => (string) Str::uuid()])->assertOk()->json('id');
    $keep = $this->postJson($url.'/notes/remark', ['body' => 'Keep this observation', 'request_key' => (string) Str::uuid()])->assertOk()->json('id');
    $this->get($url)->assertOk()->assertSee('aria-label="About visit remarks"', false)->assertSee('Delete remark');
    $this->deleteJson($url.'/remarks/'.$id)->assertOk()->assertJsonPath('deleted', true);
    $report = json_decode(DB::table('lead_tasks')->where('id', $task->id)->value('visit_report'), true);
    expect(array_column($report['visitor_remarks'], 'id'))->toBe([$keep]);
    expect(DB::table('lead_activity')->where('tenant_id', $tenant)->where('lead_id', $lead->id)->where('kind', 'visit.remark_deleted')->count())->toBe(1);
    $this->deleteJson($url.'/remarks/'.$id)->assertNotFound();
    $second = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $secondId = DB::table('memberships')->insertGetId(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant, 'user_id' => $second->id, 'role' => 'site_visitor', 'status' => 'active']);
    DB::table('lead_tasks')->where('id', $task->id)->update(['assignee_id' => $secondId]);
    $this->deleteJson($url.'/remarks/'.$keep)->assertForbidden();
    $this->signIntoPanel($second);
    $this->deleteJson($url.'/remarks/'.$keep)->assertForbidden();
    $this->get($url)->assertOk()->assertDontSee('aria-label="Delete remark"', false);
    $other = $this->entitlementFixture();
    $this->signIntoPanel($other['user']);
    $this->deleteJson($url.'/remarks/'.$keep)->assertNotFound();
    $this->signIntoPanel($fixture['user']);
    $this->deleteJson($url.'/remarks/'.$keep)->assertOk();
    expect(json_decode(DB::table('lead_tasks')->where('id', $task->id)->value('visit_report'), true)['visitor_remarks'])->toBe([]);
});

test('submitted visit remarks remain read only including deletion by owner', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    extract(siteNotesVisit($fixture));
    $this->signIntoPanel($visitor);
    $id = $this->postJson($url.'/notes/remark', ['body' => 'Final observation', 'request_key' => (string) Str::uuid()])->assertOk()->json('id');
    $this->confirmVisit($url);
    $this->postJson($url.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
    $this->reachSite($url);
    $this->postJson($url.'/workflow/submit', ['boq_answer' => 'yes', 'gps_lat' => 25.4359, 'gps_lng' => 81.8464])->assertOk();
    $this->deleteJson($url.'/remarks/'.$id)->assertUnprocessable();
    $this->signIntoPanel($fixture['user']);
    $this->get($url)->assertOk()->assertSee('Final observation')->assertDontSee('aria-label="Delete remark"', false);
    $this->deleteJson($url.'/remarks/'.$id)->assertUnprocessable();
    expect(json_decode(DB::table('lead_tasks')->where('id', $task->id)->value('visit_report'), true)['visitor_remarks'])->toHaveCount(1);
});

test('unassigned people and other companies cannot write visitor notes and questionnaire authorship is protected', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    extract(siteNotesVisit($fixture));
    $second = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $secondId = DB::table('memberships')->insertGetId(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant, 'user_id' => $second->id, 'role' => 'site_visitor', 'status' => 'active']);
    $this->signIntoPanel($second);
    $this->postJson($url.'/notes/remark', ['body' => 'Not assigned', 'request_key' => (string) Str::uuid()])->assertForbidden();
    $this->get($url.'?section=crm')->assertNotFound();
    $this->signIntoPanel($visitor);
    $questionnaire = $this->postJson($url.'/notes/questionnaire', ['questions' => 'Room width?', 'request_key' => (string) Str::uuid()])->assertOk()->json('id');
    DB::table('lead_tasks')->where('id', $task->id)->update(['assignee_id' => $secondId]);
    $this->signIntoPanel($second);
    $this->get($url.'?section=questionnaires')->assertOk()->assertSee('Room width?')->assertDontSee('Save answers');
    $this->postJson($url.'/notes/answers', ['questionnaire_id' => $questionnaire, 'revision' => 1, 'answers' => ['0' => 'Overwrite']])->assertForbidden();
    $this->postJson($url.'/notes/questionnaire', ['questions' => 'My survey question?', 'request_key' => (string) Str::uuid()])->assertOk();
    $this->signIntoPanel($visitor);
    $this->postJson($url.'/notes/remark', ['body' => 'Former visitor', 'request_key' => (string) Str::uuid()])->assertForbidden();
    $other = $this->entitlementFixture();
    $this->signIntoPanel($other['user']);
    $this->postJson($url.'/notes/remark', ['body' => 'Other tenant', 'request_key' => (string) Str::uuid()])->assertNotFound();
    $this->get($url.'?section=crm')->assertNotFound();
});
