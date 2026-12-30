<?php

// Lead page · "Site visit" tab: whoever handles the lead reads what the visitor collected on site, once the visit is
// approved (LeadVisitReportRulesTest holds the full matrix of that rule).
// The tab only shows data. The visit is still worked on in the Site Visit module.

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadWork;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\VisitSteps;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class, VisitSteps::class);

const VISIT_TAB_APP = 'http://app.atelier.test';

/** What only a member working the visit may do; none of it belongs on the lead page: the buttons, and any form that posts to the visit. */
const VISIT_TAB_ACTIONS = ['Save remark', 'Save measurements', 'Save answers', 'Use template', 'Create questionnaire',
    'Reached site (capture GPS)', 'Approve visit', 'Schedule future visit', 'Delete questionnaire', 'action="'.VISIT_TAB_APP.'/site-visits/'];

/**
 * A studio with site visits in its plan. Members: the Owner, Sara (Sales), Sohan (Sales), Vik (Site Visitor).
 *
 * @return array{tenant: int, owner: object, sara: object, sohan: object, vik: object}
 */
function visitTabStudio(TestCase $test): array
{
    $fixture = (fn () => $this->entitlementFixture())->call($test);
    $tenant = (int) $fixture['tenant']->id;
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['site_visit' => true, 'storage_limit_bytes' => 10485760]);
    $member = function (string $role, string $name) use ($tenant): object {
        $user = User::factory()->create(['name' => $name, 'password' => 'acceptance-test-passphrase']);
        $publicId = (string) Str::ulid();
        $id = DB::table('memberships')->insertGetId([
            'public_id' => $publicId, 'tenant_id' => $tenant, 'user_id' => $user->id, 'role' => $role,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return (object) ['id' => $id, 'public_id' => $publicId, 'user' => $user];
    };
    $test->withCredentials();

    return [
        'tenant' => $tenant, 'owner' => (object) ['user' => $fixture['user']],
        'sara' => $member('sales', 'Sara Sales'), 'sohan' => $member('sales', 'Sohan Sales'), 'vik' => $member('site_visitor', 'Vik Visitor'),
    ];
}

function visitTabLead(array $studio, string $name): object
{
    app(TenantContext::class)->set($studio['tenant']);
    $lead = app(LeadDirectory::class)->record(
        ['name' => $name, 'source' => 'manual', 'phone' => '+9198'.random_int(10000000, 99999999), 'assignee_id' => $studio['sara']->id],
        'manual:'.Str::uuid(), $studio['sara']->user->id,
    );
    app(TenantContext::class)->clear();
    // The lead page lives at its readable address; the plain id only redirects there.
    $lead->url_reference = DB::table('leads')->where('id', $lead->id)->value('url_reference');

    return $lead;
}

/** Books a visit for Vik. Returns the visit and its address in the Site Visit module. */
function visitTabVisit(array $studio, object $lead, array $fields = []): object
{
    app(TenantContext::class)->set($studio['tenant']);
    $visit = app(LeadWork::class)->schedule($lead->public_id, $fields + [
        'kind' => 'site_visit', 'starts_at' => now()->addDay()->toDateTimeString(), 'assignee' => $studio['vik']->public_id,
        'location' => 'Flat 4B, Civil Lines', 'notes' => 'Measure the kitchen wall', 'request_key' => (string) Str::uuid(),
    ], $studio['owner']->user->id);
    app(TenantContext::class)->clear();
    $visit->url = VISIT_TAB_APP.'/site-visits/'.$lead->public_id.'/'.$visit->public_id;

    return $visit;
}

function visitTabUrl(object $lead, array $query = []): string
{
    return VISIT_TAB_APP.'/leads/'.$lead->url_reference.'/site-visit'.($query === [] ? '' : '?'.http_build_query($query));
}

/** The centred message of the tab, as HTML; empty when the tab shows none. */
function visitTabNotice(TestResponse $page): string
{
    return preg_match('/<div class="card lead-visit-notice".*?<\/div>/s', (string) $page->getContent(), $found) === 1 ? $found[0] : '';
}

/** Vik does the whole visit: remark, questionnaire, measurement, photo, then Start, Reached and Final Submit. */
function visitTabCollect(TestCase $test, array $studio, object $visit): string
{
    (fn () => $this->signIntoPanel($studio['vik']->user))->call($test);
    $test->postJson($visit->url.'/notes/remark', ['body' => 'Seepage on the north wall', 'request_key' => (string) Str::uuid()])->assertOk();
    $questionnaire = $test->postJson($visit->url.'/notes/questionnaire', [
        'title' => 'Kitchen checklist', 'questions' => "Wall length?\nSocket position?", 'request_key' => (string) Str::uuid(),
    ])->assertOk()->json('id');
    $test->postJson($visit->url.'/notes/answers', ['questionnaire_id' => $questionnaire, 'revision' => 1, 'answers' => ['0' => '14 ft', '1' => 'South wall']])->assertOk();
    $test->postJson($visit->url.'/measurements', [
        'room_title' => 'Modular Kitchen', 'request_key' => (string) Str::uuid(),
        'items' => [['label' => 'Counter wall', 'formula' => 'area_lh', 'unit' => 'ft', 'length' => 12, 'height' => 10, 'qty' => 1]],
    ])->assertSuccessful();
    $photo = $test->postJson($visit->url.'/attachments', ['files' => [UploadedFile::fake()->image('kitchen-wall.jpg', 32, 32)]])->assertCreated()->json('attachments.0.id');
    (fn () => $this->confirmVisit($visit->url))->call($test);
    $test->postJson($visit->url.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
    (fn () => $this->reachSite($visit->url))->call($test);
    $test->postJson($visit->url.'/workflow/submit', ['boq_answer' => 'yes', 'gps_lat' => 25.4359, 'gps_lng' => 81.8464, 'remarks' => 'Client wants a parallel kitchen'])->assertOk();

    return $photo;
}

afterEach(function () {
    // Photos uploaded by a test are real files; the database rows roll back on their own.
    foreach (DB::table('lead_task_attachments')->where('original_name', 'like', 'kitchen-wall%')->pluck('stored_path') as $path) {
        @unlink(storage_path('app/private/'.$path));
    }
});

test('the lead page has a "Site visit" tab between Requirements and BOQ, with the number of visits', function () {
    $studio = visitTabStudio($this);
    $lead = visitTabLead($studio, 'Tab link');
    $this->signIntoPanel($studio['owner']->user);

    $this->get(VISIT_TAB_APP.'/leads/'.$lead->url_reference)->assertOk()
        ->assertSeeInOrder(['Overview', 'Conversations', 'Requirements', 'Site visit', 'BOQ &amp; quotation'], false)
        ->assertSee('href="'.visitTabUrl($lead).'"', false);

    $visit = visitTabVisit($studio, $lead);
    $page = $this->get(visitTabUrl($lead))->assertOk();
    expect(preg_match('/<nav class="card lead-detail-tabs".*?<\/nav>/s', $page->getContent(), $tabs))->toBe(1)
        // With this mark a tab changes only its section (resources/js/modules/page-tabs.js).
        ->and($tabs[0])->toMatch('/<nav [^>]*data-page-tabs/')
        ->and($tabs[0])->toMatch('/<a href="[^"]*\/site-visit"\s+aria-current="page"\s*>/')
        ->and(preg_replace('/\s+/', ' ', strip_tags($tabs[0])))->toContain('Site visit 1');

    // The address with the plain lead id leads to the same tab and keeps the chosen visit.
    $this->get(VISIT_TAB_APP.'/leads/'.$lead->public_id.'/site-visit?visit='.$visit->public_id)
        ->assertRedirect(visitTabUrl($lead, ['visit' => $visit->public_id]));
});

test('a lead with no visit shows the "No site visit yet" message in the centre, with a way to schedule one', function () {
    $studio = visitTabStudio($this);
    $lead = visitTabLead($studio, 'Nothing booked');
    $this->signIntoPanel($studio['sara']->user);

    $page = $this->get(visitTabUrl($lead))->assertOk()->assertDontSee('lead-visit-report', false);
    expect(visitTabNotice($page))->toContain('No site visit yet')->toContain('data-dialog-open="schedule-site-visit"')
        ->not->toContain('Site visit not required');
});

test('a lead marked "No visit required" shows that message in the centre, with who decided and when', function () {
    $studio = visitTabStudio($this);
    $lead = visitTabLead($studio, 'Visit not needed');
    $this->signIntoPanel($studio['sara']->user);
    $this->post(VISIT_TAB_APP.'/leads/'.$lead->public_id.'/no-site-visit')->assertRedirect();

    $page = $this->get(visitTabUrl($lead))->assertOk()->assertDontSee('lead-visit-report', false);
    expect(visitTabNotice($page))->toContain('role="status"')->toContain('Site visit not required')->toContain('by Sara Sales')
        ->not->toContain('No site visit yet')->not->toContain('schedule-site-visit');
});

test('a studio whose plan has no site visits sees the plan note, not a schedule button', function () {
    $studio = visitTabStudio($this);
    DB::table('plan_versions')->update(['site_visit' => false]);
    $lead = visitTabLead($studio, 'Plan without visits');
    $this->signIntoPanel($studio['sara']->user);

    expect(visitTabNotice($this->get(visitTabUrl($lead))->assertOk()))
        ->toContain('No site visit yet')->toContain('Site Visits are available on Interior Pro')
        ->not->toContain('schedule-site-visit');
});

test('Sales reads what the visitor collected only after the visit is approved, and never the GPS proof', function () {
    $studio = visitTabStudio($this);
    $lead = visitTabLead($studio, 'Full report');
    $visit = visitTabVisit($studio, $lead);
    visitTabCollect($this, $studio, $visit);

    // Submitted but not reviewed: Sales is told where the visit stands and reads nothing of it.
    $this->signIntoPanel($studio['sara']->user);
    $waiting = $this->get(visitTabUrl($lead))->assertOk()
        ->assertSee('Site visit report not ready')->assertSee('The visitor has submitted the report. It is waiting for review.')->assertSee('Vik Visitor');
    foreach (['Client wants a parallel kitchen', 'Modular Kitchen', 'Counter wall', 'Kitchen checklist', '14 ft', 'Seepage on the north wall',
        'kitchen-wall.webp', '25.4358', 'GPS Location Proof'] as $hidden) {
        $waiting->assertDontSee($hidden);
    }

    $this->signIntoPanel($studio['owner']->user);
    $this->postJson($visit->url.'/workflow/review', ['decision' => 'approved', 'remarks' => 'Sizes checked against the photos'])->assertOk();

    $this->signIntoPanel($studio['sara']->user);
    $page = $this->get(visitTabUrl($lead))->assertOk()
        // summary, with who visited and who approved
        ->assertSee('Site visit report')->assertSee('Flat 4B, Civil Lines')->assertSee('Vik Visitor')->assertSee('Measure the kitchen wall')
        ->assertSee('Approved by')->assertSee($studio['owner']->user->name)->assertSee('Sizes checked against the photos')
        // what the visitor wrote at Final Submit
        ->assertSee('Client wants a parallel kitchen')
        // measurements
        ->assertSee('Modular Kitchen')->assertSee('Counter wall')->assertSee('120.00')
        // questionnaire with answers
        ->assertSee('Kitchen checklist')->assertSee('Wall length?')->assertSee('14 ft')->assertSee('South wall')
        // remarks
        ->assertSee('Seepage on the north wall')
        // files
        ->assertSee('kitchen-wall.webp')
        // GPS proof and the step-by-step progress stay in the Site Visit module
        ->assertDontSee('GPS Location Proof')->assertDontSee('25.4358')->assertDontSee('81.8463')
        ->assertDontSee('Confirmed (Call)')->assertDontSee('Submitted report')
        ->assertDontSee('lead-visit-notice', false);

    foreach (VISIT_TAB_ACTIONS as $action) {
        $page->assertDontSee($action, false);
    }
    // Sales has no Site Visit module, so no link into it.
    $page->assertDontSee('Open in Site Visits');
});

test('the tab stays read-only for the Owner too, who works on the visit in the Site Visit module', function () {
    $studio = visitTabStudio($this);
    $lead = visitTabLead($studio, 'Owner reads');
    $visit = visitTabVisit($studio, $lead);
    $this->signIntoPanel($studio['vik']->user);
    $this->confirmVisit($visit->url);
    $this->postJson($visit->url.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();

    $this->signIntoPanel($studio['owner']->user);
    // A running visit: on the visit page the Owner can step in, on the lead page nothing can be done.
    $this->get($visit->url)->assertOk()->assertSee('Reached site (capture GPS)');
    $page = $this->get(visitTabUrl($lead))->assertOk()->assertSee('In progress')
        ->assertSee('Open in Site Visits')->assertSee('href="'.VISIT_TAB_APP.'/site-visits/'.$lead->url_reference.'/'.$visit->public_id.'"', false);
    foreach (VISIT_TAB_ACTIONS as $action) {
        $page->assertDontSee($action, false);
    }

    // After Final Submit the review also stays in the Site Visit module.
    $this->signIntoPanel($studio['vik']->user);
    $this->reachSite($visit->url);
    $this->postJson($visit->url.'/workflow/submit', ['boq_answer' => 'yes', 'gps_lat' => 25.4359, 'gps_lng' => 81.8464])->assertOk();
    $this->signIntoPanel($studio['owner']->user);
    $this->get($visit->url)->assertOk()->assertSee('Approve visit');
    $this->get(visitTabUrl($lead))->assertOk()->assertSee('Pending review')->assertDontSee('Approve visit');
});

test('Sales opens a visit photo of their own lead once the visit is approved; another Sales member and another studio cannot', function () {
    $studio = visitTabStudio($this);
    $lead = visitTabLead($studio, 'Photo access');
    $visit = visitTabVisit($studio, $lead);
    $photo = visitTabCollect($this, $studio, $visit);
    $photoUrl = $visit->url.'/files/'.$photo;

    // Until the review the photo is part of a report nobody outside the Site Visit module reads.
    $this->signIntoPanel($studio['sara']->user);
    $this->get($photoUrl.'?inline=1')->assertNotFound();
    $this->signIntoPanel($studio['owner']->user);
    $this->get($photoUrl.'?inline=1')->assertOk();
    $this->postJson($visit->url.'/workflow/review', ['decision' => 'approved'])->assertOk();

    $this->signIntoPanel($studio['sara']->user);
    $this->get($photoUrl.'?inline=1')->assertOk()->assertHeader('Content-Type', 'image/webp');
    // Reading only: Sales still cannot add or remove visit files, or open the visit page.
    $this->postJson($visit->url.'/attachments', ['files' => [UploadedFile::fake()->image('kitchen-wall-2.jpg', 16, 16)]])->assertForbidden();
    $this->deleteJson($visit->url.'/attachments/'.$photo)->assertForbidden();
    $this->get($visit->url)->assertForbidden();

    $this->signIntoPanel($studio['sohan']->user);
    $this->get($photoUrl)->assertForbidden();
    $this->get(visitTabUrl($lead))->assertForbidden();

    $other = visitTabStudio($this);
    $this->signIntoPanel($other['sara']->user);
    $this->get($photoUrl)->assertNotFound();
    $this->get(visitTabUrl($lead))->assertNotFound();
});

test('a Site Visitor still cannot open a lead page or its Site visit tab', function () {
    $studio = visitTabStudio($this);
    $lead = visitTabLead($studio, 'Visitor stays out');
    visitTabVisit($studio, $lead);
    $this->signIntoPanel($studio['vik']->user);

    $this->get(visitTabUrl($lead))->assertForbidden();
});

test('a lead with several visits lists them all, and each gives its report only when it is approved', function () {
    $studio = visitTabStudio($this);
    $lead = visitTabLead($studio, 'Two visits');
    $first = visitTabVisit($studio, $lead, ['notes' => 'First look at the flat']);
    $this->signIntoPanel($studio['vik']->user);
    $this->postJson($first->url.'/notes/remark', ['body' => 'Remark of the first visit', 'request_key' => (string) Str::uuid()])->assertOk();
    $this->postJson($first->url.'/workflow/confirm', ['confirm_status' => 'cancelled', 'confirm_method' => 'call', 'confirm_reason' => 'Client out of town'])->assertOk();
    $second = visitTabVisit($studio, $lead, ['starts_at' => now()->addDays(3)->toDateTimeString(), 'notes' => 'Second visit for measurements']);
    $this->postJson($second->url.'/notes/remark', ['body' => 'Remark of the second visit', 'request_key' => (string) Str::uuid()])->assertOk();

    $this->signIntoPanel($studio['sara']->user);
    // Nothing is approved yet: both visits are listed, the report of neither is shown.
    $this->get(visitTabUrl($lead))->assertOk()
        ->assertSee('Site visit report not ready')->assertSee('The visit is scheduled.')
        ->assertDontSee('Remark of the second visit')->assertDontSee('Remark of the first visit')
        ->assertSee('href="'.visitTabUrl($lead, ['visit' => $first->public_id]).'"', false)
        ->assertSee('href="'.visitTabUrl($lead, ['visit' => $second->public_id]).'"', false);

    // The second visit is done and approved: it becomes the one that is read.
    visitTabCollect($this, $studio, $second);
    $this->signIntoPanel($studio['owner']->user);
    $this->postJson($second->url.'/workflow/review', ['decision' => 'approved'])->assertOk();
    $this->signIntoPanel($studio['sara']->user);
    $this->get(visitTabUrl($lead))->assertOk()
        ->assertSee('Second visit for measurements')->assertSee('Remark of the second visit')->assertDontSee('Remark of the first visit');
    // The cancelled visit never gives a report, whatever was written on it.
    $this->get(visitTabUrl($lead, ['visit' => $first->public_id]))->assertOk()
        ->assertSee('This visit was cancelled. It has no report to read.')
        ->assertDontSee('Remark of the first visit')->assertDontSee('Remark of the second visit');

    // A visit of another lead cannot be read through this lead.
    $otherLead = visitTabLead($studio, 'Other lead');
    $foreign = visitTabVisit($studio, $otherLead);
    $this->get(visitTabUrl($lead, ['visit' => $foreign->public_id]))->assertNotFound();
    $this->getJson(visitTabUrl($lead, ['visit' => 'not-a-visit']))->assertUnprocessable()->assertJsonValidationErrors('visit');
});

test('a visit that was cancelled and then marked "No visit required" shows the message and no report', function () {
    $studio = visitTabStudio($this);
    $lead = visitTabLead($studio, 'Cancelled then skipped');
    $visit = visitTabVisit($studio, $lead);
    $this->signIntoPanel($studio['vik']->user);
    $this->postJson($visit->url.'/workflow/confirm', ['confirm_status' => 'cancelled', 'confirm_method' => 'call', 'confirm_reason' => 'Client changed plan'])->assertOk();
    $this->signIntoPanel($studio['sara']->user);
    $this->post(VISIT_TAB_APP.'/leads/'.$lead->public_id.'/no-site-visit')->assertRedirect();

    $this->get(visitTabUrl($lead))->assertOk()
        ->assertSee('Site visit not required')->assertDontSee('lead-visit-report', false)->assertDontSee('Site visit report not ready');
});
