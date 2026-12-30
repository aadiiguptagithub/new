<?php

use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\BoqWorkspace;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\VisitSteps;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class, VisitSteps::class);

function stageLead(array $fixture, string $name = 'Stage Lead'): object
{
    app(TenantContext::class)->set($fixture['tenant']->id);
    $lead = app(LeadDirectory::class)->record(['name' => $name, 'phone' => '+9198900'.random_int(10000, 99999), 'source' => 'manual'], 'manual:'.Str::uuid(), $fixture['user']->id);
    app(TenantContext::class)->clear();

    return $lead;
}

function stageOf(object $lead): string
{
    return (string) DB::table('leads')->join('lead_statuses', 'lead_statuses.id', '=', 'leads.status_id')->where('leads.id', $lead->id)->value('lead_statuses.code');
}

test('calls, site visits and a sent quotation move the lead forward on their own, never back', function () {
    $fixture = $this->entitlementFixture();
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['site_visit' => true]);
    $state = BoqWorkspaceFixture::make($fixture);
    $lead = $state['lead'];
    $member = DB::table('memberships')->where('tenant_id', $fixture['tenant']->id)->value('public_id');
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/leads/'.$lead->public_id;
    DB::table('leads')->where('id', $lead->id)->update(['status_id' => DB::table('lead_statuses')->where('tenant_id', $fixture['tenant']->id)->where('code', 'new')->value('id')]);

    $this->postJson($url.'/call-outcome', ['connection' => 'Not connected', 'disposition' => 'Not Picked', 'request_key' => (string) Str::uuid()])->assertOk();
    expect(stageOf($lead))->toBe('new');
    $this->postJson($url.'/call-outcome', ['connection' => 'Connected', 'disposition' => 'Interested', 'notes' => 'Wants a 3BHK', 'request_key' => (string) Str::uuid()])->assertOk();
    expect(stageOf($lead))->toBe('contacted');

    $this->postJson($url.'/tasks', ['kind' => 'site_visit', 'starts_at' => now('Asia/Kolkata')->addDay()->format('Y-m-d\TH:i'), 'location' => 'Andheri', 'assignee' => $member, 'request_key' => (string) Str::uuid()])->assertSuccessful();
    expect(stageOf($lead))->toBe('site_visit_scheduled');
    $this->postJson($url.'/call-outcome', ['connection' => 'Connected', 'disposition' => 'Send More Info', 'notes' => 'Asked for photos', 'request_key' => (string) Str::uuid()])->assertOk();
    expect(stageOf($lead))->toBe('site_visit_scheduled');
    $visit = DB::table('lead_tasks')->where('lead_id', $lead->id)->where('kind', 'site_visit')->value('public_id');
    // A visit is not ticked off from the task list: it is done on site, step by step.
    $this->patchJson($url.'/tasks/'.$visit, ['state' => 'complete'])->assertUnprocessable();
    expect(stageOf($lead))->toBe('site_visit_scheduled');
    $visitUrl = 'http://app.atelier.test/site-visits/'.$lead->public_id.'/'.$visit;
    $this->confirmVisit($visitUrl);
    $this->postJson($visitUrl.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
    $this->reachSite($visitUrl);
    expect(stageOf($lead))->toBe('site_visit_scheduled');
    $this->postJson($visitUrl.'/workflow/submit', ['boq_answer' => 'yes', 'remarks' => 'Measured the flat', 'gps_lat' => 25.4359, 'gps_lng' => 81.8464])->assertOk();
    expect(stageOf($lead))->toBe('site_visit_completed');

    app(TenantContext::class)->set($fixture['tenant']->id);
    $saved = app(BoqWorkspace::class)->mutate($fixture['user'], $state['scope']['document'], 'snapshot', ['revision' => 4, 'request_key' => (string) Str::uuid()]);
    $quote = app(BoqQuotations::class)->create($fixture['user'], $saved['version'], ['request_key' => (string) Str::uuid()])['quotation'];
    app(TenantContext::class)->clear();
    $this->postJson('http://app.atelier.test/quotations/'.$quote.'/mark-sent', ['request_key' => (string) Str::uuid(), 'channel' => 'manual'])->assertOk();
    expect(stageOf($lead))->toBe('qualified');
    $automatic = DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.pipeline')->pluck('details')->map(fn (string $row): bool => json_decode($row, true)['automatic'] ?? false);
    expect($automatic->filter()->count())->toBe(4);
    $this->followingRedirects()->get($url)->assertOk()->assertSee('Lead status updated automatically');
});

test('a stage the studio picked itself stays, and a rejected call closes the lead as Lost, not Won', function () {
    $fixture = $this->entitlementFixture();
    $lead = stageLead($fixture);
    $own = DB::table('lead_statuses')->insertGetId(['tenant_id' => $fixture['tenant']->id, 'public_id' => (string) Str::ulid(), 'code' => 'design_talk', 'name' => 'Design talk', 'stage' => 'active', 'position' => 15]);
    DB::table('leads')->where('id', $lead->id)->update(['status_id' => $own]);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/leads/'.$lead->public_id.'/call-outcome';
    $this->postJson($url, ['connection' => 'Connected', 'disposition' => 'Interested', 'notes' => 'Good talk', 'request_key' => (string) Str::uuid()])->assertOk();
    expect(stageOf($lead))->toBe('design_talk');
    $this->postJson($url, ['connection' => 'Connected', 'disposition' => 'Not Interested', 'request_key' => (string) Str::uuid()])->assertOk();
    expect(stageOf($lead))->toBe('lost');

    app(TenantContext::class)->set($fixture['tenant']->id);
    app(LeadDirectory::class)->advanceTo((int) $lead->id, 'qualified', $fixture['user']->id);
    app(TenantContext::class)->clear();
    expect(stageOf($lead))->toBe('lost');
});
