<?php

use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('client header hides empty project bar when unselected, scopes BOQ Builder by lead, and isolates company switching', function () {
    $fixture = $this->entitlementFixture();
    $other = Tenant::create(['name' => 'Second studio', 'slug' => 'context-'.strtolower((string) Str::ulid())]);
    DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $other->id, 'user_id' => $fixture['user']->id, 'status' => 'active', 'role' => 'viewer']);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);

    // Without an active lead BOQ or selected project, no empty "No client selected" bar is shown anywhere
    $response = $this->get('http://app.atelier.test/rate-catalogue')
        ->assertOk()
        ->assertDontSee('No client selected')
        ->assertDontSee('No project selected')
        ->assertSee('Switch company')
        ->assertDontSee('Switch workspace');

    $this->get('http://app.atelier.test/context/project')->assertOk()->assertSee('No client projects yet');
    $document = new DOMDocument;
    @$document->loadHTML($response->getContent());
    $xpath = new DOMXPath($document);
    expect($xpath->query('//*[@id="switch-project"]//form'))->toHaveCount(0);
    expect($xpath->query('//*[@id="switch-company"]//form'))->toHaveCount(1);

    // Clicking BOQ Builder without selecting a lead opens the transferred enquiries list (/boqs) instead of an arbitrary BOQ
    $state = BoqWorkspaceFixture::make($fixture);
    $this->get('http://app.atelier.test/boq-builder')->assertRedirect('http://app.atelier.test/boqs');
    $this->get('http://app.atelier.test/boqs')
        ->assertOk()
        ->assertSee('BOQ requests')
        ->assertDontSee('No client selected');

    // Without selecting a lead, Quotations shows the list of leads instead of mixed tenant quotations
    $this->get('http://app.atelier.test/quotations')
        ->assertOk()
        ->assertSee('Quotations by lead')
        ->assertDontSee('Select BOQ version');

    // Selecting a lead via /boqs/open-lead opens that lead's BOQ with the ACTIVE LEAD context bar + Convert to Quotation CTA
    $leadOpen = $this->post('http://app.atelier.test/boqs/open-lead', ['lead' => $state['lead']->public_id]);
    $leadOpen->assertRedirect();
    $this->followingRedirects()->get($leadOpen->headers->get('Location'))
        ->assertOk()
        ->assertSee('ACTIVE LEAD')
        ->assertSee('Convert to Quotation V1')
        ->assertSee('Switch lead &amp; BOQ', false);

    // 1-click prepare-quotation creates Quotation V1; once it is with the client, editing the BOQ does NOT supersede it until V2 is sent
    $boqUrl = 'http://app.atelier.test/boqs/'.$state['scope']['document'];
    $q1 = $this->postJson($boqUrl.'/prepare-quotation', ['revision' => 4, 'request_key' => (string) Str::uuid()])->assertOk()->json('quotation');
    expect((int) DB::table('boq_quotations')->where('public_id', $q1)->value('edition'))->toBe(1);
    $this->get('http://app.atelier.test/quotations/'.$q1)
        ->assertOk()
        ->assertSee('Revise quotation (Edit BOQ)')
        ->assertSee('revise_quote=');
    $this->postJson('http://app.atelier.test/quotations/'.$q1.'/mark-sent', ['request_key' => (string) Str::uuid(), 'channel' => 'manual'])->assertOk();
    $this->postJson($boqUrl.'/settings', ['revision' => 4, 'request_key' => (string) Str::uuid(), 'budget' => '5000', 'additional_charge' => '0', 'charge_tax_percent' => '0', 'charge_label' => 'Extra'])->assertOk();
    expect(DB::table('boq_quotations')->where('public_id', $q1)->value('status'))->toBe('sent');
    $this->get($boqUrl)
        ->assertOk()
        ->assertSee('is still active')
        ->assertSee('stays with the client until V2 is approved and sent.')
        ->assertSee('Prepare Quotation V2');
    $q2 = $this->postJson($boqUrl.'/prepare-quotation', ['revision' => 5, 'request_key' => (string) Str::uuid()])->assertOk()->json('quotation');
    expect((int) DB::table('boq_quotations')->where('public_id', $q2)->value('edition'))->toBe(2);
    // BUG-13: V1 stays active while V2 is still a draft, and becomes superseded only when V2 is sent
    expect(DB::table('boq_quotations')->where('public_id', $q1)->value('status'))->toBe('sent');
    $this->postJson('http://app.atelier.test/quotations/'.$q2.'/mark-sent', ['request_key' => (string) Str::uuid(), 'channel' => 'manual'])->assertOk();
    expect(DB::table('boq_quotations')->where('public_id', $q1)->value('status'))->toBe('superseded');

    // Clearing lead selection on /quotations?lead=none returns to the list of leads
    $this->get('http://app.atelier.test/quotations?lead=none')
        ->assertOk()
        ->assertSee('Quotations by lead');

    $this->withSession(['client_id' => 999, 'selected_client' => 'old-client', 'project_id' => 888, 'selected_project' => 'old-project', 'selected_lead_id' => 777]);
    $this->post('http://app.atelier.test/tenants/switch', ['tenant' => $other->public_id])->assertRedirect('/')
        ->assertSessionMissing('client_id')->assertSessionMissing('selected_client')->assertSessionMissing('project_id')->assertSessionMissing('selected_project')->assertSessionMissing('selected_lead_id');
});
