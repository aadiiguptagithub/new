<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\AnalyticsDemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ConversionFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('workspace analytics and exports enforce the same tenant and personal scope', function () {
    $studio = $this->entitlementFixture();
    $other = $this->entitlementFixture();
    $rep = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $repPublic = (string) Str::ulid();
    DB::table('memberships')->insert([
        'public_id' => $repPublic, 'tenant_id' => $studio['tenant']->id,
        'user_id' => $rep->id, 'role' => 'sales', 'status' => 'active',
    ]);
    $context = app(TenantContext::class);
    $leads = app(LeadDirectory::class);
    foreach ([$studio, $other] as $fixture) {
        $context->set($fixture['tenant']->id);
        $member = DB::table('memberships')->where('tenant_id', $fixture['tenant']->id)->where('user_id', $fixture['user']->id)->firstOrFail();
        $leads->record(['name' => 'Owner sample', 'source' => 'manual', 'assignee_id' => $member->id], (string) Str::uuid(), $fixture['user']->id);
        if ($fixture === $studio) {
            $repId = DB::table('memberships')->where('public_id', $repPublic)->value('id');
            $lead = $leads->record(['name' => 'Sales sample', 'source' => 'meta', 'assignee_id' => $repId], (string) Str::uuid(), $rep->id);
            $leads->note($lead->public_id, $rep->id, 'lead.call', null, ['outcome' => 'connected'], (string) Str::uuid());
        }
    }
    $context->clear();
    $this->withCredentials();
    $this->signIntoPanel($studio['user']);
    $url = 'http://app.atelier.test/reports';
    $this->get($url.'?period=all')->assertOk()->assertSee('Reports &amp; Analytics', false)
        ->assertViewHas('totals', fn ($totals) => (int) $totals->total === 2)
        ->assertViewHas('callTotals', fn ($totals) => (int) $totals->connected === 1)
        ->assertSee('Quoted pipeline value')->assertSee('Pipeline exits and idle leads')->assertSee('Live queue total');
    $this->get($url.'?period=all&rule_field=name&rule_value=Sales%20sample')->assertOk()
        ->assertViewHas('totals', fn ($totals) => (int) $totals->total === 1);
    $matrix = $this->get($url.'?period=all&measure=won&export=csv&section=matrix')->assertOk()->streamedContent();
    expect($matrix)->toContain('won')->not->toContain('Call outcome');
    $this->get($url.'?scope=mine&period=all')->assertOk()->assertViewHas('totals', fn ($totals) => (int) $totals->total === 1);
    $this->get($url.'?source=meta&period=all&view=team')->assertOk()->assertViewHas('totals', fn ($totals) => (int) $totals->total === 1);
    $this->get($url.'?export=xlsx&period=all')->assertOk()->assertDownload('workspace-analytics.xlsx');
    $this->get($url.'?period=all&dimension=city&columns=source')->assertOk()->assertSee('Matrix dimensions');
    $this->post($url.'/default', ['period' => 'all', 'source' => 'meta'])->assertRedirect();
    $this->get($url)->assertOk()->assertViewHas('totals', fn ($totals) => (int) $totals->total === 1);

    $filtered = $this->get($url.'?period=all&source=meta&section=users&export=csv&export_scope=filtered')
        ->assertDownload('workspace-analytics.csv')->streamedContent();
    expect($filtered)->toContain($rep->name)->not->toContain($studio['user']->name);
    $userSearch = $url.'?period=all&person_search='.urlencode($rep->name);
    $this->get($userSearch)->assertOk()->assertViewHas('users', fn ($users) => $users->pluck('name')->all() === [$rep->name]);
    $searchedExport = $this->get($userSearch.'&section=users&export=csv&export_scope=filtered')->assertOk()->streamedContent();
    expect($searchedExport)->toContain($rep->name)->not->toContain($studio['user']->name);
    $complete = $this->get($url.'?period=yesterday&source=meta&section=users&export=csv&export_scope=complete')
        ->assertDownload('workspace-analytics-complete.csv')->streamedContent();
    expect($complete)->toContain($studio['user']->name)->toContain($rep->name)->not->toContain($other['user']->name);
    $mine = $this->get($url.'?scope=mine&source=meta&section=users&export=csv&export_scope=complete')
        ->assertDownload('workspace-analytics-complete.csv')->streamedContent();
    expect($mine)->toContain($studio['user']->name)->not->toContain($rep->name);

    $this->signIntoPanel($rep);
    $completeSales = $this->get($url.'?scope=team&export=csv&export_scope=complete')
        ->assertDownload('workspace-analytics-complete.csv')->streamedContent();
    expect($completeSales)->toContain($rep->name)->not->toContain($studio['user']->name)->not->toContain($other['user']->name);
    $result = $this->get($url.'?scope=team&period=all&view=team')->assertOk()
        ->assertViewHas('team', false)->assertViewHas('staff', fn ($staff) => $staff->isEmpty())
        ->assertViewHas('totals', fn ($totals) => (int) $totals->total === 1);
    $result->assertDontSee($studio['user']->name);
    DB::table('memberships')->where('public_id', $repPublic)->update(['role' => 'manager']);
    $this->post($url.'/default', ['scope' => 'team', 'role' => 'owner', 'period' => 'all'])
        ->assertRedirectContains('scope=mine');
    $this->get($url)->assertOk()->assertViewHas('teamAllowed', false)->assertDontSee('All reports')
        ->assertViewHas('totals', fn ($totals) => (int) $totals->total === 1);
    $this->get($url.'?scope=team&role=owner&period=all')->assertOk()
        ->assertViewHas('team', false)->assertViewHas('users', fn ($users) => $users->pluck('name')->all() === [$rep->name]);
    $managerCsv = $this->get($url.'?scope=team&export=csv&export_scope=complete')->assertOk()->streamedContent();
    expect($managerCsv)->toContain($rep->name)->not->toContain($studio['user']->name);
    $csv = $this->get($url.'?scope=team&period=all&export=csv')->assertOk()->assertDownload('workspace-analytics.csv')->streamedContent();
    expect($csv)->toContain($rep->name)->not->toContain($studio['user']->name)->not->toContain($other['user']->name);
});

test('the large analytics demo reconciles the report without changing live data', function () {
    $studio = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($studio['user']);
    $this->get('http://app.atelier.test/reports?demo=1')->assertNotFound();

    $sample = AnalyticsDemo::data(['grain' => 'day'], null, null);
    expect($sample['totals']->total)->toBe(5_000_000)
        ->and($sample['totals']->pipeline_minor)->toBe(500_000_000)
        ->and($sample['source']->sum('total'))->toBe(5_000_000)
        ->and($sample['matrix']->sum('total'))->toBe(5_000_000)
        ->and(array_sum(array_column($sample['daily'], 'leads')))->toBe(5_000_000);
});

test('booked history survives archival and approved quotations are visible before conversion', function () {
    $fixture = $this->entitlementFixture();
    $state = ConversionFixture::make($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $report = 'http://app.atelier.test/reports?period=all';
    $quote = DB::table('boq_quotations')->where('public_id', $state['quote']);
    $quote->update(['status' => 'sent']);
    $this->get($report)->assertOk()->assertViewHas('totals', fn ($totals) => (int) $totals->pipeline_minor > 0
        && (int) $totals->pending_minor === 0 && (int) $totals->booked_minor === 0);
    $quote->update(['status' => 'accepted']);
    $this->get($report)->assertOk()->assertViewHas('totals', fn ($totals) => (int) $totals->pipeline_minor === 0
        && (int) $totals->pending_minor > 0 && (int) $totals->booked_minor === 0);
    $this->postJson('http://app.atelier.test/api/v1/quotations/'.$state['quote'].'/conversion', $state['input'])->assertCreated();
    DB::table('leads')->where('id', $state['lead']->id)->update(['archived_at' => now()]);
    $this->get($report)->assertOk()->assertViewHas('totals', fn ($totals) => (int) $totals->won === 1
        && (int) $totals->booked_minor > 0 && (int) $totals->pending_minor === 0);
});

test('the dated funnel ignores later calls while archival retains the created cohort', function () {
    $studio = $this->entitlementFixture();
    $context = app(TenantContext::class);
    $context->set($studio['tenant']->id);
    $lead = app(LeadDirectory::class)->record(['name' => 'Historic sample', 'source' => 'manual'], (string) Str::uuid(), $studio['user']->id);
    DB::table('leads')->where('id', $lead->id)->update(['created_at' => '2025-06-02 04:31:00', 'archived_at' => '2025-06-04 04:31:00']);
    app(LeadDirectory::class)->note($lead->public_id, $studio['user']->id, 'lead.call', null, ['outcome' => 'connected'], (string) Str::uuid());
    DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.call')->update(['created_at' => '2025-06-03 04:31:00']);
    $context->clear();
    $this->withCredentials();
    $this->signIntoPanel($studio['user']);
    $base = 'http://app.atelier.test/reports?period=custom&from=2025-06-02';
    $this->get($base.'&to=2025-06-02')->assertOk()
        ->assertViewHas('totals', fn ($totals) => (int) $totals->total === 1)
        ->assertViewHas('milestones', fn ($totals) => (int) $totals->contacted === 0);
    $this->get($base.'&to=2025-06-03')->assertOk()
        ->assertViewHas('milestones', fn ($totals) => (int) $totals->contacted === 1);
});
