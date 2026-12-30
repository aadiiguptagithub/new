<?php

use App\Domain\Ai\AiWorkspaceActions;
use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\VisitSteps;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class, VisitSteps::class);

test('duplicate form submissions increment count chip and save alternate emails and alternate phone numbers without creating duplicate leads', function () {
    $company = $this->entitlementFixture();
    $tenantId = $company['tenant']->id;
    $context = app(TenantContext::class);
    $context->set($tenantId);
    try {
        $form = app(LeadForms::class)->publish([
            'kind' => 'lead',
            'title' => 'Turnkey Consultation Form',
            'fields' => app(LeadFormSchema::class)->fields('Project scope | text | required'),
            'origins' => ['https://studio.example'],
            'theme' => 'orange',
        ]);
    } finally {
        $context->clear();
    }

    $widgetUrl = 'http://forms.atelier.test/widget/'.$form->public_id;
    $headers = ['Origin' => 'https://studio.example'];

    // 1. Initial form fill
    $this->withHeaders($headers)->postJson($widgetUrl, [
        'name' => 'Vikas Kumar',
        'email' => 'vikas.primary@example.test',
        'phone' => '+91 88516 54720',
        'source' => 'meta',
        'consent' => '1',
        'request_key' => (string) Str::uuid(),
        'answers' => ['field_1' => '3BHK Modular'],
    ])->assertCreated()->assertJsonMissingPath('lead');
    $leadId1 = DB::table('leads')->where('id', DB::table('lead_activity')->where('tenant_id', $tenantId)->where('kind', 'widget.submitted')->orderByDesc('id')->value('lead_id'))->value('public_id');

    // 2. Exact duplicate form fill -> no duplicate row, count becomes 2
    $this->withHeaders($headers)->postJson($widgetUrl, [
        'name' => 'Vikas Kumar',
        'email' => 'vikas.primary@example.test',
        'phone' => '08851654720',
        'source' => 'meta',
        'consent' => '1',
        'request_key' => (string) Str::uuid(),
        'answers' => ['field_1' => '3BHK Modular + Ceiling'],
    ])->assertCreated()->assertJsonMissingPath('lead');
    $leadId2 = DB::table('leads')->where('id', DB::table('lead_activity')->where('tenant_id', $tenantId)->where('kind', 'widget.submitted')->orderByDesc('id')->value('lead_id'))->value('public_id');

    expect($leadId2)->toBe($leadId1)
        ->and(DB::table('leads')->where('tenant_id', $tenantId)->count())->toBe(1);

    // 3. Same phone number, different email -> count becomes 3 & alternate email saved
    $this->withHeaders($headers)->postJson($widgetUrl, [
        'name' => 'Vikas Kumar',
        'email' => 'vikas.office@example.test',
        'phone' => '8851654720',
        'source' => 'google_ads',
        'consent' => '1',
        'request_key' => (string) Str::uuid(),
        'answers' => ['field_1' => 'Office address update'],
    ])->assertCreated()->assertJsonMissingPath('lead');
    $leadId3 = DB::table('leads')->where('id', DB::table('lead_activity')->where('tenant_id', $tenantId)->where('kind', 'widget.submitted')->orderByDesc('id')->value('lead_id'))->value('public_id');

    expect($leadId3)->toBe($leadId1);

    // 4. Same email (even matching the saved alternate email!), different phone number -> count becomes 4 & alternate phone saved
    $this->withHeaders($headers)->postJson($widgetUrl, [
        'name' => 'Vikas Kumar',
        'email' => 'vikas.primary@example.test',
        'phone' => '+919953359950',
        'source' => 'organic_website',
        'consent' => '1',
        'request_key' => (string) Str::uuid(),
        'answers' => ['field_1' => 'Alternate mobile'],
    ])->assertCreated()->assertJsonMissingPath('lead');
    $leadId4 = DB::table('leads')->where('id', DB::table('lead_activity')->where('tenant_id', $tenantId)->where('kind', 'widget.submitted')->orderByDesc('id')->value('lead_id'))->value('public_id');

    expect($leadId4)->toBe($leadId1)
        ->and(DB::table('leads')->where('tenant_id', $tenantId)->count())->toBe(1);

    $row = DB::table('leads')->where('tenant_id', $tenantId)->where('public_id', $leadId1)->firstOrFail();
    expect((int) $row->submission_count)->toBe(4)
        ->and(json_decode((string) $row->alternate_emails, true))->toBe(['vikas.office@example.test'])
        ->and(json_decode((string) $row->alternate_phones, true))->toBe(['+919953359950']);

    // 5. Verify Leads directory UI columns, chips, hover quick actions, inline stage & quick remark
    $this->withCredentials();
    $this->signIntoPanel($company['user']);

    $indexHtml = $this->get('http://app.atelier.test/leads')
        ->assertOk()
        ->assertSee('Lead &amp; contact', false)
        ->assertSee('Owner')
        ->assertSee('Stage / status')
        ->assertSee('Follow-up')
        ->assertSee('Site visit')
        ->assertSee('Last worked')
        ->assertSee('Last remark')
        ->assertSee('Actions')
        ->assertDontSee('Priority')
        ->assertSee('Vikas Kumar')
        ->assertSee('>4</span>', false)
        ->assertSee('META')
        ->assertSee('+1 alt no.')
        ->assertSee('+1 alt email')
        ->assertSee('Copy phone number')
        ->assertSee('https://wa.me/918851654720', false)
        ->getContent();

    expect($indexHtml)->toContain('ld-hover-actions')
        ->toContain('lead-progress-dots')
        ->not->toContain('ld-avatar-box');

    // Searchable by alternate email & alternate phone
    $this->get('http://app.atelier.test/leads?search=vikas.office@example.test')
        ->assertOk()
        ->assertSee('Vikas Kumar');
    $this->get('http://app.atelier.test/leads?search=9953359950')
        ->assertOk()
        ->assertSee('Vikas Kumar');

    // Quick stage update from table
    $contactedStatus = DB::table('lead_statuses')->where('tenant_id', $tenantId)->where('code', 'contacted')->value('public_id');
    $this->patchJson('http://app.atelier.test/leads/'.$leadId1.'/quick-status', [
        'status' => $contactedStatus,
        'from_list' => true,
    ])->assertOk()->assertJsonPath('data.status', $contactedStatus);

    // Quick remark from table updates Last remark & Last worked
    $this->post('http://app.atelier.test/leads/'.$leadId1.'/conversations', [
        'request_key' => (string) Str::uuid(),
        'channel' => 'phone',
        'notes' => 'Client confirmed Saturday 11 AM floor plan review.',
        'from_list' => 1,
    ])->assertRedirect('http://app.atelier.test/leads?search=9953359950');

    $this->get('http://app.atelier.test/leads')
        ->assertOk()
        ->assertSee('Client confirmed Saturday 11 AM floor plan review.');

    // Detail page shows alternate phone & alternate email
    $this->followingRedirects()->get('http://app.atelier.test/leads/'.$leadId1)
        ->assertOk()
        ->assertSee('vikas.office@example.test')
        ->assertSee('+919953359950');
});

test('supports several site visits per lead one after another, and editing or rescheduling a visit across site-visits and lead views', function () {
    $this->travelTo(Carbon::parse('2026-12-20 12:00:00', 'Asia/Kolkata'));
    $company = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($company['user']);

    $leadId = $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Aarav Khanna',
        'phone' => '+919811223344',
        'email' => 'aarav@example.test',
        'source' => 'organic_website',
        'request_key' => (string) Str::uuid(),
        'intake' => ['property_address' => 'DLF Camellias, Sector 42, Gurgaon'],
    ])->assertCreated()->json('data.id');

    $memberId = DB::table('memberships')->where('tenant_id', $company['tenant']->id)->value('public_id');

    // 1. Schedule Visit #1 directly via /site-visits. A date that already passed is refused.
    $visit = [
        'lead' => $leadId,
        'location' => 'DLF Camellias, Tower B',
        'assignee' => $memberId,
        'notes' => 'Initial laser measurement',
        'return_to' => 'visits',
    ];
    $this->postJson('http://app.atelier.test/site-visits', $visit + ['starts_at' => '2026-12-18T11:00', 'request_key' => (string) Str::uuid()])
        ->assertUnprocessable()->assertJsonValidationErrors('starts_at');
    $v1Resp = $this->postJson('http://app.atelier.test/site-visits', $visit + ['starts_at' => '2026-12-21T11:00', 'request_key' => (string) Str::uuid()])->assertCreated();

    $visit1Id = $v1Resp->json('data.id');
    expect($v1Resp->json('data.visit_number'))->toBe(1);

    // 2. A lead has one open visit at a time: Visit #2 waits until Visit #1 is done.
    $second = [
        'lead' => $leadId,
        'starts_at' => '2026-12-26T15:30',
        'title' => 'Site visit #2 · Material & Laminate Sample Review',
        'location' => 'DLF Camellias, Tower B',
        'assignee' => $memberId,
        'notes' => 'Bring veneer & quartz samples',
        'return_to' => 'lead',
    ];
    $this->postJson('http://app.atelier.test/site-visits', $second + ['request_key' => (string) Str::uuid()])->assertUnprocessable();

    // 3. Reschedule Visit #1 twice (updating date/time, location, title & reschedule reason)
    $this->patchJson("http://app.atelier.test/site-visits/{$leadId}/{$visit1Id}", [
        'starts_at' => '2026-12-22T12:30',
        'title' => 'Site visit #1 · Full Floor Measurement',
        'location' => 'DLF Camellias, Penthouse 18A',
        'assignee' => $memberId,
        'reschedule_reason' => 'Client requested Saturday noon',
        'notes' => 'Bring laser meter & electrical checklist',
        'state' => 'open',
    ])->assertOk();

    $this->patchJson("http://app.atelier.test/site-visits/{$leadId}/{$visit1Id}", [
        'starts_at' => '2026-12-23T16:00',
        'title' => 'Site visit #1 · Full Floor Measurement',
        'location' => 'DLF Camellias, Penthouse 18A',
        'assignee' => $memberId,
        'reschedule_reason' => 'Society entry pass shifted to Sunday 4 PM',
        'notes' => 'Bring laser meter & electrical checklist',
        'state' => 'open',
    ])->assertOk();

    $v1Row = DB::table('lead_tasks')->where('tenant_id', $company['tenant']->id)->where('public_id', $visit1Id)->firstOrFail();
    expect((int) $v1Row->reschedule_count)->toBe(2)
        ->and($v1Row->previous_starts_at)->not->toBeNull()
        ->and($v1Row->reschedule_reason)->toBe('Society entry pass shifted to Sunday 4 PM');

    // 4. Verify /site-visits table, rescheduled filter & drawer fragment
    $this->get('http://app.atelier.test/site-visits?state=rescheduled')
        ->assertOk()
        ->assertSee('Aarav Khanna')
        ->assertSee('Rescheduled 2×')
        ->assertSee('DLF Camellias, Penthouse 18A');

    $this->get("http://app.atelier.test/site-visits/{$leadId}/{$visit1Id}/drawer?from=lead")
        ->assertOk()
        ->assertSee('Rescheduled 2×')
        ->assertSee('Previous slot:')
        ->assertSee('Save &amp; update visit', false);

    // 5. Verify Lead Detail (/leads/{lead}) shows the visit with its reschedules
    $this->followingRedirects()->get('http://app.atelier.test/leads/'.$leadId)
        ->assertOk()
        ->assertSee('Site visit #1 · Full Floor Measurement')
        ->assertSee('Rescheduled 2×');

    // 6. Visit #1 is done on site; only then Visit #2 can be scheduled for the same lead.
    $visit1Url = "http://app.atelier.test/site-visits/{$leadId}/{$visit1Id}";
    $this->confirmVisit($visit1Url);
    $this->postJson($visit1Url.'/workflow/start', ['gps_lat' => 28.4496, 'gps_lng' => 77.0998])->assertOk();
    $this->reachSite($visit1Url);
    $this->postJson($visit1Url.'/workflow/submit', ['boq_answer' => 'later', 'boq_follow_up_at' => '2026-12-28T11:00', 'remarks' => 'Measured, samples next', 'gps_lat' => 28.4496, 'gps_lng' => 77.0998])->assertOk();

    $v2Resp = $this->postJson('http://app.atelier.test/site-visits', $second + ['request_key' => (string) Str::uuid()])->assertCreated();
    expect($v2Resp->json('data.visit_number'))->toBe(2)
        ->and($v2Resp->json('data.id'))->not->toBe($visit1Id);

    // 7. Both visits of the lead are on record: one done, one open.
    $states = DB::table('lead_tasks')->where('tenant_id', $company['tenant']->id)->where('kind', 'site_visit')
        ->where('lead_id', DB::table('leads')->where('public_id', $leadId)->value('id'))->orderBy('id')->pluck('state')->all();
    expect($states)->toBe(['complete', 'open']);
    $this->get('http://app.atelier.test/leads')->assertOk()->assertSee('Aarav Khanna');
    $this->followingRedirects()->get('http://app.atelier.test/leads/'.$leadId)
        ->assertOk()
        ->assertSee('Site visit #1 · Full Floor Measurement')
        ->assertSee('Site visit #2 · Material &amp; Laminate Sample Review', false);
});

test('renders leads command bar with pill search, saved views, export menu, and toggle-reorder columns for actual table headers', function () {
    $company = $this->entitlementFixture(false);
    $this->withCredentials();
    $this->signIntoPanel($company['user']);

    $memberId = DB::table('memberships')->where('tenant_id', $company['tenant']->id)->value('public_id');

    $assignedLeadId = $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Meera Nair',
        'phone' => '+919822334455',
        'source' => 'meta',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    $this->patchJson("http://app.atelier.test/leads/{$assignedLeadId}/assign", [
        'assignee' => $memberId,
    ])->assertOk();

    $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Kabir Oberoi',
        'phone' => '+919833445566',
        'source' => 'google_ads',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated();

    $html = $this->get('http://app.atelier.test/leads')
        ->assertOk()
        ->assertSee('Search leads... ( / )')
        ->assertSee('Saved Views')
        ->assertSee('All Active')
        ->assertSee('My Leads')
        ->assertSee('Unassigned Pool')
        ->assertSee('Site Visit Scheduled')
        ->assertSee('Follow-up Overdue')
        ->assertSee('Proposal Sent')
        ->assertSee('Export current view')
        ->assertSee('Toggle &amp; Reorder Columns', false)
        ->assertSee('8/8')
        ->assertSee('Drag rows to reorder columns')
        ->assertSee('FIXED')
        ->getContent();

    expect($html)->toContain('data-lead-col-toggle="owner"')
        ->toContain('data-lead-col-toggle="stage"')
        ->toContain('data-lead-col-toggle="followup"')
        ->toContain('data-lead-col-toggle="visit"')
        ->toContain('data-lead-col-toggle="worked"')
        ->toContain('data-lead-col-toggle="remark"')
        ->toContain('data-lead-col="actions"')
        ->toContain('data-ld-cselect="stage"')
        ->toContain('data-ld-cselect="owner"')
        ->not->toContain('data-lead-col-toggle="actions"')
        ->not->toContain('data-lead-col-toggle="priority"');

    // Saved View filtering: My Leads vs Unassigned Pool
    $this->get('http://app.atelier.test/leads?view=my')
        ->assertOk()
        ->assertSee('Meera Nair')
        ->assertDontSee('Kabir Oberoi');

    $this->get('http://app.atelier.test/leads?view=unassigned')
        ->assertOk()
        ->assertSee('Kabir Oberoi')
        ->assertDontSee('Meera Nair');

    // Export current view respects active Saved View
    $csv = $this->get('http://app.atelier.test/leads/export.csv?view=my')
        ->assertOk()
        ->assertDownload('leads.csv')
        ->streamedContent();
    expect($csv)->toContain('Meera Nair')->not->toContain('Kabir Oberoi');
});

test('tracks chronological call attempts with status chips, hover remark log next to source badge, and call drawer history', function () {
    $company = $this->entitlementFixture(false);
    $this->withCredentials();
    $this->signIntoPanel($company['user']);

    $leadId = $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Siddharth Malhotra',
        'phone' => '+919844556677',
        'source' => 'manual',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    // Before calling: shows MANUAL + 0 calls chip
    $this->get('http://app.atelier.test/leads')
        ->assertOk()
        ->assertSee('Siddharth Malhotra')
        ->assertSee('MANUAL')
        ->assertSee('0 calls');

    // Attempt #1: Not Picked
    $this->post("http://app.atelier.test/leads/{$leadId}/call-outcome", [
        'form' => 'call-outcome',
        'from_page' => 'leads',
        'connection' => 'Not connected',
        'disposition' => 'Not Picked',
        'follow_up_preset' => '2h',
        'notes' => '1st call not picked — phone rang out.',
        'request_key' => (string) Str::uuid(),
    ])->assertRedirect();

    $this->get('http://app.atelier.test/leads')
        ->assertOk()
        ->assertSee('1 call · Not Picked')
        ->assertSee('1st Call · Not Picked')
        ->assertSee('1st call not picked — phone rang out.');

    // Attempt #2: Follow-up requested after 2 hours
    $this->post("http://app.atelier.test/leads/{$leadId}/call-outcome", [
        'form' => 'call-outcome',
        'from_page' => 'leads',
        'connection' => 'Connected',
        'disposition' => 'Call Back Later',
        'follow_up_preset' => '2h',
        'notes' => 'In meeting — asked to call back after 2 hours.',
        'request_key' => (string) Str::uuid(),
    ])->assertRedirect();

    $this->get('http://app.atelier.test/leads')
        ->assertOk()
        ->assertSee('2 calls · Call in 2h')
        ->assertSee('2nd Call · Follow-up · Call after 2 hours')
        ->assertSee('In meeting — asked to call back after 2 hours.');

    // Attempt #3: Follow-up requested after 2 days
    $this->post("http://app.atelier.test/leads/{$leadId}/call-outcome", [
        'form' => 'call-outcome',
        'from_page' => 'leads',
        'connection' => 'Connected',
        'disposition' => 'Call Back Later',
        'follow_up_preset' => '2d',
        'notes' => 'Travelling — asked to call after 2 days.',
        'request_key' => (string) Str::uuid(),
    ])->assertRedirect();

    $this->get('http://app.atelier.test/leads')
        ->assertOk()
        ->assertSee('3 calls · Call in 2d')
        ->assertSee('Call Attempts (3)')
        ->assertSee('3rd Call · Follow-up · Call after 2 days')
        ->assertSee('Travelling — asked to call after 2 days.');

    // Call outcome offcanvas drawer renders clean 3-step UI with Attempt #4 + collapsible Previous calls (3)
    $this->get("http://app.atelier.test/leads/{$leadId}/call-outcome?from=leads")
        ->assertOk()
        ->assertSee('Attempt #4')
        ->assertSee('Previous calls (3)')
        ->assertSee('1st Call · Not Picked')
        ->assertSee('2nd Call · Follow-up · Call after 2 hours')
        ->assertSee('3rd Call · Follow-up · Call after 2 days')
        ->assertSee('1. Call status')
        ->assertSee('2. Next follow-up')
        ->assertSee('3. Call remark')
        ->assertSee('Save call log');

    // Attempt #4: Picked (Interested)
    $this->post("http://app.atelier.test/leads/{$leadId}/call-outcome", [
        'form' => 'call-outcome',
        'from_page' => 'leads',
        'connection' => 'Connected',
        'disposition' => 'Interested',
        'follow_up_preset' => 'tomorrow',
        'notes' => 'Picked — shared 3BHK interior scope & floor plan.',
        'request_key' => (string) Str::uuid(),
    ])->assertRedirect();

    $this->get('http://app.atelier.test/leads')
        ->assertOk()
        ->assertSee('4 calls · Picked')
        ->assertSee('4th Call · Picked · Interested');

    // Attempt #5: Rejected (Not Interested)
    $this->post("http://app.atelier.test/leads/{$leadId}/call-outcome", [
        'form' => 'call-outcome',
        'from_page' => 'leads',
        'connection' => 'Connected',
        'disposition' => 'Not Interested',
        'follow_up_preset' => 'none',
        'notes' => 'Rejected — postponed renovation.',
        'request_key' => (string) Str::uuid(),
    ])->assertRedirect();

    $this->get('http://app.atelier.test/leads')
        ->assertOk()
        ->assertSee('5 calls · Rejected')
        ->assertSee('5th Call · Rejected · Not Interested');
});

test('enforces admin-only site visit reassignment, coworker request-approval on behalf of lead owner, and syncs Google Map coordinates from questionnaire and visit picker', function () {
    $this->travelTo(Carbon::parse('2026-12-20 12:00:00', 'Asia/Kolkata'));
    $company = $this->entitlementFixture();
    $this->withCredentials();

    $rahulUser = User::factory()->create(['name' => 'Rahul Verma', 'password' => 'acceptance-test-passphrase']);
    $rahulMemberId = (string) Str::ulid();
    DB::table('memberships')->insert([
        'public_id' => $rahulMemberId,
        'tenant_id' => $company['tenant']->id,
        'user_id' => $rahulUser->id,
        'role' => 'sales',
        'status' => 'active',
    ]);

    $amitUser = User::factory()->create(['name' => 'Amit Kapoor', 'password' => 'acceptance-test-passphrase']);
    $amitMemberId = (string) Str::ulid();
    DB::table('memberships')->insert([
        'public_id' => $amitMemberId,
        'tenant_id' => $company['tenant']->id,
        'user_id' => $amitUser->id,
        'role' => 'site_visitor',
        'status' => 'active',
    ]);

    // Visits are done by Site Visitors: Vinod holds the visit and asks for Amit to take it over.
    $vinodUser = User::factory()->create(['name' => 'Vinod Rao', 'password' => 'acceptance-test-passphrase']);
    $vinodMemberId = (string) Str::ulid();
    DB::table('memberships')->insert([
        'public_id' => $vinodMemberId,
        'tenant_id' => $company['tenant']->id,
        'user_id' => $vinodUser->id,
        'role' => 'site_visitor',
        'status' => 'active',
    ]);

    // 1. Admin creates lead assigned to Rahul & shares Brief questionnaire (which now includes location map field)
    $this->signIntoPanel($company['user']);

    $leadId = $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Vikramaditya Singh',
        'phone' => '+919855667788',
        'source' => 'manual',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    $this->patchJson("http://app.atelier.test/leads/{$leadId}/assign", [
        'assignee' => $rahulMemberId,
    ])->assertOk();

    // Verify location geocoding endpoints on both workspace and forms hosts
    $this->getJson('http://app.atelier.test/location/search?q=Civil+Lines+Prayagraj')
        ->assertOk()
        ->assertJsonStructure(['results' => [['label', 'lat', 'lng']]]);
    $this->getJson('http://forms.atelier.test/location/reverse?lat=28.449600&lng=77.099800')
        ->assertOk()
        ->assertJsonPath('lat', 28.4496)
        ->assertJsonPath('lng', 77.0998);

    $this->resumeWorkspaceRequests();

    // 2. Client opens Brief questionnaire, sees location field, and submits pinned site address + GPS coordinates
    $qLink = $this->postJson("http://app.atelier.test/api/v1/leads/{$leadId}/call-outcome", [
        'outcome' => 'connected',
        'questionnaire' => 'brief',
        'request_key' => (string) Str::uuid(),
    ])->assertOk()->json('url');

    $shareId = basename((string) parse_url($qLink, PHP_URL_PATH));
    $qToken = (string) parse_url($qLink, PHP_URL_FRAGMENT);

    $fieldsRes = $this->withHeaders(['Origin' => 'http://forms.atelier.test'])
        ->postJson("http://forms.atelier.test/q/{$shareId}/fields", ['token' => $qToken])
        ->assertOk()
        ->json('fields');
    expect(collect($fieldsRes)->firstWhere('type', 'location'))->not->toBeNull();

    $this->withHeaders(['Origin' => 'http://forms.atelier.test'])
        ->postJson("http://forms.atelier.test/q/{$shareId}/answers", [
            'token' => $qToken,
            'answers' => [
                'field_1' => 'Full 4BHK Villa interiors',
                'field_2' => 'Independent Villa',
                'field_3' => '35 Lakh',
                'field_4' => '18A DLF Camellias, Sector 42, Gurugram [28.449600, 77.099800]',
            ],
        ])->assertOk();

    // Verify coordinates auto-synced into Lead intake & Google Map link appears on Lead Detail Requirements tab
    $leadRow = DB::table('leads')->where('tenant_id', $company['tenant']->id)->where('public_id', $leadId)->firstOrFail();
    $syncedIntake = json_decode((string) $leadRow->intake, true);
    expect($syncedIntake['property_address'])->toBe('18A DLF Camellias, Sector 42, Gurugram')
        ->and((float) $syncedIntake['property_lat'])->toBe(28.4496)
        ->and((float) $syncedIntake['property_lng'])->toBe(77.0998);

    $this->followingRedirects()->get("http://app.atelier.test/leads/{$leadId}?tab=requirements")
        ->assertOk()
        ->assertSee('18A DLF Camellias, Sector 42, Gurugram');

    // 3. Admin schedules Site Visit #1 assigned to Lead Owner (Rahul) with Google Map coordinates
    $visitId = $this->postJson('http://app.atelier.test/site-visits', [
        'lead' => $leadId,
        'starts_at' => '2026-12-24T11:00',
        'location' => '18A DLF Camellias, Sector 42, Gurugram',
        'location_lat' => 28.4496,
        'location_lng' => 77.0998,
        'assignee' => $vinodMemberId,
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    // 4. Coworker Rahul signs in: cannot directly assign/reassign to Amit (403), submits reassignment request to Admin
    $this->signIntoPanel($vinodUser);

    $this->get('http://app.atelier.test/site-visits?state=mine')
        ->assertOk()
        ->assertSee('Vikramaditya Singh')
        ->assertSee('Vinod Rao');

    // Direct coworker assignment at creation to someone else is blocked (403)
    $this->postJson('http://app.atelier.test/site-visits', [
        'lead' => $leadId,
        'starts_at' => '2026-12-26T15:00',
        'location' => '18A DLF Camellias',
        'assignee' => $amitMemberId,
        'request_key' => (string) Str::uuid(),
    ])->assertForbidden();

    // Direct coworker reassignment on existing visit is blocked (403)
    $this->patchJson("http://app.atelier.test/site-visits/{$leadId}/{$visitId}", [
        'starts_at' => '2026-12-24T11:00',
        'location' => '18A DLF Camellias, Sector 42, Gurugram',
        'assignee' => $amitMemberId,
        'state' => 'open',
    ])->assertForbidden();

    // Coworker cannot review/approve requests (403)
    $this->postJson("http://app.atelier.test/site-visits/{$leadId}/{$visitId}/reassign-review", [
        'decision' => 'approve',
        'assignee' => $amitMemberId,
    ])->assertForbidden();

    // Coworker sends reassignment request to Admin
    $this->postJson("http://app.atelier.test/site-visits/{$leadId}/{$visitId}/reassign-request", [
        'requested_assignee' => $amitMemberId,
        'reason' => 'Unavailable on 24 Dec — please assign Amit on my behalf',
    ])->assertOk()->assertJsonPath('requested', true);

    // 5. Admin signs in, sees pending request on /site-visits?state=requests & drawer, and approves
    $this->signIntoPanel($company['user']);

    $this->get('http://app.atelier.test/site-visits?state=requests')
        ->assertOk()
        ->assertSee('Vikramaditya Singh')
        ->assertSee('Reassign requested → Amit Kapoor');

    $this->get("http://app.atelier.test/site-visits/{$leadId}/{$visitId}/drawer?from=visits")
        ->assertOk()
        ->assertSee('Reassignment requested by Vinod Rao')
        ->assertSee('Unavailable on 24 Dec — please assign Amit on my behalf')
        ->assertSee('Approve &amp; assign', false)
        ->assertSee('Site address')
        ->assertDontSee('data-loc-picker', false);

    $this->postJson("http://app.atelier.test/site-visits/{$leadId}/{$visitId}/reassign-review", [
        'decision' => 'approve',
        'assignee' => $amitMemberId,
    ])->assertOk()->assertJsonPath('decision', 'approve');

    // The visit is Amit's now, the request is closed, and the visit stays on behalf of the lead's handler (Rahul).
    $moved = DB::table('lead_tasks')->where('tenant_id', $company['tenant']->id)->where('public_id', $visitId)->firstOrFail();
    $memberKey = fn (string $publicId): int => (int) DB::table('memberships')->where('public_id', $publicId)->value('id');
    expect((int) $moved->assignee_id)->toBe($memberKey($amitMemberId))
        ->and($moved->reassign_request_state)->toBe('approved')
        ->and((int) $moved->on_behalf_of_id)->toBe($memberKey($rahulMemberId));

    // 6. Substitute coworker Amit signs in and sees the visit in HIS My visits
    $this->signIntoPanel($amitUser);

    $this->get('http://app.atelier.test/site-visits?state=mine')
        ->assertOk()
        ->assertSee('Vikramaditya Singh')
        ->assertSee('Amit Kapoor');
    // The pinned site coordinates stay on the visit through the hand-over.
    expect((float) $moved->location_lat)->toBe(28.4496)->and((float) $moved->location_lng)->toBe(77.0998);
});

test('keeps Add New Lead drawer slim for quick capture, shifts full property and map profile to Lead Detail, and supports Unassigned in Aura Smart Fill', function () {
    $company = $this->entitlementFixture(false);
    $this->withCredentials();
    $this->signIntoPanel($company['user']);

    // 1. Add New Lead drawer on /leads is compact without heavy property/attribution clutter
    $leadsHtml = $this->get('http://app.atelier.test/leads')
        ->assertOk()
        ->assertSee('WhatsApp number (optional)')
        ->assertSee('Quick note / requirement (optional)')
        ->assertDontSee('Attribution identifiers')
        ->assertDontSee('Customer permission to contact has been recorded')
        ->getContent();
    expect($leadsHtml)->not->toContain('name="intake[assignee]"');

    // 2. Aura Smart Fill parser preserves empty-string "" option ("Unassigned")
    $aiActions = app(AiWorkspaceActions::class);
    $parsed = $aiActions->parseAutofillResponse(
        '{"summary":"Set Rohit unassigned","values":{"name":"Rohit","assignee":"","source":"facebook"}}',
        [
            ['name' => 'name', 'type' => 'text'],
            ['name' => 'assignee', 'type' => 'select', 'options' => [['value' => '', 'text' => 'Unassigned'], ['value' => '01JXYZ', 'text' => 'Ankit Yadav']]],
            ['name' => 'source', 'type' => 'select', 'options' => [['value' => 'facebook', 'text' => 'Facebook']]],
        ]
    );
    expect($parsed['values'])->toMatchArray(['name' => 'Rohit', 'assignee' => '', 'source' => 'facebook']);

    // 3. Create slim manual lead & enrich full property + map profile on Lead Detail
    $leadId = $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Rohit Sharma',
        'phone' => '7894561330',
        'email' => 'rohit@example.test',
        'source' => 'facebook',
        'intake' => ['whatsapp' => '9519253748'],
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    $this->patchJson("http://app.atelier.test/leads/{$leadId}/profile", [
        'name' => 'Rohit Sharma',
        'phone' => '7894561330',
        'email' => 'rohit@example.test',
        'source' => 'facebook',
        'revision' => 1,
        'requirements' => '3BHK modular kitchen, wardrobes & false ceiling',
        'campaign_id' => 'FB-DEC-2026',
        'intake' => [
            'whatsapp' => '9519253748',
            'service' => 'Full Home Interior',
            'property_type' => '3BHK Apartment',
            'property_area' => '1850',
            'budget' => '1450000',
            'city' => 'Noida',
            'property_address' => 'ATS Pristine, Sector 150, Noida',
            'property_lat' => '28.438900',
            'property_lng' => '77.487200',
            'internal_notes' => 'Possession ready next month',
            'contact_permission' => 'recorded',
        ],
    ])->assertOk();

    $this->followingRedirects()->get("http://app.atelier.test/leads/{$leadId}")
        ->assertOk()
        ->assertSee('Lead &amp; property profile', false)
        ->assertSee('Edit profile')
        ->assertSee('Full Home Interior')
        ->assertSee('3BHK Apartment')
        ->assertSee('1850 sq.ft')
        ->assertSee('₹14,50,000')
        ->assertSee('ATS Pristine, Sector 150, Noida')
        ->assertSee('FB-DEC-2026');
});

test('serves fast partial AJAX table results, saved view counts, and live search filtering without full layout reload', function () {
    $company = $this->entitlementFixture(false);
    $this->withCredentials();
    $this->signIntoPanel($company['user']);

    $ownerMemberPublicId = (string) DB::table('memberships')
        ->where('tenant_id', $company['tenant']->id)
        ->where('user_id', $company['user']->id)
        ->value('public_id');

    $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Aarav Assigned Villa',
        'phone' => '9811001100',
        'email' => 'aarav@example.test',
        'source' => 'meta',
        'assignee' => $ownerMemberPublicId,
        'request_key' => (string) Str::uuid(),
    ])->assertCreated();

    $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Kabir Unassigned Duplex',
        'phone' => '9822002200',
        'email' => 'kabir@example.test',
        'source' => 'facebook',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated();

    // 1. Saved View: Unassigned Pool via X-Lead-Table-Ajax: 1
    $ajaxUnassigned = $this->withHeaders([
        'Accept' => 'application/json',
        'X-Lead-Table-Ajax' => '1',
    ])->get('http://app.atelier.test/leads?view=unassigned')
        ->assertOk()
        ->assertJsonPath('active_view', 'unassigned')
        ->assertJsonPath('active_view_label', 'Unassigned Pool')
        ->assertJsonPath('total', 1)
        ->json();

    expect($ajaxUnassigned['html'])->toContain('data-lead-ajax-results')
        ->toContain('Kabir Unassigned Duplex')
        ->not->toContain('Aarav Assigned Villa')
        ->not->toContain('<!DOCTYPE html>');
    expect($ajaxUnassigned['saved_views']['all']['count'])->toBe(2);
    expect($ajaxUnassigned['saved_views']['my']['count'])->toBe(1);
    expect($ajaxUnassigned['saved_views']['unassigned']['count'])->toBe(1);
    expect($ajaxUnassigned['export_current_url'])->toContain('/leads/export.csv?view=unassigned');

    // 2. Live Search + Saved View My Leads via X-Lead-Table-Ajax: 1
    $ajaxSearch = $this->withHeaders([
        'Accept' => 'application/json',
        'X-Lead-Table-Ajax' => '1',
    ])->get('http://app.atelier.test/leads?view=my&search=Aarav')
        ->assertOk()
        ->assertJsonPath('active_view', 'my')
        ->assertJsonPath('total', 1)
        ->json();

    expect($ajaxSearch['html'])->toContain('Aarav Assigned Villa')
        ->not->toContain('Kabir Unassigned Duplex');
    expect($ajaxSearch['export_current_url'])->toContain('search=Aarav');

    // 3. Export CSV includes complete CRM table headers & IST columns matching active view/search
    $this->flushHeaders();
    $csvContent = $this->get('http://app.atelier.test/leads/export.csv?view=my&search=Aarav')
        ->assertOk()
        ->assertDownload('leads.csv')
        ->streamedContent();

    expect($csvContent)->toContain('"Lead Name",Phone,WhatsApp')
        ->toContain('Owner,"Stage / Status","Follow-up (IST)","Site Visit (IST)","Site Visit Status","Last Worked (IST)","Last Remark","Submitted At (IST)"')
        ->toContain('Aarav Assigned Villa')
        ->not->toContain('Kabir Unassigned Duplex');

    // 4. Normal JSON API (/api/v1/leads) remains completely unaffected
    $this->getJson('http://app.atelier.test/api/v1/leads')
        ->assertOk()
        ->assertJsonStructure(['data', 'pagination', 'options', 'statuses']);
});

test('can archive and restore leads from row actions and saved views with strict tenant isolation', function () {
    $company = $this->entitlementFixture(false);
    $otherCompany = $this->entitlementFixture(false);

    $this->withCredentials();
    $this->signIntoPanel($company['user']);

    $leadId = $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Riya Archive Test',
        'phone' => '+919844556677',
        'source' => 'organic_website',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    $activeId = $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Siddharth Active Lead',
        'phone' => '+919855667788',
        'source' => 'manual',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    $this->get('http://app.atelier.test/leads')
        ->assertOk()
        ->assertSee('Riya Archive Test')
        ->assertSee('Archive lead')
        ->assertSee('Saved Views')
        ->assertSee('Archived');

    // Archive Riya
    $this->followingRedirects()
        ->from('http://app.atelier.test/leads')
        ->patch("http://app.atelier.test/leads/{$leadId}/archive")
        ->assertOk()
        ->assertSee('Lead moved to Archived.');

    // Excluded from default /leads, present in ?view=archived
    $this->get('http://app.atelier.test/leads')
        ->assertOk()
        ->assertDontSee('Riya Archive Test')
        ->assertSee('Siddharth Active Lead');

    $archiveResp = $this->get('http://app.atelier.test/archive')
        ->assertOk()
        ->assertSee('Riya Archive Test')
        ->assertSee('Restore lead')
        ->assertDontSee('Siddharth Active Lead');

    expect($archiveResp->getContent())
        ->toMatch('/href="http:\/\/app\.atelier\.test\/archive"\s+aria-current="page"/')
        ->not->toMatch('/href="http:\/\/app\.atelier\.test\/leads"\s+aria-current="page"/');

    $ajaxArchived = $this->withHeaders([
        'Accept' => 'application/json',
        'X-Lead-Table-Ajax' => '1',
    ])->get('http://app.atelier.test/leads?view=archived')
        ->assertOk()
        ->assertJsonPath('active_view', 'archived')
        ->assertJsonPath('active_view_label', 'Archived')
        ->assertJsonPath('total', 1)
        ->json();

    expect($ajaxArchived['html'])->toContain('Riya Archive Test')
        ->toContain('ARCHIVED')
        ->toContain('Restore lead')
        ->not->toContain('Siddharth Active Lead');
    expect($ajaxArchived['saved_views']['all']['count'])->toBe(1);
    expect($ajaxArchived['saved_views']['archived']['count'])->toBe(1);

    // Lead detail page reflects Archived state and Restore action
    $this->flushHeaders();
    $this->followingRedirects()->get("http://app.atelier.test/leads/{$leadId}")
        ->assertOk()
        ->assertSee('Archived')
        ->assertSee('Restore lead')
        ->assertSee('Lead archived');

    // Restore Riya back to active directory
    $this->followingRedirects()
        ->from('http://app.atelier.test/leads?view=archived')
        ->patch("http://app.atelier.test/leads/{$leadId}/restore")
        ->assertOk()
        ->assertSee('Lead restored to active list.');

    $this->get('http://app.atelier.test/leads')
        ->assertOk()
        ->assertSee('Riya Archive Test')
        ->assertSee('Siddharth Active Lead');

    // Cross-tenant archive attempt must fail closed with 404
    $this->signIntoPanel($otherCompany['user']);
    $this->patchJson("http://app.atelier.test/leads/{$activeId}/archive")
        ->assertNotFound();
});
