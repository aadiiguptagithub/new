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
use Illuminate\Validation\ValidationException;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('questionnaire usage marks filter Lead and Site Visit pickers and enforce selection server side', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $tenant = (int) $fixture['tenant']->id;
    app(TenantContext::class)->set($tenant);
    $visitor = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $member = (string) Str::ulid();
    DB::table('memberships')->insert(['public_id' => $member, 'tenant_id' => $tenant, 'user_id' => $visitor->id, 'role' => 'site_visitor', 'status' => 'active']);
    $lead = app(LeadDirectory::class)->record(['name' => 'Typed template client', 'phone' => '+919876501239', 'source' => 'manual'], (string) Str::uuid(), null);
    $task = app(LeadWork::class)->schedule($lead->public_id, ['kind' => 'site_visit', 'starts_at' => now()->addDay()->toDateTimeString(), 'assignee' => $member, 'location' => 'Interior site', 'request_key' => (string) Str::uuid()], $fixture['user']->id);
    $fields = app(LeadFormSchema::class)->fields("Area | number | required\nFinish | select | required | Laminate|Acrylic");
    $base = ['kind' => 'questionnaire', 'fields' => $fields];
    $leadOnly = app(LeadForms::class)->publish($base + ['title' => 'Lead only survey']);
    $siteOnly = app(LeadForms::class)->publish($base + ['title' => 'Site only survey', 'questionnaire_for_leads' => false, 'questionnaire_for_site_visits' => true]);
    $both = app(LeadForms::class)->publish($base + ['title' => 'Shared survey', 'questionnaire_for_leads' => true, 'questionnaire_for_site_visits' => true]);
    $archived = app(LeadForms::class)->publish($base + ['title' => 'Archived site survey', 'questionnaire_for_leads' => false, 'questionnaire_for_site_visits' => true]);
    app(LeadForms::class)->setArchived($archived->public_id, true);
    $this->signIntoPanel($fixture['user']);
    $response = $this->get('http://app.atelier.test/call-questionnaires?usage=site_visit')->assertOk()->assertSee('Questionnaire type');
    expect($response->viewData('forms')->getCollection()->pluck('public_id')->all())->toEqualCanonicalizing([$siteOnly->public_id, $both->public_id]);
    $leadResponse = $this->get('http://app.atelier.test/call-questionnaires?usage=lead')->assertOk();
    expect($leadResponse->viewData('forms')->getCollection()->pluck('public_id')->all())->toEqualCanonicalizing([$leadOnly->public_id, $both->public_id]);
    $this->postJson('http://app.atelier.test/leads/'.$lead->public_id.'/questionnaires', ['form' => $siteOnly->public_id])->assertNotFound();
    $this->signIntoPanel($visitor);
    $url = 'http://app.atelier.test/site-visits/'.$lead->public_id.'/'.$task->public_id;
    $library = $this->get($url.'?section=questionnaires')->assertOk()->assertSee('Existing Site Visit templates');
    expect($library->viewData('siteVisitTemplates')->getCollection()->pluck('public_id')->all())->toEqualCanonicalizing([$siteOnly->public_id, $both->public_id]);
    foreach ([$leadOnly->public_id, $archived->public_id] as $forbidden) {
        $this->postJson($url.'/notes/template', ['template' => $forbidden, 'request_key' => (string) Str::uuid()])->assertNotFound();
    }
    $id = $this->postJson($url.'/notes/template', ['template' => $siteOnly->public_id, 'request_key' => (string) Str::uuid()])->assertOk()->json('id');
    $this->postJson($url.'/notes/answers', ['questionnaire_id' => $id, 'revision' => 1, 'answers' => []])->assertOk();
    $this->postJson($url.'/notes/answers', ['questionnaire_id' => $id, 'revision' => 2, 'answers' => ['0' => '4500', '1' => 'Laminate']])->assertOk();
    $this->postJson($url.'/notes/answers', ['questionnaire_id' => $id, 'revision' => 3, 'answers' => ['1' => 'Unknown finish']])->assertUnprocessable();
    $this->postJson($url.'/notes/answers', ['questionnaire_id' => $id, 'revision' => 3, 'answers' => ['0' => 'Invalid area']])->assertUnprocessable();
    $custom = ['title' => 'Visitor reusable survey', 'questions' => 'Wall width?', 'save_as_template' => true, 'request_key' => (string) Str::uuid()];
    $this->postJson($url.'/notes/questionnaire', $custom)->assertOk();
    $this->postJson($url.'/notes/questionnaire', $custom)->assertOk();
    $created = DB::table('lead_forms as f')->join('lead_form_versions as v', 'v.form_id', '=', 'f.id')->where('f.tenant_id', $tenant)->where('v.title', 'Visitor reusable survey')->get(['f.questionnaire_for_leads', 'f.questionnaire_for_site_visits']);
    expect($created)->toHaveCount(1)->and((bool) $created[0]->questionnaire_for_leads)->toBeFalse()->and((bool) $created[0]->questionnaire_for_site_visits)->toBeTrue();
    $this->get($url.'?section=questionnaires')->assertOk()->assertSee('Visitor reusable survey')->assertSee('name="answers[1]"', false);
});

test('questionnaire usage cannot be empty and remains unchanged on legacy republish', function () {
    $fixture = $this->entitlementFixture();
    app(TenantContext::class)->set((int) $fixture['tenant']->id);
    $definition = ['kind' => 'questionnaire', 'title' => 'Typed survey', 'fields' => app(LeadFormSchema::class)->fields('Room width | text')];
    expect(fn () => app(LeadForms::class)->publish($definition + ['questionnaire_for_leads' => false, 'questionnaire_for_site_visits' => false]))->toThrow(ValidationException::class);
    $form = app(LeadForms::class)->publish($definition + ['questionnaire_for_leads' => false, 'questionnaire_for_site_visits' => true]);
    $updated = app(LeadForms::class)->publish($definition, $form->public_id, 1);
    expect((bool) $updated->questionnaire_for_site_visits)->toBeTrue()->and((bool) $updated->questionnaire_for_leads)->toBeFalse();
});
