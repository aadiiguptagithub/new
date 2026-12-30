<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Tenancy\TenantContext;
use App\Support\FriendlyUrl;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\ConversionFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PlanCatalogue;

uses(DatabaseTransactions::class, EntitlementFixture::class, PlanCatalogue::class);

const APP_URL = 'http://app.atelier.test';

/** @param array<string, mixed> $fixture */
function leadNamed(array $fixture, string $name): object
{
    app(TenantContext::class)->set($fixture['tenant']->id);
    try {
        return app(LeadDirectory::class)->record(['name' => $name, 'source' => 'manual'], 'manual:'.Str::uuid(), $fixture['user']->id);
    } finally {
        app(TenantContext::class)->clear();
    }
}

test('leads open under their name and every older link still works', function () {
    $fixture = $this->entitlementFixture();
    $first = leadNamed($fixture, 'Sonal Mehta');
    $second = leadNamed($fixture, 'Sonal  Mehta');
    $third = leadNamed($fixture, 'Sonal Mehta');
    $named = leadNamed($fixture, 'Create');
    $symbols = leadNamed($fixture, '+++');
    expect([$first->url_reference, $second->url_reference, $third->url_reference])->toBe(['sonal-mehta', 'sonal-mehta-2', 'sonal-mehta-3'])
        // "/leads/create" is the form for a new lead.
        ->and($named->url_reference)->toBe('create-2')
        ->and($symbols->url_reference)->toBe('record-2');

    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $phoneless = DB::table('leads')->where('id', $second->id)->first();
    foreach (['sonal-mehta-2', FriendlyUrl::id($second->public_id, 'Sonal Mehta'), FriendlyUrl::id($second->public_id, 'Any old name'), $second->public_id] as $address) {
        $this->followingRedirects()->get(APP_URL.'/leads/'.$address)->assertOk()->assertSee('/leads/sonal-mehta-2', false);
    }
    $this->get(APP_URL.'/leads/sonal-mehta-9')->assertNotFound();
    $this->get(APP_URL.'/leads/create')->assertOk();

    // A new name keeps the address, so links sent earlier stay good.
    app(TenantContext::class)->set($fixture['tenant']->id);
    app(LeadDirectory::class)->updateProfile($phoneless, ['name' => 'Sonal Mehra']);
    app(TenantContext::class)->clear();
    expect(DB::table('leads')->where('id', $second->id)->value('url_reference'))->toBe('sonal-mehta-2');
});

test('an address opens the record of the signed-in studio only', function () {
    $mine = $this->entitlementFixture();
    $other = $this->entitlementFixture();
    leadNamed($other, 'Foreign Client');
    $own = leadNamed($mine, 'Shared Name');
    $theirs = leadNamed($other, 'Shared Name');
    // Both studios have a "shared-name"; numbering starts again in each of them.
    expect([$own->url_reference, $theirs->url_reference])->toBe(['shared-name', 'shared-name']);

    $this->withCredentials();
    $this->signIntoPanel($mine['user']);
    $this->get(APP_URL.'/leads/foreign-client')->assertNotFound();
    $this->get(APP_URL.'/leads/'.FriendlyUrl::id($theirs->public_id, 'Shared Name'))->assertNotFound();
    $this->get(APP_URL.'/leads/'.$theirs->public_id)->assertNotFound();
    $this->get(APP_URL.'/leads/shared-name')->assertOk();
});

test('BOQs, quotations, clients and projects open under readable addresses', function () {
    $fixture = $this->entitlementFixture();
    $state = ConversionFixture::make($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $scope = DB::table('boq_templates')->where('public_id', $state['scope']['document'])->first();
    $quote = DB::table('boq_quotations')->where('public_id', $state['quote'])->first();
    expect($scope->url_reference)->toBe('boq-enquiry-lead-boq')->and($quote->number)->toMatch('/\AQ-\d{4}-\d{6}\z/');
    $number = strtolower($quote->number);

    foreach (['boq-enquiry-lead-boq', FriendlyUrl::id($scope->public_id, 'BOQ enquiry', 'Lead BOQ'), $scope->public_id] as $address) {
        $this->get(APP_URL.'/boqs/'.$address)->assertOk()->assertSee('/boqs/boq-enquiry-lead-boq', false);
    }
    foreach ([$number, FriendlyUrl::id($quote->public_id, $quote->number, 'BOQ enquiry'), $quote->public_id] as $address) {
        $this->get(APP_URL.'/quotations/'.$address)->assertOk()->assertSee($quote->number)->assertSee('/quotations/'.$number, false);
    }
    $this->get(APP_URL.'/quotations/q-2001-000001')->assertNotFound();
    // A lead's BOQs live in the BOQ module; the old address under the lead page moves there for good.
    $this->get(APP_URL.'/boqs/leads/boq-enquiry')->assertOk()->assertSee('/boqs/boq-enquiry-lead-boq', false);
    $this->get(APP_URL.'/leads/boq-enquiry/boqs')->assertRedirect(APP_URL.'/boqs/leads/boq-enquiry')->assertStatus(301);

    $this->post(APP_URL.'/quotations/'.$number.'/convert-to-project', $state['input'])->assertRedirect();
    $client = DB::table('clients')->where('tenant_id', $fixture['tenant']->id)->first();
    $project = DB::table('projects')->where('tenant_id', $fixture['tenant']->id)->first();
    expect($client->url_reference)->toBe('boq-enquiry')->and($project->url_reference)->toBe('boq-enquiry-confirmed-interior-project');
    foreach (['/clients/boq-enquiry', '/clients/'.$client->public_id, '/projects/boq-enquiry-confirmed-interior-project', '/projects/'.FriendlyUrl::id($project->public_id, 'Old name')] as $path) {
        $this->get(APP_URL.$path)->assertOk()->assertSee('Confirmed interior project');
    }
});

test('companies, plans and support chats open under readable addresses in SaaS Admin', function () {
    $fixture = $this->entitlementFixture();
    DB::table('tenants')->where('id', $fixture['tenant']->id)->update(['name' => 'Lotus Interiors']);
    expect(FriendlyUrl::claim('tenants', $fixture['tenant']->id, 'Lotus Interiors'))->toBe('lotus-interiors');

    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $this->post(APP_URL.'/support/tickets', ['subject' => 'Lotus invoice question', 'body' => 'Please check.', 'request_key' => (string) Str::uuid()])
        ->assertRedirect(APP_URL.'/support/tickets/lotus-invoice-question');
    $this->get(APP_URL.'/support/tickets/lotus-invoice-question')->assertOk()->assertSee('Please check.');
    $ticket = DB::table('support_tickets')->where('tenant_id', $fixture['tenant']->id)->first();

    $this->planActor();
    $admin = 'http://admin.atelier.test';
    foreach (['lotus-interiors', FriendlyUrl::id($fixture['tenant']->public_id, 'Lotus'), $fixture['tenant']->public_id] as $address) {
        $this->get($admin.'/companies/'.$address)->assertOk()->assertSee('Lotus Interiors');
    }
    foreach (['lotus-invoice-question', $ticket->public_id] as $address) {
        $this->get($admin.'/tickets/'.$address)->assertOk()->assertSee('Please check.');
    }
    $plan = DB::table('plans')->where('status', 'published')->first();
    if ($plan !== null) {
        $this->get($admin.'/plans/'.$plan->code)->assertOk()->assertSee($plan->code);
    }
    $this->get($admin.'/companies/no-such-company')->assertNotFound();
});

test('links that open without signing in keep their long unguessable part', function () {
    $delivery = (string) Str::ulid();
    expect(FriendlyUrl::id($delivery, 'Q-2026-000001', 'Sonal Mehta'))->toBe('q-2026-000001-sonal-mehta-'.strtolower(substr($delivery, -12)))
        ->and(fn () => FriendlyUrl::where(DB::table('boq_quotation_deliveries'), 'q-2026-000001-sonal-mehta'))->toThrow(NotFoundHttpException::class)
        ->and(fn () => FriendlyUrl::where(DB::table('lead_questionnaire_shares'), 'sonal-mehta'))->toThrow(NotFoundHttpException::class);
});
