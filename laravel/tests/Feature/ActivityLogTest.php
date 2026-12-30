<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('the CRM timeline filters events, protects workspace boundaries and exports only permitted activity', function () {
    $tenant = $this->entitlementFixture();
    $other = $this->entitlementFixture();
    $sales = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $salesId = DB::table('memberships')->insertGetId([
        'public_id' => (string) Str::ulid(), 'tenant_id' => $tenant['tenant']->id, 'user_id' => $sales->id, 'role' => 'sales', 'status' => 'active',
    ]);
    $context = app(TenantContext::class);
    $leads = app(LeadDirectory::class);
    $context->set($other['tenant']->id);
    $leads->record(['name' => 'Foreign timeline', 'source' => 'manual'], (string) Str::uuid(), $other['user']->id);
    $context->set($tenant['tenant']->id);
    $lead = $leads->record(['name' => 'Timeline apartment', 'source' => 'manual', 'assignee_id' => $salesId], (string) Str::uuid(), $sales->id);
    $leads->note($lead->public_id, $sales->id, 'lead.call', 'Callback noted', ['outcome' => 'connected'], (string) Str::uuid());
    $leads->note($lead->public_id, $tenant['user']->id, 'lead.conversation', 'Owner-only discussion', ['channel' => 'whatsapp'], (string) Str::uuid());
    $context->clear();

    $this->withCredentials();
    $this->signIntoPanel($tenant['user']);
    $url = 'http://app.atelier.test/activity-log';
    $this->get($url.'?view=timeline')->assertOk()->assertSee('crm-activity-day', false)
        ->assertSee('Callback noted')->assertSee('Owner-only discussion')->assertDontSee('Foreign timeline')
        ->assertViewHas('counts', fn ($counts) => $counts['calls'] === 1 && $counts['messaging'] === 1);
    $this->get($url.'?entity=lead&category=calls&search=timeline&per_page=10')->assertOk()
        ->assertSee('Callback noted')->assertDontSee('Owner-only discussion');
    $this->get($url.'?role=sales&window=today')->assertOk()->assertSee('Callback noted')->assertDontSee('Owner-only discussion');
    $csv = $this->get($url.'?export=csv&export_scope=complete&category=calls')->assertDownload('crm-activity-complete.csv')->streamedContent();
    expect($csv)->toContain('Callback noted')->toContain('Owner-only discussion')->not->toContain('Foreign timeline');

    $this->get($url.'?scope=mine&view=timeline')->assertOk()->assertSee('All activity')->assertSee('My activity')
        ->assertSee('Owner-only discussion')->assertDontSee('Callback noted')->assertViewHas('team', false);
    $personal = $this->get($url.'?scope=mine&export=csv&export_scope=complete')->assertOk()->streamedContent();
    expect($personal)->toContain('Owner-only discussion')->not->toContain('Callback noted');

    $this->signIntoPanel($sales);
    $this->get($url.'?user=system')->assertOk()->assertSee('Callback noted')->assertDontSee('Owner-only discussion');
    $this->get($url.'?export=csv&export_scope=complete')->assertForbidden();

    // Managers can see every lead in the directory, but only their own audit records.
    DB::table('memberships')->where('id', $salesId)->update(['role' => 'manager']);
    $this->get($url.'?scope=team&role=owner')->assertOk()->assertViewHas('teamAllowed', false)
        ->assertSee('Callback noted')->assertDontSee('Owner-only discussion')->assertDontSee('All activity');
    $personal = $this->get($url.'?scope=team&export=csv&export_scope=complete')->assertOk()->streamedContent();
    expect($personal)->toContain('Callback noted')->not->toContain('Owner-only discussion');
});
