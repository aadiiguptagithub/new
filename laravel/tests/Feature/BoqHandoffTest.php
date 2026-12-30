<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('BOQ handoff lists only the enquiries whose BOQ is on, and keeps their workspaces and saved versions', function () {
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    DB::table('leads')->where('id', $state['lead']->id)->where('tenant_id', $fixture['tenant']->id)
        ->update(['boq_transferred_at' => null]);
    app(TenantContext::class)->set($fixture['tenant']->id);
    app(LeadDirectory::class)->record(['name' => 'Ordinary CRM enquiry', 'source' => 'manual'], 'manual:'.Str::uuid(), $fixture['user']->id);
    app(TenantContext::class)->clear();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $base = 'http://app.atelier.test';
    $lead = $state['lead']->public_id;
    $ref = $state['lead']->url_reference ?? $lead;
    $queue = $base.'/boqs';
    $commercial = $base.'/leads/'.$ref.'/commercial';
    $transfer = $base.'/leads/'.$ref.'/boq-transfer';
    $leadBoqs = $base.'/boqs/leads/'.$ref;
    $workingBoq = $queue.'/'.$state['scope']['document'];

    $this->get($queue)->assertOk()->assertSee('No BOQ requests yet')->assertDontSee('Ordinary CRM enquiry');
    $this->get($commercial)->assertOk()->assertSee('data-boq-on="false"', false);
    // The old switch can no longer turn BOQ on: that is done on the BOQ card, after marking that the client said yes.
    $this->postJson($transfer, ['transferred' => 1])->assertStatus(422)->assertJsonValidationErrors('transferred');
    $this->get($queue)->assertOk()->assertSee('No BOQ requests yet');
    $this->post($base.'/leads/'.$ref.'/boq-request', ['confirmed_via' => 'call', 'remark' => 'Client confirmed on call', 'tab' => 'commercial'])
        ->assertRedirect($commercial);
    $this->get($commercial)->assertOk()->assertSee('data-boq-on="true"', false);
    $this->get($queue)->assertOk()->assertSee('BOQ enquiry')->assertDontSee('Ordinary CRM enquiry');
    $this->get($queue.'?search=unmatched')->assertOk()->assertSee('No matching enquiries');
    $this->get($base.'/context/projects')->assertOk()->assertSee('Transferred enquiries')->assertDontSee('Ordinary CRM enquiry');

    $version = $this->postJson($workingBoq.'/snapshot', [
        'request_key' => (string) Str::uuid(), 'revision' => 4, 'reason' => 'Original finish estimate',
    ])->assertOk()->json('version');
    $this->get($leadBoqs)->assertOk()->assertSee('Lead BOQ')->assertSee('View saved version')->assertSee($version);
    $this->get($workingBoq.'/versions/'.$version)->assertOk()->assertSee('Original finish estimate')->assertDontSee('Add BOQ item');
    // One lead has one working BOQ: an alternative is saved as a version, not as a second BOQ.
    $this->post($leadBoqs, ['name' => 'Alternative finishes', 'request_key' => (string) Str::uuid()])->assertConflict();
    expect(DB::table('boq_templates')->where('tenant_id', $fixture['tenant']->id)->where('kind', 'scope')->count())->toBe(1);
    $this->get($leadBoqs)->assertOk()->assertDontSee('Alternative finishes')->assertDontSee('Create BOQ')->assertSee('Lead BOQ')->assertSee($version);

    // A BOQ has been made, so the lead stays with the BOQ team: BOQ is not turned off, by the card or by the old switch.
    $this->postJson($base.'/leads/'.$ref.'/boq-request/cancel', ['reason' => 'Client put it on hold'])->assertStatus(422);
    $this->post($transfer, ['transferred' => 0])->assertStatus(409);
    $this->get($commercial)->assertOk()->assertSee('data-boq-on="true"', false)->assertSee('BOQ can no longer be turned off');
    $this->get($queue)->assertOk()->assertSee('BOQ enquiry');

    // An older lead whose BOQ was made and then taken off the list: its BOQ and versions stay readable, nothing new is made.
    DB::table('leads')->where('id', $state['lead']->id)->update(['boq_transferred_at' => null]);
    $this->get($queue)->assertOk()->assertDontSee('BOQ enquiry');
    $this->get($leadBoqs)->assertOk()->assertSee('Lead BOQ')->assertSee($version);
    $this->post($leadBoqs, ['name' => 'Hidden enquiry draft', 'request_key' => (string) Str::uuid()])->assertNotFound();
    $this->assertDatabaseMissing('boq_templates', ['name' => 'Hidden enquiry draft']);
});
