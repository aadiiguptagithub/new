<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\VisitSteps;

uses(DatabaseTransactions::class, PanelSession::class, EntitlementFixture::class, VisitSteps::class);

/** @return array{lead: object, task: object} */
function visitStatusFixture(int $tenantId, int $userId): array
{
    app(TenantContext::class)->set($tenantId);
    $lead = app(LeadDirectory::class)->record(['name' => 'Visit Status Lead', 'phone' => '+9198'.random_int(10000000, 99999999), 'source' => 'manual'], (string) Str::uuid(), null);
    $memberId = (int) DB::table('memberships')->where('tenant_id', $tenantId)->where('user_id', $userId)->value('id');
    $taskPublicId = (string) Str::ulid();
    DB::table('lead_tasks')->insert([
        'public_id' => $taskPublicId, 'tenant_id' => $tenantId, 'lead_id' => $lead->id, 'assignee_id' => $memberId,
        'kind' => 'site_visit', 'state' => 'open', 'starts_at' => now()->addDay(), 'priority' => 'normal', 'location' => 'Plot 14, Sector 9',
        'request_key' => hash('sha256', (string) Str::uuid()), 'request_fingerprint' => hash('sha256', (string) Str::uuid()),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return ['lead' => $lead, 'task' => DB::table('lead_tasks')->where('public_id', $taskPublicId)->first()];
}

test('an owner adds a site visit status, uses it on a visit, and cannot delete it while it is in use', function () {
    $fixture = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;
    ['lead' => $lead, 'task' => $task] = visitStatusFixture($tenantId, (int) $fixture['user']->id);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);

    $this->post('http://app.atelier.test/settings/site-visit-statuses', ['visit_status_name' => 'Measurement done', 'counts_as' => 'complete'])
        ->assertRedirect('http://app.atelier.test/settings/lead-statuses');
    $status = DB::table('site_visit_statuses')->where('tenant_id', $tenantId)->where('name', 'Measurement done')->first();
    expect($status)->not->toBeNull()->and($status->counts_as)->toBe('complete');

    $this->get('http://app.atelier.test/settings/lead-statuses')->assertOk()
        ->assertSee('Lead &amp; site visit statuses', false)->assertSee('Measurement done')->assertSee('Add site visit status');

    // Picking the custom status on the visit closes it as "complete" and remembers the custom name.
    $visitUrl = 'http://app.atelier.test/site-visits/'.$lead->public_id.'/'.$task->public_id;
    $this->confirmVisit($visitUrl);
    $this->post($visitUrl.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertRedirect();
    $this->reachSite($visitUrl);
    $this->post($visitUrl.'/workflow/submit', ['boq_answer' => 'yes', 'state' => $status->public_id, 'gps_lat' => 25.4359, 'gps_lng' => 81.8464])->assertRedirect();
    $saved = DB::table('lead_tasks')->where('id', $task->id)->first();
    expect($saved->state)->toBe('complete')
        ->and((int) $saved->visit_status_id)->toBe((int) $status->id)
        ->and($saved->finished_at)->not->toBeNull();

    $this->get('http://app.atelier.test/site-visits/completed?status='.$status->public_id)->assertOk()->assertSee('Measurement done')->assertSee('Visit Status Lead');

    // In use: it stays.
    $this->delete('http://app.atelier.test/settings/site-visit-statuses/'.$status->public_id);
    expect(DB::table('site_visit_statuses')->where('id', $status->id)->exists())->toBeTrue();

    // Duplicate and built-in names are refused.
    $this->post('http://app.atelier.test/settings/site-visit-statuses', ['visit_status_name' => 'Measurement done', 'counts_as' => 'open']);
    $this->post('http://app.atelier.test/settings/site-visit-statuses', ['visit_status_name' => 'completed', 'counts_as' => 'complete']);
    expect(DB::table('site_visit_statuses')->where('tenant_id', $tenantId)->count())->toBe(1);

    // Unused ones can be removed.
    $this->post('http://app.atelier.test/settings/site-visit-statuses', ['visit_status_name' => 'Client not available', 'counts_as' => 'cancelled'])->assertRedirect();
    $unused = DB::table('site_visit_statuses')->where('tenant_id', $tenantId)->where('name', 'Client not available')->first();
    $this->delete('http://app.atelier.test/settings/site-visit-statuses/'.$unused->public_id)->assertRedirect();
    expect(DB::table('site_visit_statuses')->where('id', $unused->id)->exists())->toBeFalse();
});

test('a visit cannot use another company\'s site visit status or an unknown value', function () {
    $fixture = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;
    ['lead' => $lead, 'task' => $task] = visitStatusFixture($tenantId, (int) $fixture['user']->id);
    $other = $this->entitlementFixture();
    $foreign = (string) Str::ulid();
    DB::table('site_visit_statuses')->insert(['public_id' => $foreign, 'tenant_id' => (int) $other['tenant']->id, 'name' => 'Other studio status', 'counts_as' => 'complete', 'position' => 10]);
    $this->signIntoPanel($fixture['user']);

    foreach ([$foreign, 'finished', (string) Str::ulid()] as $value) {
        $this->patch('http://app.atelier.test/site-visits/'.$lead->public_id.'/'.$task->public_id, [
            'starts_at' => now('Asia/Kolkata')->addDay()->format('Y-m-d\TH:i'), 'location' => 'Plot 14, Sector 9', 'state' => $value,
        ]);
        $saved = DB::table('lead_tasks')->where('id', $task->id)->first();
        expect($saved->state)->toBe('open')->and($saved->visit_status_id)->toBeNull();
    }

    // The built-in states still work and clear any custom status.
    $this->patch('http://app.atelier.test/site-visits/'.$lead->public_id.'/'.$task->public_id, [
        'starts_at' => now('Asia/Kolkata')->addDay()->format('Y-m-d\TH:i'), 'location' => 'Plot 14, Sector 9', 'state' => 'cancelled',
    ])->assertRedirect();
    expect(DB::table('lead_tasks')->where('id', $task->id)->value('state'))->toBe('cancelled');
});

test('a company that added its own site visit status can still be deleted by the platform owner', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;
    ['task' => $task] = visitStatusFixture($tenantId, (int) $fixture['user']->id);
    $statusId = DB::table('site_visit_statuses')->insertGetId([
        'public_id' => (string) Str::ulid(), 'tenant_id' => $tenantId, 'name' => 'Client not home', 'counts_as' => 'open', 'position' => 1,
    ]);
    DB::table('lead_tasks')->where('id', $task->id)->update(['visit_status_id' => $statusId]);
    app(TenantContext::class)->clear();
    $tenant = $fixture['tenant']->fresh();

    $this->signIntoPanel($fixture['actor']);
    $this->deleteJson('http://admin.atelier.test/companies/'.$tenant->public_id, [
        'request_key' => (string) Str::uuid(), 'revision' => $tenant->revision, 'admin_password' => 'acceptance-test-passphrase',
    ])->assertOk()->assertJsonPath('deleted', true);

    expect(DB::table('tenants')->where('id', $tenantId)->exists())->toBeFalse()
        ->and(DB::table('site_visit_statuses')->where('id', $statusId)->exists())->toBeFalse();
});
