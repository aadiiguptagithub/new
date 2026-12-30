<?php

// The important faults of the test of 29 December 2026: an enquiry that comes in after the studio's plan has ended is
// saved, whichever way it comes. Only a company or subscription on hold refuses it. Working on it needs a plan.

use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Integrations\IntegrationCredentialVault;
use App\Domain\Integrations\IntegrationPlan;
use App\Domain\Tenancy\TenantContext;
use App\Support\QueuePump;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\FakeMeta;
use Tests\Support\PlanStates;
use Tests\Support\WhatsAppFixture;

uses(DatabaseTransactions::class, PlanStates::class, WhatsAppFixture::class);

const ENDED_APP = 'http://app.atelier.test';
const ENDED_FORMS = 'http://forms.atelier.test';

/** Every way an enquiry comes in, each returning the answer the visitor or the other service gets. */
function endedChannels(): array
{
    return [
        'the form on the website' => fn (object $test) => $test->postJson(ENDED_FORMS.'/widget/'.$test->form->public_id, ['name' => 'Late Visitor', 'phone' => '+919812300001', 'consent' => '1',
            'request_key' => (string) Str::uuid(), 'answers' => ['field_1' => '3BHK in Pune']]),
        'Google Ads' => fn (object $test) => $test->postJson(ENDED_FORMS.'/webhooks/lead-intake/google-ads/'.endedConnector($test, 'google_ads')->public_id, ['lead_id' => 'G-1', 'form_id' => '200000000001', 'google_key' => 'gkey_secret_shared_777',
            'is_test' => false, 'user_column_data' => [['column_id' => 'FULL_NAME', 'string_value' => 'Late Visitor'], ['column_id' => 'PHONE_NUMBER', 'string_value' => '+919812300001']]]),
    ];
}

/** Connects a source through the studio's own screen, while the plan is still running. */
function endedConnector(object $test, string $provider): object
{
    return $test->connectors[$provider];
}

function endedLeads(object $test): array
{
    return DB::table('leads')->where('tenant_id', $test->tenant)->orderBy('id')->pluck('name')->all();
}

beforeEach(function () {
    $this->withCredentials();
    $this->withoutMiddleware(ThrottleRequests::class);
    Http::preventStrayRequests();
    $company = $this->company = $this->whatsAppCompany();
    DB::table('plan_versions')->where('id', $company['plan']->latest_version_id)->update(['meta_integration' => true, 'google_integration' => true]);
    $this->owner = $company['user'];
    $this->tenant = (int) $company['tenant']->id;
    app(TenantContext::class)->set($this->tenant);
    $this->form = app(LeadForms::class)->publish(['kind' => 'lead', 'title' => 'Website Enquiry', 'fields' => app(LeadFormSchema::class)->fields('Project scope | textarea | required'), 'origins' => [], 'theme' => 'light']);
    app(TenantContext::class)->clear();
    $this->signIntoPanel($this->owner);
    $this->get(ENDED_APP.'/integrations/google_ads')->assertOk();
    $this->post(ENDED_APP.'/integrations/google_ads/save', ['customer_id' => '123-456-7890', 'form_id' => '200000000001', 'google_key' => 'gkey_secret_shared_777'])->assertSessionHasNoErrors();
    $this->connectors = DB::table('integration_connections')->where('tenant_id', $this->tenant)->get()->keyBy('provider')->all();
});

afterEach(fn () => app(TenantContext::class)->clear());

it('saves a form enquiry in every state of the plan but on hold', function (string $state, bool $saved) {
    $this->planState($this->tenant, $state);
    $page = $this->get(ENDED_FORMS.'/widget/'.$this->form->public_id);
    $saved ? $page->assertOk()->assertSee('Website Enquiry') : $page->assertNotFound();
    $answer = endedChannels()['the form on the website']($this);
    $saved ? $answer->assertCreated() : $answer->assertNotFound();
    expect(endedLeads($this))->toBe($saved ? ['Late Visitor'] : []);
})->with([['trial', true], ['trial over', true], ['trial over long ago', true], ['paid', true], ['paid, extra days', true], ['extra days', true], ['paid, over', true], ['over long ago', true], ['on hold', false]]);

it('saves a Google lead after the plan has ended', function (string $state, bool $saved) {
    $this->planState($this->tenant, $state);
    $answer = endedChannels()['Google Ads']($this);
    $saved ? $answer->assertOk()->assertJsonPath('status', 'processed') : $answer->assertNotFound();
    expect(endedLeads($this))->toBe($saved ? ['Late Visitor'] : []);
})->with([['paid', true], ['trial over', true], ['paid, over', true], ['over long ago', true], ['on hold', false]]);

it('saves what the website sends after the plan has ended', function (string $state, bool $saved) {
    $this->post(ENDED_APP.'/integrations/website/sites', ['origin' => 'https://studio.example', 'name' => 'Studio website'])->assertSessionHasNoErrors();
    $site = DB::table('integration_connections')->where('tenant_id', $this->tenant)->where('provider', 'website')->sole();
    $key = app(IntegrationCredentialVault::class)->decrypt($site->credentials_encrypted)['webhook_secret'];
    $this->planState($this->tenant, $state);
    $script = $this->get(ENDED_FORMS.'/capture/'.$site->site_key.'/forms.js');
    $form = $this->withHeaders(['Origin' => 'https://studio.example'])->postJson(ENDED_FORMS.'/lead-capture/'.$site->site_key, ['request_key' => 'site-form-1', 'form_id' => 'enquiry',
        'page_url' => 'https://studio.example/contact', 'fields' => ['name' => 'Form Visitor', 'phone' => '+919812300009']]);
    $saved ? $form->assertOk()->assertJsonPath('status', 'processed') : $form->assertNotFound();
    $answer = $this->withHeaders(['X-Atelier-Webhook-Key' => $key])->postJson(ENDED_FORMS.'/webhooks/lead-intake/website/'.$site->public_id, ['submission_id' => 'W-1', 'form_id' => 'contact',
        'fields' => ['name' => 'Late Visitor', 'phone' => '+919812300001', 'message' => '3BHK']]);
    $saved ? $script->assertOk() : $script->assertNotFound();
    $saved ? $answer->assertOk()->assertJsonPath('status', 'processed') : $answer->assertNotFound();
    expect(endedLeads($this))->toBe($saved ? ['Form Visitor', 'Late Visitor'] : []);
})->with([['paid', true], ['trial over', true], ['paid, over', true], ['over long ago', true], ['on hold', false]]);

it('fetches the lead Meta tells about after the plan has ended', function (string $state, bool $saved) {
    $meta = (new FakeMeta)->form('101');
    $connection = $meta->connect($this->tenant, secrets: ['app_secret' => 'meta_app_secret_000000']);
    $this->planState($this->tenant, $state);
    $lead = $meta->lead('101', 'Late Visitor');
    $body = json_encode(['object' => 'page', 'entry' => [['id' => '500', 'changes' => [['field' => 'leadgen', 'value' => ['leadgen_id' => $lead, 'page_id' => '500', 'form_id' => '101']]]]]], JSON_THROW_ON_ERROR);
    $answer = $this->call('POST', ENDED_FORMS.'/webhooks/lead-intake/meta/'.$connection->public_id, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta_app_secret_000000')], $body);
    $saved ? $answer->assertOk()->assertJsonPath('queued', 1) : $answer->assertNotFound();
    QueuePump::run('integrations', 30);
    expect(endedLeads($this))->toBe($saved ? ['Late Visitor'] : []);
})->with([['paid', true], ['trial over', true], ['paid, over', true], ['over long ago', true], ['on hold', false]]);

it('makes a lead of a new WhatsApp customer after the plan has ended', function (string $state, bool $saved) {
    $channel = $this->whatsAppChannel($this->company, ['lead_mode' => 'auto']);
    $this->planState($this->tenant, $state);
    $this->customerWrites($channel, name: 'Late Visitor')->assertOk();
    expect(endedLeads($this))->toBe($saved ? ['Late Visitor'] : [])
        ->and(DB::table('whatsapp_messages')->where('tenant_id', $this->tenant)->count())->toBe(1);
})->with([['paid', true], ['trial over', true], ['paid, over', true], ['on hold', false]]);

it('keeps refusing the visitors of a closed company', function () {
    DB::table('tenants')->where('id', $this->tenant)->update(['status' => 'suspended']);
    foreach (['the form on the website', 'Google Ads'] as $way) {
        endedChannels()[$way]($this)->assertNotFound();
    }
    expect(endedLeads($this))->toBe([]);
});

it('tells the owner how many leads are waiting, and lets nobody work on them until there is a plan', function (string $state) {
    $free = $this->planOnSale('Free Starter', 0);
    $this->sellOnly($free, $this->company['plan']);
    $this->planState($this->tenant, $state);
    $this->signIntoPanel($this->owner);
    $this->get(ENDED_APP.'/leads')->assertOk()->assertSee('plan of this studio has ended')->assertDontSee('saved since');
    endedChannels()['the form on the website']($this)->assertCreated();
    $this->signIntoPanel($this->owner);
    $this->get(ENDED_APP.'/leads')->assertOk()->assertSee('1 new lead was saved since')->assertSee('waits in Leads');
    endedChannels()['Google Ads']($this)->assertOk();
    $this->postJson(ENDED_FORMS.'/widget/'.$this->form->public_id, ['name' => 'Second Visitor', 'phone' => '+919812300002', 'consent' => '1', 'request_key' => (string) Str::uuid(), 'answers' => ['field_1' => 'Office']])->assertCreated();
    $this->signIntoPanel($this->owner);
    $this->get(ENDED_APP.'/leads')->assertOk()->assertSee('2 new leads were saved since')->assertSee('Second Visitor');

    // The sales team is asked to talk to the owner and is not told numbers it cannot act on.
    $sales = $this->teamMember($this->tenant, 'sales');
    $this->signIntoPanel($sales->user);
    $this->get(ENDED_APP.'/leads')->assertOk()->assertSee('ask the studio owner to renew it')->assertDontSee('saved since');

    $lead = DB::table('leads')->where('tenant_id', $this->tenant)->orderBy('id')->first();
    $call = fn () => $this->postJson(ENDED_APP.'/api/v1/leads/'.$lead->public_id.'/call-outcome', ['outcome' => 'connected', 'questionnaire' => 'brief', 'request_key' => (string) Str::uuid()]);
    $this->signIntoPanel($this->owner);
    $call()->assertForbidden();
    $this->post(ENDED_APP.'/billing/switch-to-free')->assertSessionHasNoErrors()->assertRedirect();
    expect(IntegrationPlan::lapsed($this->tenant))->toBeFalse();
    $this->get(ENDED_APP.'/leads')->assertOk()->assertDontSee('saved since')->assertSee('Late Visitor');
    $call()->assertOk();
})->with(['trial over', 'paid, over', 'over long ago']);
