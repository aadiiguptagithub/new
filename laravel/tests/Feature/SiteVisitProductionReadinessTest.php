<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadWork;
use App\Domain\Platform\Actions\CompanyDocumentScanner;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\VisitSteps;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class, VisitSteps::class);

function productionVisitFixture(array $fixture): array
{
    $tenant = (int) $fixture['tenant']->id;
    app(TenantContext::class)->set($tenant);
    $users = [];
    $members = [];
    foreach (['visitor' => 'site_visitor', 'other' => 'site_visitor', 'head' => 'site_visitor_lead', 'viewer' => 'viewer'] as $key => $role) {
        $users[$key] = User::factory()->create(['password' => 'acceptance-test-passphrase']);
        $id = DB::table('memberships')->insertGetId(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant,
            'user_id' => $users[$key]->id, 'role' => $role, 'status' => 'active']);
        $members[$key] = DB::table('memberships')->where('id', $id)->first();
    }
    $lead = app(LeadDirectory::class)->record(['name' => 'Production visit client', 'phone' => '+9198'.random_int(10000000, 99999999), 'source' => 'manual'], (string) Str::uuid(), null);
    $task = app(LeadWork::class)->schedule($lead->public_id, ['kind' => 'site_visit', 'starts_at' => now()->addDay()->toDateTimeString(),
        'assignee' => $members['visitor']->public_id, 'location' => 'Interior site', 'request_key' => (string) Str::uuid()], $fixture['user']->id);
    $url = 'http://app.atelier.test/site-visits/'.$lead->public_id.'/'.$task->public_id;

    return compact('tenant', 'users', 'members', 'lead', 'task', 'url');
}

function productionVisitPdf(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('site-document.pdf', "%PDF-1.4\n1 0 obj <<>> endobj\ntrailer <<>>\n%%EOF");
}

test('site visitor lead handles reassignment once and started visits cannot request or change assignment', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    extract(productionVisitFixture($fixture));
    $this->signIntoPanel($users['visitor']);
    $request = ['requested_assignee' => $members['other']->public_id, 'reason' => 'Another site visit is scheduled'];
    $this->postJson($url.'/reassign-request', $request)->assertOk();
    $this->signIntoPanel($users['head']);
    $this->postJson($url.'/reassign-review', ['decision' => 'approve'])->assertOk();
    $this->postJson($url.'/reassign-review', ['decision' => 'approve'])->assertConflict();
    expect((int) DB::table('lead_tasks')->where('id', $task->id)->value('assignee_id'))->toBe($members['other']->id);
    $this->signIntoPanel($users['visitor']);
    $this->get($url)->assertNotFound();
    $this->postJson($url.'/workflow/start')->assertForbidden();
    $this->signIntoPanel($users['other']);
    $this->confirmVisit($url);
    $this->postJson($url.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
    $this->postJson($url.'/reassign-request', ['requested_assignee' => $members['visitor']->public_id, 'reason' => 'Try changing started visit'])->assertUnprocessable();
    $this->signIntoPanel($users['head']);
    $this->patchJson($url, ['starts_at' => now('Asia/Kolkata')->addDays(2)->format('Y-m-d\TH:i'), 'location' => 'Another site', 'state' => 'open', 'assignee' => $members['visitor']->public_id])->assertUnprocessable();
    $this->signIntoPanel($users['other']);
    $this->reachSite($url);
    $this->postJson($url.'/workflow/submit', ['boq_answer' => 'yes', 'gps_lat' => 25.4359, 'gps_lng' => 81.8464])->assertOk();
    $this->signIntoPanel($users['head']);
    $this->postJson($url.'/workflow/review', ['decision' => 'approved'])->assertOk();
});

test('only active members with visit work permissions can be selected or assigned', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    extract(productionVisitFixture($fixture));
    $this->signIntoPanel($fixture['user']);
    $page = $this->get('http://app.atelier.test/site-visits')->assertOk();
    expect($page->viewData('assignees')->pluck('public_id')->all())->not->toContain($members['viewer']->public_id);
    app(TenantContext::class)->set($tenant);
    // A lead has one open visit at a time, so the new booking is tried on a lead without one.
    $fresh = app(LeadDirectory::class)->record(['name' => 'No visit yet', 'phone' => '+9198'.random_int(10000000, 99999999), 'source' => 'manual'], (string) Str::uuid(), null);
    $payload = ['lead' => $fresh->public_id, 'starts_at' => now('Asia/Kolkata')->addDay()->format('Y-m-d\TH:i'), 'location' => 'Interior site', 'assignee' => $members['viewer']->public_id, 'request_key' => (string) Str::uuid()];
    $this->postJson('http://app.atelier.test/site-visits', $payload)->assertStatus(422)->assertJsonValidationErrors('assignee');
    $this->patchJson($url, ['starts_at' => $payload['starts_at'], 'location' => 'Interior site', 'state' => 'open', 'assignee' => $members['viewer']->public_id])->assertStatus(422)->assertJsonValidationErrors('assignee');
    $role = DB::table('workspace_roles')->insertGetId(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant, 'slug' => 'visit-specialist', 'name' => 'Visit specialist', 'permissions' => json_encode(['site_visits.edit']), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('memberships')->where('id', $members['viewer']->id)->update(['custom_role_id' => $role]);
    $this->postJson('http://app.atelier.test/site-visits', $payload)->assertCreated();
    DB::table('workspace_roles')->where('id', $role)->update(['permissions' => json_encode(['workspace.read'])]);
    $this->patchJson($url, ['starts_at' => $payload['starts_at'], 'location' => 'Interior site', 'state' => 'open', 'assignee' => $members['viewer']->public_id])->assertStatus(422)->assertJsonValidationErrors('assignee');
});

test('closed and legacy completed visits retain downloads but all file mutations are read only', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    extract(productionVisitFixture($fixture));
    $this->signIntoPanel($users['visitor']);
    $file = $this->postJson($url.'/attachments', ['files' => [productionVisitPdf()]])->assertCreated()->json('attachments.0.id');
    $folder = DB::table('visit_folders')->where('task_id', $task->id)->value('public_id');
    foreach (['cancelled', 'complete'] as $state) {
        DB::table('lead_tasks')->where('id', $task->id)->update(['state' => $state, 'finished_at' => now()]);
        $this->get($url.'?section=files')->assertOk()->assertDontSee('Upload files');
        $this->postJson($url.'/folders', ['name' => 'Blocked'])->assertUnprocessable();
        $this->patchJson($url.'/folders/'.$folder, ['name' => 'Blocked'])->assertUnprocessable();
        $this->deleteJson($url.'/folders/'.$folder)->assertUnprocessable();
        $this->postJson($url.'/attachments', ['files' => [productionVisitPdf()]])->assertUnprocessable();
        $this->deleteJson($url.'/attachments/'.$file)->assertUnprocessable();
        $this->get($url.'/attachments/'.$file)->assertOk();
    }
    expect(DB::table('lead_task_attachments')->where('task_id', $task->id)->count())->toBe(1);
});

test('upload rechecks assignment permissions and submission after media processing', function (string $change) {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    extract(productionVisitFixture($fixture));
    $this->signIntoPanel($users['visitor']);
    $this->mock(CompanyDocumentScanner::class, function ($mock) use ($change, $task, $members) {
        $mock->shouldReceive('configured')->andReturn(true);
        $mock->shouldReceive('clean')->once()->andReturnUsing(function () use ($change, $task, $members) {
            match ($change) {
                'assignment' => DB::table('lead_tasks')->where('id', $task->id)->update(['assignee_id' => $members['other']->id]),
                'permission' => DB::table('memberships')->where('id', $members['visitor']->id)->update(['role' => 'viewer']),
                'submission' => DB::table('lead_tasks')->where('id', $task->id)->update(['state' => 'complete', 'finished_at' => now(), 'visit_submitted_at' => now()]),
            };

            return true;
        });
    });
    $this->postJson($url.'/attachments', ['files' => [productionVisitPdf()]])->assertStatus($change === 'submission' ? 422 : 403);
    expect(DB::table('lead_task_attachments')->where('task_id', $task->id)->count())->toBe(0);
    $directory = storage_path('app/private/tenants/'.$tenant.'/visits/'.$task->public_id);
    expect(File::isDirectory($directory) ? count(File::allFiles($directory)) : 0)->toBe(0);
})->with(['assignment', 'permission', 'submission']);

test('expired subscriptions cannot start submit review or change site visit settings', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    extract(productionVisitFixture($fixture));
    DB::table('tenant_subscriptions')->where('tenant_id', $tenant)->update(['status' => 'expired', 'starts_at' => now()->subDays(20), 'ends_at' => now()->subDays(6), 'grace_ends_at' => now()->subDays(3)]);
    $this->signIntoPanel($users['visitor']);
    $this->postJson($url.'/workflow/start')->assertForbidden();
    $this->postJson($url.'/workflow/submit')->assertForbidden();
    $this->signIntoPanel($users['head']);
    $this->postJson($url.'/workflow/review', ['decision' => 'approved'])->assertForbidden();
    $this->signIntoPanel($fixture['user']);
    $this->patchJson('http://app.atelier.test/site-visits/settings', ['revision' => 0, 'reviewer_roles' => ['owner']])->assertForbidden();
    expect(DB::table('lead_tasks')->where('id', $task->id)->value('visit_started_at'))->toBeNull();
});

test('generic CRM task endpoints cannot cancel another visitors visit or bypass an active visit timer', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    extract(productionVisitFixture($fixture));
    $sales = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $salesMember = DB::table('memberships')->insertGetId(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant, 'user_id' => $sales->id, 'role' => 'sales', 'status' => 'active']);
    DB::table('leads')->where('id', $lead->id)->update(['assignee_id' => $salesMember]);
    $api = 'http://app.atelier.test/api/v1/leads/'.$lead->public_id.'/tasks/'.$task->public_id;
    $this->signIntoPanel($sales);
    $this->patchJson($api, ['state' => 'cancelled'])->assertForbidden();
    $this->postJson($url.'/reassign-request', ['requested_assignee' => $members['other']->public_id, 'reason' => 'Lead ownership must not grant visitor control'])->assertForbidden();
    $this->signIntoPanel($users['visitor']);
    $this->confirmVisit($url);
    $this->postJson($url.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
    $this->signIntoPanel($fixture['user']);
    $this->patchJson($api, ['state' => 'cancelled'])->assertUnprocessable();
    expect(DB::table('lead_tasks')->where('id', $task->id)->value('state'))->toBe('open');
});

test('quick stop preserves existing report data and saved visitor notes when report fields are omitted', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    extract(productionVisitFixture($fixture));
    $this->signIntoPanel($users['visitor']);
    $this->confirmVisit($url);
    $this->postJson($url.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
    $this->postJson($url.'/notes/remark', ['body' => 'Kitchen measurements checked', 'request_key' => (string) Str::uuid()])->assertOk();
    $report = json_decode(DB::table('lead_tasks')->where('id', $task->id)->value('visit_report'), true);
    $report['questions'] = ['Existing wall width'];
    $report['answers'] = ['12 ft'];
    $report['remarks'] = 'Existing report remark';
    DB::table('lead_tasks')->where('id', $task->id)->update(['visit_report' => json_encode($report)]);
    $this->reachSite($url);
    $this->postJson($url.'/workflow/submit', ['boq_answer' => 'yes', 'gps_lat' => 25.4359, 'gps_lng' => 81.8464])->assertOk();
    $saved = json_decode(DB::table('lead_tasks')->where('id', $task->id)->value('visit_report'), true);
    expect($saved['answers'])->toBe(['12 ft'])->and($saved['remarks'])->toBe('Existing report remark')
        ->and($saved['visitor_remarks'][0]['body'])->toBe('Kitchen measurements checked');
});
