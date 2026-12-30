<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ConversionFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('a new enquiry from a converted client becomes its own lead linked to that client', function () {
    $fixture = $this->entitlementFixture();
    $state = ConversionFixture::make($fixture);
    $tenantId = $fixture['tenant']->id;
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $result = $this->postJson('http://app.atelier.test/api/v1/quotations/'.$state['quote'].'/conversion', $state['input'])->assertCreated()->json();
    $clientId = (int) DB::table('clients')->where('public_id', $result['client'])->value('id');

    // The converted lead is closed as won, never as lost.
    $converted = DB::table('leads')->where('id', $state['lead']->id)->first();
    $status = DB::table('lead_statuses')->where('id', $converted->status_id)->first();
    expect($status->stage)->toBe('closed')->and(strtolower($status->name))->toContain('won');

    // The same phone enquires again: a fresh lead, linked to the client, and the old lead is left alone.
    app(TenantContext::class)->set($tenantId);
    $repeat = app(LeadDirectory::class)->record(
        ['name' => 'BOQ enquiry', 'source' => 'manual', 'phone' => $converted->phone, 'requirements' => 'Second home'],
        'manual:'.Str::uuid(), $fixture['user']->id, deduplicate: true,
    );
    app(TenantContext::class)->clear();
    $this->resumeWorkspaceRequests();
    expect((int) $repeat->id)->not->toBe((int) $converted->id)
        ->and((int) DB::table('leads')->where('id', $repeat->id)->value('client_id'))->toBe($clientId)
        ->and(DB::table('leads')->where('id', $converted->id)->value('status_id'))->toBe($converted->status_id)
        ->and((int) DB::table('leads')->where('id', $converted->id)->value('submission_count'))->toBe((int) $converted->submission_count)
        ->and(DB::table('lead_activity')->where('lead_id', $repeat->id)->where('kind', 'lead.returning_client')->exists())->toBeTrue();

    // A further submission merges into the open repeat lead, not into the converted one.
    app(TenantContext::class)->set($tenantId);
    $again = app(LeadDirectory::class)->record(
        ['name' => 'BOQ enquiry', 'source' => 'manual', 'phone' => $converted->phone],
        'manual:'.Str::uuid(), $fixture['user']->id, deduplicate: true,
    );
    app(TenantContext::class)->clear();
    $this->resumeWorkspaceRequests();
    expect((int) $again->id)->toBe((int) $repeat->id);

    // "New enquiry" on the client opens that existing open enquiry instead of adding another.
    $this->postJson('http://app.atelier.test/clients/'.$result['client'].'/enquiries', ['request_key' => (string) Str::uuid()])
        ->assertOk()->assertJsonPath('data.id', $repeat->public_id)->assertJsonPath('data.created', false);
    expect(DB::table('leads')->where('tenant_id', $tenantId)->count())->toBe(2);

    $this->followingRedirects()->get('http://app.atelier.test/leads/'.$repeat->public_id)->assertOk()->assertSee('Repeat client');
});

test('converting an enquiry that already belongs to a client adds a project under that client', function () {
    $fixture = $this->entitlementFixture();
    $state = ConversionFixture::make($fixture);
    $tenantId = $fixture['tenant']->id;
    $clientId = DB::table('clients')->insertGetId([
        'tenant_id' => $tenantId, 'public_id' => (string) Str::ulid(), 'name' => 'Existing client',
        'phone' => '+910000000005', 'created_by' => $fixture['user']->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('leads')->where('id', $state['lead']->id)->update(['client_id' => $clientId]);

    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $result = $this->postJson('http://app.atelier.test/api/v1/quotations/'.$state['quote'].'/conversion', $state['input'])->assertCreated()->json();

    expect(DB::table('clients')->where('tenant_id', $tenantId)->count())->toBe(1)
        ->and((int) DB::table('projects')->where('public_id', $result['project'])->value('client_id'))->toBe($clientId);

    // With nothing open for this client, "New enquiry" starts a fresh linked lead.
    $created = $this->postJson('http://app.atelier.test/clients/'.$result['client'].'/enquiries', ['request_key' => (string) Str::uuid()])
        ->assertCreated()->assertJsonPath('data.created', true)->json('data.id');
    expect((int) DB::table('leads')->where('public_id', $created)->value('client_id'))->toBe($clientId);
});
