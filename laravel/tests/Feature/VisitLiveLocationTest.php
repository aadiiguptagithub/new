<?php

// Phase 4 · live location and the GPS check of a site visit.
//   1. The site pin is read from the address text (coordinates, or the location link a client sends).
//   2. Reached Site far from the pin asks the visitor why and marks the visit red for the reviewer. It never blocks.
//   3. From Start to Final Submit the phone of the visitor on the visit reports where it is, one point per ~5 minutes.
//   4. Whoever assigns or reviews visits reads the path and the "last seen"; nobody else does.
//   5. Points are removed after 30 days, and go with their visit, lead and company.

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadWork;
use App\Domain\Crm\SiteCoordinates;
use App\Domain\Crm\SiteVisitWorkflow;
use App\Domain\Crm\VisitTrail;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Tenancy\Actions\AvailableMemberships;
use App\Domain\Tenancy\Actions\ManageCompanies;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\WorkflowAlerts;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const TRAIL_APP = 'http://app.atelier.test';
const TRAIL_SITE = [25.4359, 81.8464];
const TRAIL_PINNED = 'Plot 12, Civil Lines 25.4359, 81.8464';
const TRAIL_PLAIN = 'Plot 12, Civil Lines';

/**
 * A studio with owner, mona (Manager), sara (Sales), lila (Site Visitor Lead), vik + vani (Site Visitor),
 * esha (Estimator) and vera (Viewer).
 *
 * @return array<string, mixed>
 */
function trailStudio(TestCase $test): array
{
    $fixture = (fn () => $this->entitlementFixture())->call($test);
    $tenant = (int) $fixture['tenant']->id;
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['site_visit' => true, 'automation_level' => 'standard']);
    $ownerMember = DB::table('memberships')->where('tenant_id', $tenant)->where('user_id', $fixture['user']->id)->first(['id', 'public_id']);
    $studio = ['tenant' => $tenant, 'fixture' => $fixture,
        'owner' => (object) ['id' => $ownerMember->id, 'public_id' => $ownerMember->public_id, 'user' => $fixture['user']]];
    $roles = ['mona' => ['manager', 'Mona Manager'], 'sara' => ['sales', 'Sara Sales'], 'lila' => ['site_visitor_lead', 'Lila Lead'],
        'vik' => ['site_visitor', 'Vik Visitor'], 'vani' => ['site_visitor', 'Vani Visitor'],
        'esha' => ['estimator', 'Esha Estimator'], 'vera' => ['viewer', 'Vera Viewer']];
    foreach ($roles as $key => [$role, $name]) {
        $user = User::factory()->create(['name' => $name, 'password' => 'acceptance-test-passphrase']);
        $publicId = (string) Str::ulid();
        $id = DB::table('memberships')->insertGetId([
            'public_id' => $publicId, 'tenant_id' => $tenant, 'user_id' => $user->id, 'role' => $role,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $studio[$key] = (object) ['id' => $id, 'public_id' => $publicId, 'user' => $user];
    }
    $test->withCredentials();
    $test->withoutMiddleware(ThrottleRequests::class);

    return $studio;
}

function trailAs(TestCase $test, array $studio, string $who): void
{
    (fn () => $this->signIntoPanel($studio[$who]->user))->call($test);
}

/** A lead handled by Sara with a site visit for $visitor at $location. */
function trailVisit(array $studio, string $name, string $location = TRAIL_PINNED, string $visitor = 'vik'): object
{
    app(TenantContext::class)->set($studio['tenant']);
    $lead = app(LeadDirectory::class)->record(
        ['name' => $name, 'source' => 'manual', 'phone' => '+9197'.random_int(10000000, 99999999), 'assignee_id' => $studio['sara']->id],
        'manual:'.Str::uuid(), $studio['sara']->user->id,
    );
    app(LeadWork::class)->schedule($lead->public_id, [
        'kind' => 'site_visit', 'starts_at' => now('Asia/Kolkata')->addDay()->setTime(11, 0)->utc()->toDateTimeString(),
        'assignee' => $studio[$visitor]->public_id, 'location' => $location, 'request_key' => (string) Str::uuid(),
    ], $studio['lila']->user->id);
    app(TenantContext::class)->clear();
    $visit = DB::table('lead_tasks')->where('lead_id', $lead->id)->where('kind', 'site_visit')->orderByDesc('id')->firstOrFail();
    $visit->lead = $lead;
    $visit->url = TRAIL_APP.'/site-visits/'.$lead->public_id.'/'.$visit->public_id;

    return $visit;
}

/** GPS $meters north of the site pin, as the phone sends it. */
function trailGps(float $meters = 0, ?int $accuracy = 10): array
{
    return ['gps_lat' => round(TRAIL_SITE[0] + $meters / 111194.93, 7), 'gps_lng' => TRAIL_SITE[1]] + ($accuracy === null ? [] : ['gps_accuracy' => $accuracy]);
}

function trailStep(TestCase $test, array $studio, object $visit, string $step, array $data = [], string $as = 'vik'): TestResponse
{
    trailAs($test, $studio, $as);

    return $test->postJson($visit->url.'/workflow/'.$step, $data);
}

/** Takes the visit up to $upTo: confirmed, started, reached or submitted. */
function trailAdvance(TestCase $test, array $studio, object $visit, string $upTo, string $as = 'vik'): void
{
    trailStep($test, $studio, $visit, 'confirm', ['confirm_status' => 'confirmed', 'confirm_method' => 'call'], $as)->assertOk();
    if ($upTo === 'confirmed') {
        return;
    }
    trailStep($test, $studio, $visit, 'start', trailGps(3000), $as)->assertOk();
    if ($upTo === 'started') {
        return;
    }
    trailStep($test, $studio, $visit, 'reach', trailGps(20), $as)->assertOk();
    if ($upTo === 'reached') {
        return;
    }
    trailStep($test, $studio, $visit, 'submit', trailGps(25) + ['boq_answer' => 'yes'], $as)->assertOk();
}

function trailSend(TestCase $test, array $studio, object $visit, array $gps, string $as = 'vik'): TestResponse
{
    trailAs($test, $studio, $as);

    return $test->postJson($visit->url.'/location', $gps);
}

/** @return list<string> the sources of the points kept for a visit, oldest first */
function trailSources(object $visit): array
{
    return DB::table('site_visit_locations')->where('task_id', $visit->id)->orderBy('id')->pluck('source')->all();
}

function trailReached(object $visit): ?array
{
    $report = json_decode((string) DB::table('lead_tasks')->where('id', $visit->id)->value('visit_report'), true) ?: [];

    return $report['reached_location'] ?? null;
}

function trailPoint(array $studio, object $visit, string $age, string $source = 'track'): int
{
    return DB::table('site_visit_locations')->insertGetId([
        'tenant_id' => $studio['tenant'], 'task_id' => $visit->id, 'member_id' => $studio['vik']->id,
        'lat' => TRAIL_SITE[0], 'lng' => TRAIL_SITE[1], 'accuracy_m' => 12, 'source' => $source, 'recorded_at' => now()->sub($age),
    ]);
}

// ---------------------------------------------------------------------------------------------------------------
// 1. The site pin comes from the address text
// ---------------------------------------------------------------------------------------------------------------

test('the site pin is read from what is typed as the address', function (?string $text, ?array $pin) {
    expect(SiteCoordinates::fromText($text))->toBe($pin);
})->with([
    'location link a client sends on WhatsApp' => ['https://maps.google.com/?q=28.6139,77.2090', [28.6139, 77.209]],
    'address followed by coordinates' => ['Plot 12, Civil Lines 25.4359, 81.8464', [25.4359, 81.8464]],
    'coordinates without a space' => ['25.4359,81.8464', [25.4359, 81.8464]],
    'Google Maps place link: the pinned place wins over the map centre' => ['https://www.google.com/maps/place/Civil+Lines/@25.4500000,81.8300000,15z/data=!3m1!4b1!4m6!3m5!1s0x0:0x0!8m2!3d25.4359!4d81.8464', [25.4359, 81.8464]],
    'Google Maps link with only the map centre' => ['https://www.google.com/maps/@25.4359,81.8464,17z', [25.4359, 81.8464]],
    'link with an encoded comma' => ['https://www.google.com/maps/search/?api=1&query=25.4359%2C81.8464', [25.4359, 81.8464]],
    'directions link' => ['https://maps.google.com/maps?daddr=25.4359,81.8464', [25.4359, 81.8464]],
    'address text and a link together' => ['Flat 4B, Tower 3 https://maps.google.com/?q=25.4359,81.8464', [25.4359, 81.8464]],
    'south and west of zero' => ['-33.8688, -70.6693', [-33.8688, -70.6693]],
    'seven decimals are kept' => ['25.4358123, 81.8463987', [25.4358123, 81.8463987]],
    'address in words only' => ['Plot 12, Civil Lines, Prayagraj', null],
    'flat and floor numbers are not coordinates' => ['Flat 12, 4th floor, Tower 3, Sector 45', null],
    'numbers with too few decimals' => ['25.4, 81.8', null],
    'a short link carries no coordinates' => ['https://maps.app.goo.gl/AbCd1234XyZ', null],
    'latitude out of range' => ['128.6139, 77.2090', null],
    'longitude out of range' => ['28.6139, 277.2090', null],
    'zero, zero is nobody\'s site' => ['0.0000, 0.0000', null],
    'empty text' => ['   ', null],
    'no text' => [null, null],
]);

test('a visit gets its pin when it is booked, and loses or changes it with its address', function () {
    $studio = trailStudio($this);
    $pinned = trailVisit($studio, 'Pin Booked');
    $plain = trailVisit($studio, 'Pin Missing', TRAIL_PLAIN);
    expect([(float) $pinned->location_lat, (float) $pinned->location_lng])->toBe(TRAIL_SITE)
        ->and($plain->location_lat)->toBeNull()->and($plain->location_lng)->toBeNull();

    $pinOf = fn (object $visit): array => array_map(fn ($value) => $value === null ? null : (float) $value,
        (array) DB::table('lead_tasks')->where('id', $visit->id)->first(['location_lat', 'location_lng']));
    $edit = function (object $visit, array $changes): void {
        $this->patchJson($visit->url, $changes + ['state' => 'open', 'starts_at' => now('Asia/Kolkata')->addDay()->setTime(11, 0)->format('Y-m-d\TH:i')])->assertSuccessful();
    };
    trailAs($this, $studio, 'lila');

    // Only the time moves: the pin stays.
    $this->patchJson($pinned->url, ['state' => 'open', 'location' => TRAIL_PINNED, 'starts_at' => now('Asia/Kolkata')->addDays(2)->setTime(15, 0)->format('Y-m-d\TH:i')])->assertSuccessful();
    expect($pinOf($pinned))->toBe(['location_lat' => TRAIL_SITE[0], 'location_lng' => TRAIL_SITE[1]]);

    // A new address with a new location: the pin follows.
    $edit($pinned, ['location' => 'Gate 2, Tagore Town https://maps.google.com/?q=25.4601,81.8502']);
    expect($pinOf($pinned))->toBe(['location_lat' => 25.4601, 'location_lng' => 81.8502]);

    // A new address in words only: the old pin would be wrong, so it goes.
    $edit($pinned, ['location' => 'Gate 2, Tagore Town']);
    expect($pinOf($pinned))->toBe(['location_lat' => null, 'location_lng' => null]);

    // A visit booked without a pin gets one when coordinates are added to its address.
    $edit($plain, ['location' => TRAIL_PLAIN.' 25.4359, 81.8464']);
    expect($pinOf($plain))->toBe(['location_lat' => TRAIL_SITE[0], 'location_lng' => TRAIL_SITE[1]]);
});

test('a visit booked from the lead page or the call drawer reads the pin from its address', function (string $location, ?array $pin) {
    $studio = trailStudio($this);
    app(TenantContext::class)->set($studio['tenant']);
    $lead = app(LeadDirectory::class)->record(['name' => 'Pin From Page', 'source' => 'manual', 'phone' => '+919700000001', 'assignee_id' => $studio['sara']->id], 'manual:'.Str::uuid(), $studio['sara']->user->id);
    app(TenantContext::class)->clear();
    trailAs($this, $studio, 'sara');
    $this->postJson(TRAIL_APP.'/leads/'.$lead->public_id.'/tasks', [
        'kind' => 'site_visit', 'starts_at' => now('Asia/Kolkata')->addDay()->setTime(11, 0)->format('Y-m-d\TH:i'),
        'location' => $location, 'tz' => 'Asia/Kolkata', 'request_key' => (string) Str::uuid(),
    ])->assertSuccessful();
    $visit = DB::table('lead_tasks')->where('lead_id', $lead->id)->where('kind', 'site_visit')->firstOrFail();

    expect($visit->location)->toBe($location)
        ->and($visit->location_lat === null ? null : [(float) $visit->location_lat, (float) $visit->location_lng])->toBe($pin);
})->with([
    'with coordinates' => [TRAIL_PINNED, TRAIL_SITE],
    'with a WhatsApp location link' => ['Civil Lines https://maps.google.com/?q=25.4359,81.8464', TRAIL_SITE],
    'address in words' => [TRAIL_PLAIN, null],
]);

// ---------------------------------------------------------------------------------------------------------------
// 2. Reached Site far from the site pin
// ---------------------------------------------------------------------------------------------------------------

test('Reached Site is judged against the site pin, with the phone\'s own GPS error forgiven', function (string $location, float $meters, ?int $accuracy, ?bool $far) {
    $studio = trailStudio($this);
    $visit = trailVisit($studio, 'Reach Judged', $location);
    trailAdvance($this, $studio, $visit, 'started');

    $response = trailStep($this, $studio, $visit, 'reach', trailGps($meters, $accuracy));

    if ($far === true) {
        // Far: refused until the visitor says why, and nothing is saved by the refused attempt.
        $response->assertStatus(422)->assertJsonValidationErrors('reach_reason');
        expect($response->json('errors.reach_reason.0'))->toContain('from the site address')
            ->and(trailReached($visit))->toBeNull()
            ->and(trailSources($visit))->toBe(['start']);

        return;
    }
    $response->assertOk();
    $reached = trailReached($visit);
    expect($reached)->not->toBeNull()->and($reached['far_reason'] ?? null)->toBeNull();
    if ($far === null) {
        // No pin: there is nothing to compare with, so nothing is asked and nothing is marked.
        expect($reached)->not->toHaveKey('site_distance_m')->and($reached)->not->toHaveKey('far_from_site');
    } else {
        expect($reached['far_from_site'])->toBeFalse()->and(abs($reached['site_distance_m'] - $meters))->toBeLessThanOrEqual(2);
    }
})->with([
    'at the site' => [TRAIL_PINNED, 0, 10, false],
    '300 m away' => [TRAIL_PINNED, 300, 10, false],
    '480 m away with an exact GPS' => [TRAIL_PINNED, 480, 0, false],
    '480 m away, phone sent no accuracy' => [TRAIL_PINNED, 480, null, false],
    '600 m away, GPS good to 150 m' => [TRAIL_PINNED, 600, 150, false],
    '900 m away, GPS only good to 2 km (at most 500 m is forgiven)' => [TRAIL_PINNED, 900, 2000, false],
    '520 m away with an exact GPS' => [TRAIL_PINNED, 520, 0, true],
    '600 m away, GPS good to 20 m' => [TRAIL_PINNED, 600, 20, true],
    '1.2 km away, GPS only good to 2 km' => [TRAIL_PINNED, 1200, 2000, true],
    '5 km away, phone sent no accuracy' => [TRAIL_PINNED, 5000, null, true],
    '40 km away' => [TRAIL_PINNED, 40000, 15, true],
    'no pin, at the address' => [TRAIL_PLAIN, 0, 10, null],
    'no pin, 40 km away' => [TRAIL_PLAIN, 40000, 10, null],
]);

test('a far Reached Site goes through once the visitor says why', function (mixed $reason, bool $accepted) {
    $studio = trailStudio($this);
    $visit = trailVisit($studio, 'Reach Reason');
    trailAdvance($this, $studio, $visit, 'started');

    $response = trailStep($this, $studio, $visit, 'reach', trailGps(2300) + ['reach_reason' => $reason]);

    if (! $accepted) {
        $response->assertStatus(422)->assertJsonValidationErrors('reach_reason');
        expect(trailReached($visit))->toBeNull();

        return;
    }
    $response->assertOk();
    $reached = trailReached($visit);
    expect($reached['far_from_site'])->toBeTrue()
        ->and($reached['far_reason'])->toBe(trim((string) $reason))
        ->and(abs($reached['site_distance_m'] - 2300))->toBeLessThanOrEqual(2)
        ->and(trailSources($visit))->toBe(['start', 'reach']);
})->with([
    'a reason' => ['The address on the visit is wrong, the flat is in the next block.', true],
    'a one word reason' => ['Gate', true],
    'a reason with spaces around it' => ['  Client met me at the main gate  ', true],
    'a reason of exactly 500 letters' => [str_repeat('x', 500), true],
    'no reason' => [null, false],
    'an empty reason' => ['', false],
    'only spaces' => ['     ', false],
    'a reason of 501 letters' => [str_repeat('x', 501), false],
]);

test('a reason sent with a Reached Site that is near is not kept', function () {
    $studio = trailStudio($this);
    $visit = trailVisit($studio, 'Reach Near Reason');
    trailAdvance($this, $studio, $visit, 'started');

    trailStep($this, $studio, $visit, 'reach', trailGps(40) + ['reach_reason' => 'Just in case'])->assertOk();

    expect(trailReached($visit))->not->toHaveKey('far_reason')->and(trailReached($visit)['far_from_site'])->toBeFalse();
});

test('a far Reached Site never blocks the visit: it is submitted and approved like any other', function () {
    $studio = trailStudio($this);
    $visit = trailVisit($studio, 'Reach Far Goes On');
    trailAdvance($this, $studio, $visit, 'started');
    trailStep($this, $studio, $visit, 'reach', trailGps(2300) + ['reach_reason' => 'Wrong address on the visit'])->assertOk();

    trailStep($this, $studio, $visit, 'submit', trailGps(2310) + ['boq_answer' => 'yes'])->assertOk();
    trailStep($this, $studio, $visit, 'review', ['decision' => 'approved'], 'lila')->assertOk();

    $row = DB::table('lead_tasks')->where('id', $visit->id)->first();
    expect($row->visit_review_state)->toBe('approved')->and(SiteVisitWorkflow::reachCheck($row))->toMatchArray([
        'far' => true, 'label' => '2.3 km', 'reason' => 'Wrong address on the visit',
    ]);
});

test('the reviewer sees the red mark with the reason wherever the visit is read', function () {
    $studio = trailStudio($this);
    $far = trailVisit($studio, 'Flag Far Client');
    $near = trailVisit($studio, 'Flag Near Client');
    foreach ([[$far, 2300, ['reach_reason' => 'Client asked to meet at the <b>site office</b>']], [$near, 30, []]] as [$visit, $meters, $extra]) {
        trailAdvance($this, $studio, $visit, 'started');
        trailStep($this, $studio, $visit, 'reach', trailGps($meters) + $extra)->assertOk();
        trailStep($this, $studio, $visit, 'submit', trailGps($meters) + ['boq_answer' => 'yes'])->assertOk();
    }

    // The visit page of the Site Visitor Lead and of the Owner: the progress box and the GPS card both carry it.
    foreach (['lila', 'owner'] as $reviewer) {
        trailAs($this, $studio, $reviewer);
        $this->get($far->url.'?section=report')->assertOk()
            ->assertSee('data-visit-reach-flag', false)->assertSee('data-gps-reach-flag', false)
            ->assertSee('Reached Site was marked 2.3 km away from the site address')
            ->assertSee('Client asked to meet at the &lt;b&gt;site office&lt;/b&gt;', false)
            ->assertDontSee('<b>site office</b>', false)
            ->assertSee('data-gps-site-check="far"', false);
        $this->get($near->url.'?section=report')->assertOk()
            ->assertDontSee('data-visit-reach-flag', false)->assertDontSee('data-gps-reach-flag', false)
            ->assertSee('data-gps-site-check="near"', false)->assertSee('30 m from the site address');
    }

    // The list of visits waiting for review marks the far one only.
    trailAs($this, $studio, 'lila');
    $list = $this->get(TRAIL_APP.'/site-visits/reviews')->assertOk()->getContent();
    expect(substr_count($list, 'data-visit-far'))->toBe(1)->and($list)->toContain('Reached 2.3 km from site');

    // The bell of the reviewer says it too.
    app(TenantContext::class)->set($studio['tenant']);
    $membership = app(AvailableMemberships::class)->query($studio['lila']->user)->where('memberships.tenant_id', $studio['tenant'])->first();
    $bell = array_column(app(WorkflowAlerts::class)->for($membership, $studio['lila']->user->id, 30), 'meta', 'title');
    app(TenantContext::class)->clear();
    expect($bell['Site visit submitted, review it: Flag Far Client'])->toContain('Reached 2.3 km from the site')
        ->and($bell['Site visit submitted, review it: Flag Near Client'])->not->toContain('from the site');

    // GPS proof stays in the Site Visit module: Sales is not shown the mark on the lead page, before the review or after it.
    trailAs($this, $studio, 'sara');
    $leadPage = TRAIL_APP.'/leads/'.DB::table('leads')->where('id', $far->lead->id)->value('url_reference').'/site-visit';
    $this->get($leadPage)->assertOk()->assertSee('Site visit report not ready')
        ->assertDontSee('data-visit-reach-flag', false)->assertDontSee('Reached Site was marked');
    trailAs($this, $studio, 'lila');
    $this->postJson($far->url.'/workflow/review', ['decision' => 'approved'])->assertOk();
    trailAs($this, $studio, 'sara');
    $this->get($leadPage)->assertOk()->assertSee('data-visit-report="approved"', false)->assertSee('Lila Lead')
        ->assertDontSee('data-visit-reach-flag', false)->assertDontSee('Reached Site was marked')->assertDontSee('2.3 km');
});

test('a visit without a pin tells whoever assigns it that the Reached GPS is not checked', function () {
    $studio = trailStudio($this);
    $plain = trailVisit($studio, 'No Pin Note', TRAIL_PLAIN);
    $pinned = trailVisit($studio, 'Has Pin Note');

    trailAs($this, $studio, 'lila');
    $this->get($plain->url)->assertOk()->assertSee('data-gps-no-pin', false);
    $this->get($pinned->url)->assertOk()->assertDontSee('data-gps-no-pin', false);
    // The visitor cannot change the address, so the note is not for them.
    trailAs($this, $studio, 'vik');
    $this->get($plain->url)->assertOk()->assertDontSee('data-gps-no-pin', false);
});

// ---------------------------------------------------------------------------------------------------------------
// 3. The phone of the visitor reports where it is
// ---------------------------------------------------------------------------------------------------------------

test('only the visitor who is on the visit can send its location', function (string $who, int $status) {
    $studio = trailStudio($this);
    $visit = trailVisit($studio, 'Send Who');
    trailAdvance($this, $studio, $visit, 'started');
    $this->travel(6)->minutes();

    trailSend($this, $studio, $visit, trailGps(1500), $who)->assertStatus($status);

    expect(trailSources($visit))->toBe($status === 200 ? ['start', 'track'] : ['start']);
})->with([
    'the visitor on the visit' => ['vik', 200],
    'another Site Visitor' => ['vani', 403],
    'the Site Visitor Lead' => ['lila', 403],
    'the Owner, who is not on this visit' => ['owner', 403],
    'the Manager' => ['mona', 403],
    'Sales, whose lead it is' => ['sara', 403],
    'the Estimator' => ['esha', 403],
    'a Viewer' => ['vera', 403],
]);

test('the Owner who took the visit over sends its location, and the visitor it was taken from no longer does', function () {
    $studio = trailStudio($this);
    $visit = trailVisit($studio, 'Send Owner Took Over');
    trailAdvance($this, $studio, $visit, 'started', 'owner');
    $this->travel(6)->minutes();

    trailSend($this, $studio, $visit, trailGps(900), 'vik')->assertForbidden();
    trailSend($this, $studio, $visit, trailGps(900), 'owner')->assertOk()->assertJson(['active' => true, 'stored' => true]);

    expect(DB::table('site_visit_locations')->where('task_id', $visit->id)->where('source', 'track')->value('member_id'))->toBe($studio['owner']->id);
});

test('a member of another studio and a signed-out phone cannot send a location', function () {
    $studio = trailStudio($this);
    $other = trailStudio($this);
    $visit = trailVisit($studio, 'Send Other Studio');
    trailAdvance($this, $studio, $visit, 'started');
    $this->travel(6)->minutes();

    foreach (['vik', 'owner', 'lila'] as $who) {
        trailSend($this, $other, $visit, trailGps(900), $who)->assertNotFound();
    }
    expect(trailSources($visit))->toBe(['start']);
});

test('a location is taken only between Start and Final Submit', function (string $state, bool $taken) {
    $studio = trailStudio($this);
    $visit = trailVisit($studio, 'Send When');
    match ($state) {
        'booked' => null,
        'confirmed' => trailAdvance($this, $studio, $visit, 'confirmed'),
        'started', 'started 11 hours ago', 'started 13 hours ago', 'lead archived' => trailAdvance($this, $studio, $visit, 'started'),
        'reached' => trailAdvance($this, $studio, $visit, 'reached'),
        'submitted', 'approved' => trailAdvance($this, $studio, $visit, 'submitted'),
        'cancelled' => trailStep($this, $studio, $visit, 'confirm', ['confirm_status' => 'cancelled', 'confirm_method' => 'call', 'confirm_reason' => 'Client cancelled'])->assertOk(),
    };
    if ($state === 'approved') {
        trailStep($this, $studio, $visit, 'review', ['decision' => 'approved'], 'lila')->assertOk();
    }
    if (str_starts_with($state, 'started ')) {
        DB::table('lead_tasks')->where('id', $visit->id)->update(['visit_started_at' => now()->subHours($state === 'started 11 hours ago' ? 11 : 13)]);
    }
    $before = trailSources($visit);
    $this->travel(6)->minutes();

    $response = trailSend($this, $studio, $visit, trailGps(700));

    if ($taken) {
        $response->assertOk()->assertJson(['active' => true, 'stored' => true, 'next_in' => 300]);
        expect(trailSources($visit))->toBe([...$before, 'track']);
    } else {
        // 409 tells the phone to stop asking.
        $response->assertStatus(409)->assertJson(['active' => false, 'stored' => false]);
        expect(trailSources($visit))->toBe($before);
    }
})->with([
    'booked, not confirmed yet' => ['booked', false],
    'confirmed, not started' => ['confirmed', false],
    'started, on the way' => ['started', true],
    'reached the site' => ['reached', true],
    'started 11 hours ago and never submitted' => ['started 11 hours ago', true],
    'started 13 hours ago and never submitted: no longer followed' => ['started 13 hours ago', false],
    'submitted' => ['submitted', false],
    'submitted and approved' => ['approved', false],
    'cancelled' => ['cancelled', false],
]);

test('one point is kept per five minutes, however often the phone asks', function () {
    // The seconds are counted exactly below, so the clock stands still between the steps.
    $this->freezeSecond();
    $studio = trailStudio($this);
    $visit = trailVisit($studio, 'Send Spacing');
    trailAdvance($this, $studio, $visit, 'started');
    $kept = fn (): int => DB::table('site_visit_locations')->where('task_id', $visit->id)->where('source', 'track')->count();

    // Start itself is a point, so a report in the same minute is not kept and the phone is told when to come back.
    trailSend($this, $studio, $visit, trailGps(2900))->assertOk()->assertJson(['active' => true, 'stored' => false, 'next_in' => 300]);
    $this->travel(1)->minutes();
    trailSend($this, $studio, $visit, trailGps(2800))->assertOk()->assertJson(['stored' => false, 'next_in' => 240]);
    $this->travel(179)->seconds();
    trailSend($this, $studio, $visit, trailGps(2700))->assertOk()->assertJson(['stored' => false, 'next_in' => 61]);
    expect($kept())->toBe(0);

    $this->travel(1)->seconds();
    trailSend($this, $studio, $visit, trailGps(2600))->assertOk()->assertJson(['stored' => true, 'next_in' => 300]);
    trailSend($this, $studio, $visit, trailGps(2590))->assertOk()->assertJson(['stored' => false]);
    $this->travel(2)->minutes();
    trailSend($this, $studio, $visit, trailGps(2400))->assertOk()->assertJson(['stored' => false, 'next_in' => 180]);
    expect($kept())->toBe(1);

    $this->travel(3)->minutes();
    trailSend($this, $studio, $visit, trailGps(2000))->assertOk()->assertJson(['stored' => true]);
    $this->travel(5)->minutes();
    trailSend($this, $studio, $visit, trailGps(1500))->assertOk()->assertJson(['stored' => true]);
    expect($kept())->toBe(3);

    // Reached Site is a point too, so the next report waits its turn after it.
    trailStep($this, $studio, $visit, 'reach', trailGps(10))->assertOk();
    trailSend($this, $studio, $visit, trailGps(12))->assertOk()->assertJson(['stored' => false]);
    expect(trailSources($visit))->toBe(['start', 'track', 'track', 'track', 'reach']);
});

test('a location that is not a real point on the map is refused', function (array $gps) {
    $studio = trailStudio($this);
    $visit = trailVisit($studio, 'Send Bad Point');
    trailAdvance($this, $studio, $visit, 'started');
    $this->travel(6)->minutes();

    trailSend($this, $studio, $visit, $gps)->assertStatus(422);

    expect(trailSources($visit))->toBe(['start']);
})->with([
    'nothing sent' => [[]],
    'latitude missing' => [['gps_lng' => 81.8464]],
    'longitude missing' => [['gps_lat' => 25.4359]],
    'latitude above 90' => [['gps_lat' => 90.0001, 'gps_lng' => 81.8464]],
    'latitude below -90' => [['gps_lat' => -91, 'gps_lng' => 81.8464]],
    'longitude above 180' => [['gps_lat' => 25.4359, 'gps_lng' => 180.5]],
    'longitude below -180' => [['gps_lat' => 25.4359, 'gps_lng' => -181]],
    'words for numbers' => [['gps_lat' => 'north', 'gps_lng' => 'east']],
    'negative accuracy' => [['gps_lat' => 25.4359, 'gps_lng' => 81.8464, 'gps_accuracy' => -5]],
    'accuracy beyond 100 km' => [['gps_lat' => 25.4359, 'gps_lng' => 81.8464, 'gps_accuracy' => 100001]],
    'another studio named' => [['gps_lat' => 25.4359, 'gps_lng' => 81.8464, 'tenant_id' => 1]],
]);

test('a kept point holds what the phone sent, who sent it and the server\'s own time', function (array $gps, array $kept) {
    $studio = trailStudio($this);
    $visit = trailVisit($studio, 'Send Kept');
    trailAdvance($this, $studio, $visit, 'started');
    $this->travel(6)->minutes();

    // A time sent by the phone is ignored: the server's clock is the record.
    trailSend($this, $studio, $visit, $gps + ['recorded_at' => '2020-01-01 00:00:00', 'captured_at' => '2020-01-01T00:00:00Z'])->assertOk();

    $point = DB::table('site_visit_locations')->where('task_id', $visit->id)->where('source', 'track')->sole();
    expect([(float) $point->lat, (float) $point->lng, $point->accuracy_m])->toBe($kept)
        ->and($point->member_id)->toBe($studio['vik']->id)
        ->and($point->tenant_id)->toBe($studio['tenant'])
        ->and($point->recorded_at)->toBe(now()->toDateTimeString());
})->with([
    'a usual point' => [['gps_lat' => 25.4359, 'gps_lng' => 81.8464, 'gps_accuracy' => 18], [25.4359, 81.8464, 18]],
    'no accuracy' => [['gps_lat' => 25.4359, 'gps_lng' => 81.8464], [25.4359, 81.8464, null]],
    'more decimals than are kept' => [['gps_lat' => 25.43591234567, 'gps_lng' => 81.84641234567, 'gps_accuracy' => 7.6], [25.4359123, 81.8464123, 8]],
    'the edge of the map' => [['gps_lat' => -90, 'gps_lng' => 180, 'gps_accuracy' => 0], [-90.0, 180.0, 0]],
]);

test('Start, Reached Site, a GPS check-in and Final Submit are all on the path', function () {
    $studio = trailStudio($this);
    $visit = trailVisit($studio, 'Path Steps');

    // A check-in before Start is not part of the visit's path.
    trailStep($this, $studio, $visit, 'confirm', ['confirm_status' => 'confirmed', 'confirm_method' => 'call'])->assertOk();
    trailStep($this, $studio, $visit, 'checkin', trailGps(4000))->assertOk();
    expect(trailSources($visit))->toBe([]);

    trailStep($this, $studio, $visit, 'start', trailGps(3000))->assertOk();
    $this->travel(5)->minutes();
    trailSend($this, $studio, $visit, trailGps(1500))->assertOk();
    trailStep($this, $studio, $visit, 'checkin', trailGps(600))->assertOk();
    trailStep($this, $studio, $visit, 'reach', trailGps(15))->assertOk();
    $this->travel(5)->minutes();
    trailSend($this, $studio, $visit, trailGps(18))->assertOk();
    trailStep($this, $studio, $visit, 'submit', trailGps(20) + ['boq_answer' => 'yes'])->assertOk();

    expect(trailSources($visit))->toBe(['start', 'track', 'checkin', 'reach', 'track', 'submit'])
        ->and(DB::table('site_visit_locations')->where('task_id', $visit->id)->distinct()->pluck('member_id')->all())->toBe([$studio['vik']->id]);
});

// ---------------------------------------------------------------------------------------------------------------
// 4. Who reads the path, and what it says
// ---------------------------------------------------------------------------------------------------------------

test('the path of a visit is for whoever assigns or reviews visits, and for the visitor on it', function (string $who, int $status) {
    $studio = trailStudio($this);
    $visit = trailVisit($studio, 'Path Who');
    trailAdvance($this, $studio, $visit, 'reached');

    trailAs($this, $studio, $who);
    $response = $this->getJson($visit->url.'/track')->assertStatus($status);

    if ($status === 200) {
        expect(array_column($response->json('points'), 'source'))->toBe(['start', 'reach']);
    }
})->with([
    'the Site Visitor Lead' => ['lila', 200],
    'the Owner' => ['owner', 200],
    'the visitor on the visit' => ['vik', 200],
    'another Site Visitor' => ['vani', 403],
    'Sales, whose lead it is' => ['sara', 403],
    'the Manager' => ['mona', 403],
    'the Estimator' => ['esha', 403],
    'a Viewer' => ['vera', 403],
]);

test('a role the studio set up to assign visits reads the path too, and loses it with the role', function () {
    $studio = trailStudio($this);
    $visit = trailVisit($studio, 'Path Custom Role');
    trailAdvance($this, $studio, $visit, 'started');
    $roleId = DB::table('workspace_roles')->insertGetId([
        'public_id' => (string) Str::ulid(), 'tenant_id' => $studio['tenant'], 'slug' => 'visit-coordinator', 'name' => 'Visit Coordinator',
        'permissions' => json_encode(['site_visits.assign']), 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('memberships')->where('id', $studio['vera']->id)->update(['custom_role_id' => $roleId]);

    trailAs($this, $studio, 'vera');
    $this->getJson($visit->url.'/track')->assertOk();
    $this->getJson(TRAIL_APP.'/site-visits/live')->assertOk();
    // Reading the path is not sending one.
    $this->travel(6)->minutes();
    trailSend($this, $studio, $visit, trailGps(100), 'vera')->assertForbidden();

    DB::table('memberships')->where('id', $studio['vera']->id)->update(['custom_role_id' => null]);
    trailAs($this, $studio, 'vera');
    $this->getJson($visit->url.'/track')->assertForbidden();
    $this->getJson(TRAIL_APP.'/site-visits/live')->assertForbidden();
});

test('another studio cannot read the path or the live visits of this one', function () {
    $studio = trailStudio($this);
    $other = trailStudio($this);
    $visit = trailVisit($studio, 'Path Other Studio');
    trailAdvance($this, $studio, $visit, 'reached');

    foreach (['owner', 'lila', 'vik'] as $who) {
        trailAs($this, $other, $who);
        $this->getJson($visit->url.'/track')->assertNotFound();
    }
    trailAs($this, $other, 'lila');
    expect($this->getJson(TRAIL_APP.'/site-visits/live')->assertOk()->json('visits'))->toBe([]);
});

test('the path lists every point oldest first and says where the visitor was last seen', function () {
    $studio = trailStudio($this);
    $visit = trailVisit($studio, 'Path Content');
    trailAs($this, $studio, 'lila');

    // Before Start there is no path and nothing to follow.
    expect($this->getJson($visit->url.'/track')->assertOk()->json())->toMatchArray(['in_progress' => false, 'points' => [], 'last_seen' => null, 'stale_after' => 900]);

    trailAdvance($this, $studio, $visit, 'started');
    $this->travel(5)->minutes();
    trailSend($this, $studio, $visit, trailGps(1500, 22))->assertOk();
    $sentAt = now()->toIso8601String();
    $this->travel(2)->minutes();

    trailAs($this, $studio, 'lila');
    $path = $this->getJson($visit->url.'/track')->assertOk()->json();
    expect($path['in_progress'])->toBeTrue()
        ->and(array_column($path['points'], 'source'))->toBe(['start', 'track'])
        ->and($path['last_seen'])->toBe(['lat' => trailGps(1500)['gps_lat'], 'lng' => TRAIL_SITE[1], 'accuracy_m' => 22, 'source' => 'track', 'at' => $sentAt])
        ->and($path['points'][1])->toBe($path['last_seen']);

    // After Final Submit the path stays to be read, and is no longer "in progress".
    trailStep($this, $studio, $visit, 'reach', trailGps(10))->assertOk();
    trailStep($this, $studio, $visit, 'submit', trailGps(12) + ['boq_answer' => 'yes'])->assertOk();
    trailAs($this, $studio, 'lila');
    $path = $this->getJson($visit->url.'/track')->assertOk()->json();
    expect($path['in_progress'])->toBeFalse()
        ->and(array_column($path['points'], 'source'))->toBe(['start', 'track', 'reach', 'submit'])
        ->and($path['last_seen']['source'])->toBe('submit');
});

test('two visits on at the same time keep their own paths', function () {
    $studio = trailStudio($this);
    $first = trailVisit($studio, 'Path Vik Client');
    $second = trailVisit($studio, 'Path Vani Client', TRAIL_PINNED, 'vani');
    trailAdvance($this, $studio, $first, 'started', 'vik');
    trailAdvance($this, $studio, $second, 'started', 'vani');
    $this->travel(5)->minutes();
    trailSend($this, $studio, $first, trailGps(1000), 'vik')->assertOk()->assertJson(['stored' => true]);
    trailSend($this, $studio, $second, trailGps(-2000), 'vani')->assertOk()->assertJson(['stored' => true]);
    // Each visitor sends for their own visit only.
    trailSend($this, $studio, $second, trailGps(50), 'vik')->assertForbidden();

    trailAs($this, $studio, 'lila');
    expect($this->getJson($first->url.'/track')->json('last_seen.lat'))->toBe(trailGps(1000)['gps_lat'])
        ->and($this->getJson($second->url.'/track')->json('last_seen.lat'))->toBe(trailGps(-2000)['gps_lat'])
        ->and(DB::table('site_visit_locations')->where('task_id', $first->id)->count())->toBe(2)
        ->and(DB::table('site_visit_locations')->where('task_id', $second->id)->count())->toBe(2);
});

// ---------------------------------------------------------------------------------------------------------------
// 5. Live visits: every visit that is on right now
// ---------------------------------------------------------------------------------------------------------------

test('the list of live visits is for whoever assigns or reviews visits', function (string $who, int $status) {
    $studio = trailStudio($this);
    trailAdvance($this, $studio, trailVisit($studio, 'Live Who'), 'started');

    trailAs($this, $studio, $who);
    $this->getJson(TRAIL_APP.'/site-visits/live')->assertStatus($status);
})->with([
    'the Site Visitor Lead' => ['lila', 200],
    'the Owner' => ['owner', 200],
    'a Site Visitor, even one on a visit' => ['vik', 403],
    'Sales' => ['sara', 403],
    'the Manager' => ['mona', 403],
    'the Estimator' => ['esha', 403],
    'a Viewer' => ['vera', 403],
]);

test('live visits holds the visits between Start and Final Submit and no other', function () {
    $studio = trailStudio($this);
    $other = trailStudio($this);
    $onTheWay = trailVisit($studio, 'Live On The Way');
    trailAdvance($this, $studio, $onTheWay, 'started');
    $this->travel(5)->minutes();
    trailSend($this, $studio, $onTheWay, trailGps(1200, 30))->assertOk();
    $seenAt = now()->toIso8601String();
    $atSite = trailVisit($studio, 'Live At Site', TRAIL_PINNED, 'vani');
    trailAdvance($this, $studio, $atSite, 'reached', 'vani');
    // None of these is on right now.
    trailVisit($studio, 'Live Only Booked');
    trailAdvance($this, $studio, trailVisit($studio, 'Live Only Confirmed'), 'confirmed');
    trailAdvance($this, $studio, trailVisit($studio, 'Live Submitted'), 'submitted');
    $stale = trailVisit($studio, 'Live Forgotten');
    trailAdvance($this, $studio, $stale, 'started');
    DB::table('lead_tasks')->where('id', $stale->id)->update(['visit_started_at' => now()->subHours(13)]);
    $archived = trailVisit($studio, 'Live Archived Lead');
    trailAdvance($this, $studio, $archived, 'started');
    DB::table('leads')->where('id', $archived->lead->id)->update(['archived_at' => now()]);
    trailAdvance($this, $other, trailVisit($other, 'Live Other Studio'), 'started');

    trailAs($this, $studio, 'lila');
    $feed = $this->getJson(TRAIL_APP.'/site-visits/live')->assertOk()->json();
    $byClient = array_column($feed['visits'], null, 'client');

    expect($feed['stale_after'])->toBe(900)
        ->and(array_keys($byClient))->toEqualCanonicalizing(['Live On The Way', 'Live At Site'])
        ->and($byClient['Live On The Way'])->toMatchArray([
            'task' => $onTheWay->public_id, 'visitor' => 'Vik Visitor', 'reached' => false,
            'last_seen' => ['lat' => trailGps(1200)['gps_lat'], 'lng' => TRAIL_SITE[1], 'accuracy_m' => 30, 'source' => 'track', 'at' => $seenAt],
        ])
        ->and($byClient['Live At Site'])->toMatchArray(['task' => $atSite->public_id, 'visitor' => 'Vani Visitor', 'reached' => true])
        ->and($byClient['Live At Site']['last_seen']['source'])->toBe('reach')
        ->and(parse_url($byClient['Live On The Way']['href'], PHP_URL_PATH))->toBe('/site-visits/'.$onTheWay->lead->public_id.'/'.$onTheWay->public_id);
});

test('the Active Site Visits page shows the live visits to whoever assigns or reviews, with who is where', function () {
    $studio = trailStudio($this);
    foreach (['lila', 'owner'] as $who) {
        trailAs($this, $studio, $who);
        $this->get(TRAIL_APP.'/site-visits/active')->assertOk()->assertSee('data-sv-live-board', false)
            ->assertSee('No visit is in progress right now.')->assertDontSee('data-sv-live-canvas', false);
    }
    $onTheWay = trailVisit($studio, 'Board On The Way <i>Client</i>');
    trailAdvance($this, $studio, $onTheWay, 'started');
    $atSite = trailVisit($studio, 'Board At Site', TRAIL_PINNED, 'vani');
    trailAdvance($this, $studio, $atSite, 'reached', 'vani');

    foreach (['lila', 'owner'] as $who) {
        trailAs($this, $studio, $who);
        $page = $this->get(TRAIL_APP.'/site-visits/active')->assertOk()
            ->assertSee('data-sv-live-canvas', false)->assertDontSee('No visit is in progress right now.')
            ->assertSee('data-live-visit="'.$onTheWay->public_id.'"', false)->assertSee('data-live-visit="'.$atSite->public_id.'"', false)
            ->assertSeeInOrder(['Vani Visitor', 'At the site', 'Last seen', 'Vik Visitor', 'On the way', 'Last seen'])
            ->assertSee('Board On The Way &lt;i&gt;Client&lt;/i&gt;', false)->assertDontSee('<i>Client</i>', false)
            ->getContent();
        expect(substr_count($page, 'data-live-visit='))->toBe(2);
    }
    // The other lists of visits do not carry the board.
    trailAs($this, $studio, 'lila');
    foreach (['/site-visits', '/site-visits/completed', '/site-visits/reviews'] as $list) {
        $this->get(TRAIL_APP.$list)->assertOk()->assertDontSee('data-sv-live-board', false);
    }
    // A visitor opens the Active list for their own work, without the board.
    trailAs($this, $studio, 'vik');
    $this->get(TRAIL_APP.'/site-visits/active')->assertOk()->assertDontSee('data-sv-live-board', false);
});

// ---------------------------------------------------------------------------------------------------------------
// 6. What each person sees on the visit
// ---------------------------------------------------------------------------------------------------------------

test('the visitor on a visit is told on every page that their location is being shared, and nobody else is', function () {
    $studio = trailStudio($this);
    $visit = trailVisit($studio, 'Seen Strip Client');
    $shareUrl = '/site-visits/'.$visit->lead->public_id.'/'.$visit->public_id.'/location';
    $pages = [TRAIL_APP.'/site-visits', TRAIL_APP.'/notifications', $visit->url];

    // Before Start nothing is shared, so nothing says so.
    trailAdvance($this, $studio, $visit, 'confirmed');
    foreach ($pages as $page) {
        $this->get($page)->assertOk()->assertDontSee('data-sv-live-track', false);
    }

    trailStep($this, $studio, $visit, 'start', trailGps(3000))->assertOk();
    foreach ($pages as $page) {
        $this->get($page)->assertOk()->assertSee('data-sv-live-track', false)->assertSee($shareUrl, false)
            ->assertSee('Live location is on')->assertSee('Seen Strip Client')->assertSee('data-interval="300"', false);
    }
    // On the visit itself the GPS card says it as well, in plain words.
    $this->get($visit->url)->assertSee('Your location is shared with the office every 5 minutes until Final Submit');

    // Nobody else's browser is asked to send anything, on any page.
    foreach (['lila', 'owner', 'vani', 'sara'] as $who) {
        trailAs($this, $studio, $who);
        $this->get(TRAIL_APP.'/notifications')->assertOk()->assertDontSee('data-sv-live-track', false);
    }
    foreach (['lila', 'owner'] as $who) {
        trailAs($this, $studio, $who);
        $this->get($visit->url)->assertOk()->assertDontSee('data-sv-live-track', false);
    }

    // After Final Submit it stops being said.
    trailStep($this, $studio, $visit, 'reach', trailGps(10))->assertOk();
    trailStep($this, $studio, $visit, 'submit', trailGps(12) + ['boq_answer' => 'yes'])->assertOk();
    foreach ($pages as $page) {
        $this->get($page)->assertOk()->assertDontSee('data-sv-live-track', false);
    }
});

test('a visit left open for more than 12 hours stops asking the visitor\'s phone', function (int $hours, bool $asked) {
    $studio = trailStudio($this);
    $visit = trailVisit($studio, 'Seen Strip Hours');
    trailAdvance($this, $studio, $visit, 'started');
    DB::table('lead_tasks')->where('id', $visit->id)->update(['visit_started_at' => now()->subHours($hours)]);

    trailAs($this, $studio, 'vik');
    $list = $this->get(TRAIL_APP.'/site-visits')->assertOk();
    $page = $this->get($visit->url)->assertOk();

    $asked ? $list->assertSee('data-sv-live-track', false) : $list->assertDontSee('data-sv-live-track', false);
    $asked ? $page->assertSee('data-sv-live-track', false) : $page->assertDontSee('data-sv-live-track', false);
})->with(['1 hour' => [1, true], '11 hours' => [11, true], '13 hours' => [13, false], '3 days' => [72, false]]);

test('the map of the visit follows the path for whoever assigns or reviews, with when the visitor was last seen', function () {
    $studio = trailStudio($this);
    $visit = trailVisit($studio, 'Seen Map Client');
    $trackUrl = 'data-track-url="'.TRAIL_APP;

    // Not started: no path to follow yet.
    trailAs($this, $studio, 'lila');
    $this->get($visit->url)->assertOk()->assertDontSee('data-track-url', false)->assertDontSee('data-sv-last-seen', false);

    trailAdvance($this, $studio, $visit, 'started');
    foreach (['lila', 'owner', 'vik'] as $who) {
        trailAs($this, $studio, $who);
        $this->get($visit->url)->assertOk()->assertSee($trackUrl, false)->assertSee('data-sv-last-seen', false)
            ->assertSee('data-in-progress="1"', false)->assertSee('Last seen');
    }
    // Another visitor does not find the visit at all, and Sales reads the report without the path.
    trailAs($this, $studio, 'vani');
    $this->get($visit->url)->assertNotFound();
    trailAs($this, $studio, 'sara');
    $this->get(TRAIL_APP.'/leads/'.DB::table('leads')->where('id', $visit->lead->id)->value('url_reference').'/site-visit')
        ->assertOk()->assertDontSee('data-track-url', false)->assertDontSee('data-sv-last-seen', false)->assertDontSee('data-sv-live-track', false);

    // Submitted: the path stays for the reviewer, and is no longer live.
    trailStep($this, $studio, $visit, 'reach', trailGps(10))->assertOk();
    trailStep($this, $studio, $visit, 'submit', trailGps(12) + ['boq_answer' => 'yes'])->assertOk();
    trailAs($this, $studio, 'lila');
    $this->get($visit->url)->assertOk()->assertSee($trackUrl, false)->assertSee('data-in-progress="0"', false);
});

test('the Reached Site button carries the pin and the limits, so the phone can ask why before sending', function () {
    $studio = trailStudio($this);
    $pinned = trailVisit($studio, 'Reach Form Pinned');
    $plain = trailVisit($studio, 'Reach Form Plain', TRAIL_PLAIN, 'vani');
    trailAdvance($this, $studio, $pinned, 'started');
    trailAdvance($this, $studio, $plain, 'started', 'vani');

    trailAs($this, $studio, 'vik');
    $this->get($pinned->url)->assertOk()->assertSee('data-sv-reach-reason', false)
        ->assertSee('data-site-lat="25.4359000"', false)->assertSee('data-site-lng="81.8464000"', false)
        ->assertSee('data-far-limit="500"', false)->assertSee('data-far-allowance="500"', false)->assertDontSee('data-ask="1"', false);
    trailAs($this, $studio, 'vani');
    $this->get($plain->url)->assertOk()->assertSee('data-sv-reach-reason', false)->assertDontSee('data-site-lat', false);

    // Refused by the server once (a phone without the check): the next page tells the phone to ask whatever it works out.
    trailAs($this, $studio, 'vik');
    $this->from($pinned->url)->post($pinned->url.'/workflow/reach', trailGps(2300))->assertRedirect($pinned->url);
    $this->get($pinned->url)->assertOk()->assertSee('data-ask="1"', false)->assertSee('from the site address. Write why, then mark Reached Site again.');
});

// ---------------------------------------------------------------------------------------------------------------
// 7. Thirty days, and what goes with a visit
// ---------------------------------------------------------------------------------------------------------------

test('points older than 30 days are removed, in every studio, and newer ones stay', function () {
    $studio = trailStudio($this);
    $other = trailStudio($this);
    $visit = trailVisit($studio, 'Prune Mine');
    $theirs = trailVisit($other, 'Prune Theirs');
    $ages = ['1 minute' => true, '29 days 23 hours' => true, '30 days 1 hour' => false, '45 days' => false, '400 days' => false];
    $points = [];
    foreach ($ages as $age => $stays) {
        $points[] = [trailPoint($studio, $visit, $age), $stays];
        $points[] = [trailPoint($other, $theirs, $age, 'reach'), $stays];
    }

    expect(VisitTrail::prune())->toBe(6);

    foreach ($points as [$id, $stays]) {
        expect(DB::table('site_visit_locations')->where('id', $id)->exists())->toBe($stays);
    }
    // Nothing left to remove the second time.
    expect(VisitTrail::prune())->toBe(0);
});

test('the clean-up of old points runs every hour', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->description, 'visits:trail-prune'));

    expect($event)->not->toBeNull()->and($event->expression)->toBe('27 * * * *');
});

test('starting a visit clears the studio\'s own old points and leaves other studios alone', function () {
    $studio = trailStudio($this);
    $other = trailStudio($this);
    $old = trailVisit($studio, 'Prune Old Visit');
    $theirs = trailVisit($other, 'Prune Their Old Visit');
    $gone = trailPoint($studio, $old, '31 days');
    $kept = trailPoint($studio, $old, '29 days');
    $theirOld = trailPoint($other, $theirs, '31 days');
    $next = trailVisit($studio, 'Prune New Visit', TRAIL_PINNED, 'vani');

    trailAdvance($this, $studio, $next, 'started', 'vani');

    expect(DB::table('site_visit_locations')->where('id', $gone)->exists())->toBeFalse()
        ->and(DB::table('site_visit_locations')->where('id', $kept)->exists())->toBeTrue()
        ->and(DB::table('site_visit_locations')->where('id', $theirOld)->exists())->toBeTrue()
        ->and(trailSources($next))->toBe(['start']);
});

test('the points of a visit go when its lead is deleted, and other leads keep theirs', function () {
    $studio = trailStudio($this);
    $deleted = trailVisit($studio, 'Remove Lead');
    $stays = trailVisit($studio, 'Remove Other Lead', TRAIL_PINNED, 'vani');
    trailAdvance($this, $studio, $deleted, 'reached');
    trailAdvance($this, $studio, $stays, 'reached', 'vani');

    app(TenantContext::class)->set($studio['tenant']);
    app(LeadDirectory::class)->deleteWithoutBoq($deleted->lead->public_id);
    app(TenantContext::class)->clear();

    expect(DB::table('site_visit_locations')->where('task_id', $deleted->id)->count())->toBe(0)
        ->and(trailSources($stays))->toBe(['start', 'reach']);
});

test('deleting a company removes its visit paths and BOQ requests, and another company keeps its own', function () {
    $studio = trailStudio($this);
    $other = trailStudio($this);
    $visit = trailVisit($studio, 'Remove Company');
    $theirs = trailVisit($other, 'Remove Other Company');
    trailAdvance($this, $studio, $visit, 'reached');
    trailAdvance($this, $other, $theirs, 'reached');
    foreach ([[$studio, $visit], [$other, $theirs]] as [$owner, $owned]) {
        DB::table('lead_boq_requests')->insert([
            'public_id' => (string) Str::ulid(), 'tenant_id' => $owner['tenant'], 'lead_id' => $owned->lead->id, 'task_id' => $owned->id,
            'requested_by' => $owner['sara']->user->id, 'confirmed_via' => 'site_visit', 'source' => 'lead_page', 'state' => 'open',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $company = $studio['fixture']['tenant'];

    app(ManageCompanies::class)->delete(PlatformUser::factory()->create(['role' => 'owner']), $company->public_id,
        ['request_key' => (string) Str::uuid(), 'revision' => (int) $company->fresh()->revision]);

    expect(DB::table('tenants')->where('id', $studio['tenant'])->exists())->toBeFalse()
        ->and(DB::table('site_visit_locations')->where('tenant_id', $studio['tenant'])->count())->toBe(0)
        ->and(DB::table('lead_boq_requests')->where('tenant_id', $studio['tenant'])->count())->toBe(0)
        ->and(trailSources($theirs))->toBe(['start', 'reach'])
        ->and(DB::table('lead_boq_requests')->where('tenant_id', $other['tenant'])->count())->toBe(1);
});

test('asking on every page whether a member is on a visit reads leads and visits only when they are', function () {
    $studio = trailStudio($this);
    $visit = trailVisit($studio, 'Cheap Lookup');
    trailAdvance($this, $studio, $visit, 'started');
    $crmReads = function (string $who) use ($studio): array {
        app(TenantContext::class)->set($studio['tenant']);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $found = app(VisitTrail::class)->ongoingFor((int) $studio[$who]->id);
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();
        app(TenantContext::class)->clear();

        return [$found?->public_id, $queries->count(), $queries->filter(fn (string $sql): bool => str_contains($sql, '`leads`') || str_contains($sql, '`lead_tasks`'))->count()];
    };

    // Nobody but Vik is on a visit: one look at the small table of points, and nothing else.
    foreach (['owner', 'lila', 'vani', 'sara'] as $who) {
        expect($crmReads($who))->toBe([null, 1, 0]);
    }
    expect($crmReads('vik')[0])->toBe($visit->public_id);

    // Submitted: Vik's points are still recent, so the visit is looked up once more and found closed.
    trailStep($this, $studio, $visit, 'reach', trailGps(10))->assertOk();
    trailStep($this, $studio, $visit, 'submit', trailGps(12) + ['boq_answer' => 'yes'])->assertOk();
    expect($crmReads('vik')[0])->toBeNull();
});
