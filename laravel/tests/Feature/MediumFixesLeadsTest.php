<?php

// The "should be fixed" faults of the test of 29 December 2026, part 1: leads, site visits, uploads and the studio logo.
// Each rule is read from every side that matters. The expected result of a case stands next to it.

use App\Domain\Ai\AiWorkspaceActions;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadWork;
use App\Domain\Crm\PdfActions;
use App\Domain\Crm\SiteCoordinates;
use App\Domain\Crm\VisitMedia;
use App\Domain\Crm\VisitTrail;
use App\Domain\Tenancy\ClientTheme;
use App\Support\LogoOnDark;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const MEDIUM_APP = 'http://app.atelier.test';

// ---------------------------------------------------------------------------------------------------------------------
// Files from a phone

function mediumPhoto(): string
{
    return (string) UploadedFile::fake()->image('photo.jpg', 8, 8)->get();
}

test('a photo is judged by what it is, not by the dots in its name', function (string $name, bool $taken) {
    $file = UploadedFile::fake()->createWithContent($name, mediumPhoto());
    if (! $taken) {
        expect(fn () => VisitMedia::inspect($file))->toThrow(ValidationException::class);

        return;
    }
    expect(VisitMedia::inspect($file))->toBe(['photo', 'image/jpeg', strtolower(pathinfo($name, PATHINFO_EXTENSION))]);
})->with([
    'as WhatsApp saves it' => ['WhatsApp Image 2026-12-29 at 10.15.32.jpeg', true],
    'a second copy' => ['WhatsApp Image 2026-12-29 at 10.15.32 (1).jpeg', true],
    'two words with a dot' => ['kitchen.final.jpg', true],
    'capital ending' => ['IMG_2029.JPG', true],
    'Hindi name' => ['रसोई.jpg', true],
    'a program in the middle' => ['photo.php.jpg', false],
    'a page in the middle' => ['photo.html.jpg', false],
    'a drawing with scripts' => ['photo.svg.jpg', false],
    'a program at the end' => ['photo.jpg.exe', false],
    'no name' => ['.jpg', false],
    'text direction trick' => ["photo\u{202E}gpj.jpg", false],
    'an iPhone HEIC' => ['IMG_0001.HEIC', false],
]);

test('a photo of a phone fits, whatever the camera makes', function (int $kilobytes, bool $taken) {
    $file = UploadedFile::fake()->createWithContent('site.jpg', mediumPhoto())->size($kilobytes);
    $taken ? expect(VisitMedia::inspect($file)[0])->toBe('photo') : expect(fn () => VisitMedia::inspect($file))->toThrow(ValidationException::class, '10 MB');
})->with(['2 MB' => [2048, true], '3.1 MB, refused before' => [3200, true], '8 MB' => [8192, true], '10 MB' => [10240, true], 'more' => [10241, false]]);

test('an iPhone photo that could not be read is refused with what to do', function () {
    expect(fn () => VisitMedia::inspect(UploadedFile::fake()->createWithContent('IMG_0001.heic', 'x')))->toThrow(ValidationException::class, 'Most Compatible');
});

/** A PDF whose one object is $object, followed by a stream with $stream inside. */
function mediumPdf(string $object = '', string $stream = 'pixels', string $head = '/Subtype/Image'): string
{
    return "%PDF-1.5\n1 0 obj\n<</Type/Catalog/Pages 2 0 R {$object}>>\nendobj\n3 0 obj\n<<{$head}/Length ".strlen($stream).">>\nstream\n{$stream}\nendstream\nendobj\ntrailer\n<</Root 1 0 R>>\n%%EOF";
}

test('a PDF is refused for a script, never for the bytes of a picture', function (string $pdf, bool $runs) {
    expect(PdfActions::found($pdf))->toBe($runs);
    $file = UploadedFile::fake()->createWithContent('scan.pdf', $pdf);
    $runs ? expect(fn () => VisitMedia::inspect($file))->toThrow(ValidationException::class, 'scripts') : expect(VisitMedia::inspect($file)[0])->toBe('pdf');
})->with([
    'a plain document' => [fn () => mediumPdf(), false],
    'picture bytes that spell /JS' => [fn () => mediumPdf(stream: "\x01\x02/JS \xff\x00"), false],
    'picture bytes that spell /AA' => [fn () => mediumPdf(stream: "\x01/AA\n\xff /Launch \x03"), false],
    'opens at a page' => [fn () => mediumPdf('/OpenAction [3 0 R /Fit]'), false],
    'opens at a page, written as an action' => [fn () => mediumPdf('/OpenAction <</S/GoTo/D[3 0 R /Fit]>>'), false],
    'a name that only starts like one' => [fn () => mediumPdf('/JSFont 4 0 R /AAPL (x)'), false],
    'script' => [fn () => mediumPdf('/OpenAction <</S/JavaScript/JS(app.alert(1))>>'), true],
    'script by reference' => [fn () => mediumPdf('/Names <</JavaScript 5 0 R>>'), true],
    'script name written in codes' => [fn () => mediumPdf('/S/J#61vaScript'), true],
    'starts a program' => [fn () => mediumPdf('/A <</S/Launch/F(cmd.exe)>>'), true],
    'a file inside' => [fn () => mediumPdf('/Names <</EmbeddedFiles 5 0 R>>'), true],
    'sends a form' => [fn () => mediumPdf('/AA <</O <</S/SubmitForm>>>>'), true],
    'script in packed objects' => [fn () => mediumPdf(stream: (string) gzcompress('5 0 <</S/JavaScript/JS(x)>>'), head: '/Type/ObjStm/Filter/FlateDecode'), true],
    'packed objects without a script' => [fn () => mediumPdf(stream: (string) gzcompress('5 0 <</Type/Page>>'), head: '/Type/ObjStm/Filter/FlateDecode'), false],
    'an object hidden in a false stream' => [fn () => mediumPdf(stream: "x\n9 0 obj\n<</S/JavaScript/JS(x)>>\nendobj"), true],
]);

test('no ordinary scan is refused', function () {
    for ($i = 0; $i < 25; $i++) {
        expect(PdfActions::found(mediumPdf(stream: random_bytes(1024 * 1024))))->toBeFalse();
    }
});

// ---------------------------------------------------------------------------------------------------------------------
// Where the visitor is

/** @return array{0: array<string, mixed>, 1: object} a studio and a visit that Vik has started */
function mediumVisit(mixed $test, string $location = 'Plot 12 25.4359, 81.8464'): array
{
    $studio = Desk::studio($test);
    $lead = Desk::lead($studio, 'Reach Client', handOver: 'none');
    $visit = Desk::visit($studio, $lead);
    $pin = SiteCoordinates::fromText($location);
    DB::table('lead_tasks')->where('id', $visit->id)->update(['location' => $location, 'location_lat' => $pin[0] ?? null, 'location_lng' => $pin[1] ?? null]);
    Desk::as($test, $studio, 'vik');
    $test->postJson($visit->url.'/workflow/confirm', ['confirm_status' => 'confirmed', 'confirm_method' => 'call'])->assertOk();
    $test->postJson($visit->url.'/workflow/start', Desk::GPS)->assertOk();

    return [$studio, $visit];
}

function mediumReport(object $visit): array
{
    return json_decode((string) DB::table('lead_tasks')->where('id', $visit->id)->value('visit_report'), true) ?: [];
}

test('a GPS that says nothing does not count as reached', function (array $gps, string $location, int $status, ?string $refusal) {
    [, $visit] = mediumVisit($this, $location);
    $answer = $this->postJson($visit->url.'/workflow/reach', $gps)->assertStatus($status);
    if ($refusal !== null) {
        $answer->assertJsonValidationErrors($refusal);
    }
    expect(isset(mediumReport($visit)['reached_location']))->toBe($status === 200);
})->with([
    'at the site' => [['gps_lat' => 25.4359, 'gps_lng' => 81.8464, 'gps_accuracy' => 12], 'Plot 12 25.4359, 81.8464', 200, null],
    'zero, zero' => [['gps_lat' => 0, 'gps_lng' => 0, 'gps_accuracy' => 5], 'Plot 12 25.4359, 81.8464', 422, 'gps_lat'],
    'zero, zero on a visit without a pin' => [['gps_lat' => 0, 'gps_lng' => 0], 'Plot 12', 422, 'gps_lat'],
    'next to zero, zero' => [['gps_lat' => 0.0001, 'gps_lng' => -0.0002], 'Plot 12', 422, 'gps_lat'],
    'a real place on the equator' => [['gps_lat' => 0.0, 'gps_lng' => 32.58, 'gps_accuracy' => 20], 'Plot 12', 200, null],
    'correct to 90 km, no pin' => [['gps_lat' => 25.4359, 'gps_lng' => 81.8464, 'gps_accuracy' => 90000], 'Plot 12', 422, 'reach_reason'],
    'correct to 90 km, at the pin' => [['gps_lat' => 25.4359, 'gps_lng' => 81.8464, 'gps_accuracy' => 90000], 'Plot 12 25.4359, 81.8464', 422, 'reach_reason'],
    'correct to 90 km, with a reason' => [['gps_lat' => 25.4359, 'gps_lng' => 81.8464, 'gps_accuracy' => 90000, 'reach_reason' => 'No signal in the basement'], 'Plot 12', 200, null],
    'correct to 5 km' => [['gps_lat' => 25.4359, 'gps_lng' => 81.8464, 'gps_accuracy' => 5000], 'Plot 12', 200, null],
    'correct to 5.1 km' => [['gps_lat' => 25.4359, 'gps_lng' => 81.8464, 'gps_accuracy' => 5100], 'Plot 12', 422, 'reach_reason'],
    'the phone gave no accuracy' => [['gps_lat' => 25.4359, 'gps_lng' => 81.8464], 'Plot 12', 200, null],
]);

test('a visit does not start and does not end at zero, zero', function () {
    $studio = Desk::studio($this);
    $visit = Desk::visit($studio, Desk::lead($studio, 'Zero Client', handOver: 'none'));
    Desk::as($this, $studio, 'vik');
    $this->postJson($visit->url.'/workflow/confirm', ['confirm_status' => 'confirmed', 'confirm_method' => 'call'])->assertOk();
    $this->postJson($visit->url.'/workflow/start', ['gps_lat' => 0, 'gps_lng' => 0])->assertStatus(422);
    $this->postJson($visit->url.'/workflow/start', Desk::GPS)->assertOk();
    $this->postJson($visit->url.'/workflow/reach', Desk::GPS)->assertOk();
    $this->postJson($visit->url.'/workflow/submit', ['gps_lat' => 0, 'gps_lng' => 0, 'boq_answer' => 'yes'])->assertStatus(422);
    $this->postJson($visit->url.'/workflow/submit', Desk::GPS + ['boq_answer' => 'yes'])->assertOk();
});

test('Reached happens once: a second press keeps the first place and its reason', function () {
    [, $visit] = mediumVisit($this);
    $far = ['gps_lat' => 25.4659, 'gps_lng' => 81.8464, 'gps_accuracy' => 10, 'reach_reason' => 'Met the client at the gate'];
    $this->postJson($visit->url.'/workflow/reach', $far)->assertOk();
    $first = mediumReport($visit)['reached_location'];
    $this->travel(5)->minutes();
    $this->postJson($visit->url.'/workflow/reach', Desk::GPS)->assertOk();
    $kept = mediumReport($visit)['reached_location'];
    expect($kept)->toBe($first)->and($kept['far_from_site'])->toBeTrue()->and($kept['far_reason'])->toBe('Met the client at the gate')
        ->and(DB::table('lead_activity')->where('kind', 'visit.reached')->where('lead_id', $visit->lead_id)->count())->toBe(1);
});

test('whoever reviews reads when the place was not checked or only rough', function (string $location, array $reach, string $seen) {
    [$studio, $visit] = mediumVisit($this, $location);
    $this->postJson($visit->url.'/workflow/reach', $reach)->assertOk();
    $this->postJson($visit->url.'/workflow/submit', Desk::GPS + ['boq_answer' => 'yes'])->assertOk();
    Desk::as($this, $studio, 'lila');
    $this->get($visit->url.'?section=report')->assertOk()->assertSee($seen);
})->with([
    'no pin' => ['Plot 12', Desk::GPS, 'was not compared with the site address'],
    'rough' => ['Plot 12', Desk::GPS + ['gps_accuracy' => 42000, 'reach_reason' => 'Basement'], 'correct only to within 42.0 km'],
    'far' => ['Plot 12 25.4359, 81.8464', ['gps_lat' => 25.4659, 'gps_lng' => 81.8464, 'reach_reason' => 'Gate'], '3.3 km away from the site address'],
]);

test('a visit at the address of the enquiry gets the pin the client gave', function (?array $intake, string $location, ?array $pin) {
    $studio = Desk::studio($this);
    $visit = Desk::inStudio($studio, function () use ($studio, $intake, $location): object {
        $lead = app(LeadDirectory::class)->record(['name' => 'Pinned Client', 'source' => 'manual', 'phone' => '+919811100077', 'assignee_id' => $studio['sara']->id]
            + ($intake === null ? [] : ['intake' => json_encode($intake)]), 'manual:'.Str::uuid(), $studio['owner']->user->id);
        app(LeadWork::class)->schedule($lead->public_id, ['kind' => 'site_visit', 'starts_at' => now()->addDay()->toDateTimeString(), 'assignee' => $studio['vik']->public_id,
            'location' => $location, 'request_key' => (string) Str::uuid()], $studio['owner']->user->id);

        return DB::table('lead_tasks')->where('lead_id', $lead->id)->firstOrFail();
    });
    expect($visit->location_lat === null ? null : [(float) $visit->location_lat, (float) $visit->location_lng])->toBe($pin);
})->with([
    'same address' => [['property_address' => 'Plot 12, Civil Lines', 'property_lat' => '25.4359', 'property_lng' => '81.8464'], 'Plot 12, Civil Lines', [25.4359, 81.8464]],
    'same address, other capitals' => [['property_address' => 'Plot 12, Civil Lines', 'property_lat' => '25.4359', 'property_lng' => '81.8464'], 'plot 12, civil lines ', [25.4359, 81.8464]],
    'another address' => [['property_address' => 'Plot 12, Civil Lines', 'property_lat' => '25.4359', 'property_lng' => '81.8464'], 'Showroom, MG Road', null],
    'its own pin wins' => [['property_address' => 'Plot 12, Civil Lines', 'property_lat' => '25.4359', 'property_lng' => '81.8464'], 'Gate 2 25.5001, 81.9001', [25.5001, 81.9001]],
    'the client gave no pin' => [['property_address' => 'Plot 12, Civil Lines'], 'Plot 12, Civil Lines', null],
    'a pin that is no place' => [['property_address' => 'Plot 12, Civil Lines', 'property_lat' => '0', 'property_lng' => '0'], 'Plot 12, Civil Lines', null],
    'nothing known' => [null, 'Plot 12, Civil Lines', null],
]);

test('the coordinates of a visit are gone after 30 days, everything else of the report stays', function (int $days, bool $gone) {
    [$studio, $visit] = mediumVisit($this);
    $this->postJson($visit->url.'/workflow/reach', ['gps_lat' => 25.4659, 'gps_lng' => 81.8464, 'gps_accuracy' => 10, 'reach_reason' => 'Gate'])->assertOk();
    $this->postJson($visit->url.'/workflow/submit', Desk::GPS + ['boq_answer' => 'yes', 'remarks' => 'Kitchen first'])->assertOk();
    DB::table('lead_tasks')->where('id', $visit->id)->update(['created_at' => now()]);
    $before = mediumReport($visit);
    $changedAt = DB::table('lead_tasks')->where('id', $visit->id)->value('updated_at');

    $this->travel($days)->days();
    VisitTrail::prune();
    VisitTrail::prune();

    $after = mediumReport($visit);
    foreach (['checkin_location', 'reached_location', 'checkout_location'] as $step) {
        expect(isset($after[$step]['lat']))->toBe(! $gone)->and(isset($after[$step]['lng']))->toBe(! $gone)
            ->and($after[$step]['captured_at'])->toBe($before[$step]['captured_at'])->and($after[$step]['captured_by'])->toBe($before[$step]['captured_by']);
    }
    expect($after['reached_location']['far_reason'])->toBe('Gate')->and($after['reached_location']['site_distance_m'])->toBe($before['reached_location']['site_distance_m'])
        ->and($after['remarks'])->toBe('Kitchen first')->and($after['boq_decision'])->toBe($before['boq_decision'])
        ->and(DB::table('lead_tasks')->where('id', $visit->id)->value('updated_at'))->toBe($changedAt);
    $timeline = DB::table('lead_activity')->where('lead_id', $visit->lead_id)->whereIn('kind', ['visit.started', 'visit.reached', 'visit.submitted'])->pluck('details')->map(fn ($details) => json_decode($details, true));
    expect($timeline)->toHaveCount(3)->and($timeline->filter(fn ($details) => isset($details['gps_lat']) || isset($details['gps_lng']))->count())->toBe($gone ? 0 : 3)
        ->and($timeline->pluck('task')->unique()->values()->all())->toBe([$visit->public_id]);

    // The report still opens, says that it was reached, and says why the points are missing.
    Desk::as($this, $studio, 'lila');
    $page = $this->get($visit->url.'?section=report')->assertOk()->assertSee('3.3 km')->assertDontSee('Not reached');
    $gone ? $page->assertSee('removed after 30 days')->assertDontSee('25.465900') : $page->assertDontSee('removed after 30 days')->assertSee('25.465900');
})->with(['the same day' => [0, false], '29 days' => [29, false], '31 days' => [31, true], 'a year' => [365, true]]);

test('the review points to the map only while the points are still there', function (int $days, bool $gone) {
    [$studio, $visit] = mediumVisit($this, 'Plot 12');
    $this->postJson($visit->url.'/workflow/reach', Desk::GPS)->assertOk();
    $this->postJson($visit->url.'/workflow/submit', Desk::GPS + ['boq_answer' => 'yes'])->assertOk();
    $this->travel($days)->days();
    VisitTrail::prune();

    Desk::as($this, $studio, 'lila');
    $page = $this->get($visit->url.'?section=report')->assertOk()->assertSee('was not compared with the site address');
    $gone ? $page->assertDontSee('Look at the point on the map') : $page->assertSee('Look at the point on the map');
})->with(['the same day' => [0, false], '29 days' => [29, false], '31 days' => [31, true]]);

test('an old visit that is still open keeps its steps after the clean-up', function () {
    [$studio, $visit] = mediumVisit($this);
    $this->postJson($visit->url.'/workflow/reach', Desk::GPS)->assertOk();
    $this->travel(31)->days();
    VisitTrail::prune();
    DB::table('tenant_subscriptions')->where('tenant_id', $studio['tenant'])->update(['status' => 'active', 'ends_at' => now()->addDays(10), 'grace_ends_at' => now()->addDays(13)]);
    Desk::as($this, $studio, 'vik');
    // Reached is still done: Final Submit goes through and Reached is not asked again.
    $this->postJson($visit->url.'/workflow/submit', Desk::GPS + ['boq_answer' => 'yes'])->assertOk();
    $report = mediumReport($visit);
    expect($report['reached_location'])->not->toHaveKey('lat')->and($report['checkout_location'])->toHaveKey('lat');
});

// ---------------------------------------------------------------------------------------------------------------------
// The same person again

function mediumEnquiry(array $studio, array $details, bool $public = true): object
{
    return Desk::inStudio($studio, fn () => app(LeadDirectory::class)->record($details + ['name' => 'Asha Verma', 'source' => 'organic_website'], 'form:'.Str::uuid(), null, true, publicSubmission: $public));
}

test('the lead with the same phone is found before an older one with the same email', function (array $older, array $newer, array $sent, string $goesTo) {
    $studio = Desk::studio($this);
    $leads = [];
    foreach (['older' => $older, 'newer' => $newer] as $key => $contact) {
        $leads[$key] = Desk::inStudio($studio, fn () => app(LeadDirectory::class)->record(['name' => ucfirst($key), 'source' => 'manual'] + $contact, 'manual:'.Str::uuid(), $studio['owner']->user->id));
        if ($contact['archived'] ?? false) {
            DB::table('leads')->where('id', $leads[$key]->id)->update(['archived_at' => now()]);
        }
        if (isset($contact['also'])) {
            DB::table('leads')->where('id', $leads[$key]->id)->update(['submission_count' => 2] + $contact['also']);
        }
    }
    $found = mediumEnquiry($studio, $sent);
    expect($goesTo === 'new' ? ! in_array($found->id, [$leads['older']->id, $leads['newer']->id], true) : $found->id === $leads[$goesTo]->id)->toBeTrue();
})->with([
    'phone of the newer, email of the older' => [['email' => 'home@verma.test'], ['phone' => '9811100001'], ['phone' => '9811100001', 'email' => 'home@verma.test'], 'newer'],
    'phone of the older, email of the newer' => [['phone' => '9811100001'], ['email' => 'home@verma.test'], ['phone' => '9811100001', 'email' => 'home@verma.test'], 'older'],
    'only the email is known' => [['email' => 'home@verma.test'], ['phone' => '9811100002'], ['phone' => '9811100001', 'email' => 'home@verma.test'], 'older'],
    'a further phone beats an email' => [['email' => 'home@verma.test'], ['phone' => '9811100009', 'also' => ['alternate_phones' => '["9811100001"]']], ['phone' => '9811100001', 'email' => 'home@verma.test'], 'newer'],
    'its own phone beats a further phone' => [['phone' => '9811100009', 'also' => ['alternate_phones' => '["9811100001"]']], ['phone' => '9811100001'], ['phone' => '9811100001'], 'newer'],
    'an open lead before an archived one' => [['phone' => '9811100001', 'archived' => true], ['email' => 'home@verma.test'], ['phone' => '9811100001', 'email' => 'home@verma.test'], 'newer'],
    'nobody known' => [['phone' => '9811100008'], ['email' => 'other@verma.test'], ['phone' => '9811100001', 'email' => 'home@verma.test'], 'new'],
]);

test('another person with the same phone is named on the lead', function (string $second, bool $named) {
    $studio = Desk::studio($this);
    $first = mediumEnquiry($studio, ['name' => 'Ravi Kumar', 'phone' => '9811100001']);
    $again = mediumEnquiry($studio, ['name' => $second, 'phone' => '9811100001']);
    expect($again->id)->toBe($first->id)->and($again->name)->toBe('Ravi Kumar');
    expect(Desk::inStudio($studio, fn () => app(LeadDirectory::class)->otherNames($again)))->toBe($named ? [Str::squish($second)] : []);
    Desk::as($this, $studio, 'owner');
    $page = $this->get(MEDIUM_APP.'/leads/'.$again->url_reference)->assertOk();
    $named ? $page->assertSee('Also enquired: '.Str::squish($second))->assertSee('Name '.Str::squish($second)) : $page->assertDontSee('Also enquired');
})->with([
    'the wife' => ['Priya Kumar', true], 'a colleague' => ['Sunil Mehta', true], 'Hindi name' => ['प्रिया', true], 'two spaces' => ['Priya  Kumar', true],
    'the same' => ['Ravi Kumar', false], 'small letters' => ['ravi kumar', false], 'only the first name' => ['Ravi', false], 'with a title in full' => ['Ravi Kumar Singh', false],
]);

test('a lead linked to the wrong client can be taken off it and put back', function () {
    $studio = Desk::studio($this);
    $client = DB::table('clients')->insertGetId(['tenant_id' => $studio['tenant'], 'public_id' => (string) Str::ulid(), 'name' => 'Old Client', 'phone' => '+919811100001', 'created_by' => $studio['owner']->user->id, 'created_at' => now(), 'updated_at' => now()]);
    $lead = mediumEnquiry($studio, ['name' => 'Somebody Else', 'phone' => '9811100001']);
    $url = MEDIUM_APP.'/leads/'.$lead->url_reference;
    $link = fn () => DB::table('leads')->where('id', $lead->id)->value('client_id');
    expect((int) $link())->toBe($client);

    // Only those who see every lead decide this.
    DB::table('leads')->where('id', $lead->id)->update(['assignee_id' => $studio['sara']->id]);
    foreach (['sara', 'vera', 'vik', 'esha'] as $who) {
        Desk::as($this, $studio, $who);
        $this->post($url.'/client/unlink')->assertForbidden();
    }
    Desk::as($this, $studio, 'sara');
    $this->get($url)->assertOk()->assertSee('Existing client')->assertDontSee('Not this client');
    expect((int) $link())->toBe($client);

    Desk::as($this, $studio, 'mona');
    $this->get($url)->assertOk()->assertSee('Not this client');
    $this->post($url.'/client/unlink')->assertRedirect();
    expect($link())->toBeNull();
    $this->get($url)->assertOk()->assertDontSee('is already a client')->assertSee('taken off the client Old Client');
    // Twice changes nothing.
    $this->post($url.'/client/unlink');
    expect($link())->toBeNull()->and(DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.client_unlinked')->count())->toBe(1);

    $this->post($url.'/client/relink')->assertRedirect();
    expect((int) $link())->toBe($client);
    $this->get($url)->assertOk()->assertSee('Not this client');
});

test('a lead that already became a project keeps its client', function () {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'accepted');
    Desk::convert($this, $studio, $lead, $quote);
    $before = DB::table('leads')->where('id', $lead->id)->value('client_id');
    Desk::as($this, $studio, 'owner');
    $this->post($lead->url.'/client/unlink');
    expect(DB::table('leads')->where('id', $lead->id)->value('client_id'))->toBe($before)
        ->and(DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.client_unlinked')->exists())->toBeFalse();
});

test('another studio cannot touch the link', function () {
    $studio = Desk::studio($this);
    $lead = mediumEnquiry($studio, ['phone' => '9811100001']);
    $stranger = Desk::studio($this);
    Desk::as($this, $stranger, 'owner');
    $this->post(MEDIUM_APP.'/leads/'.$lead->url_reference.'/client/unlink')->assertNotFound();
});

// ---------------------------------------------------------------------------------------------------------------------
// One contact, one lead: also through the API and the assistant

test('a lead saved through the API or by the assistant is not made twice', function (string $way, array $again, bool $same) {
    $studio = Desk::studio($this);
    Desk::as($this, $studio, 'owner');
    $save = function (array $contact) use ($way, $studio): string {
        if ($way === 'api') {
            return (string) $this->postJson(MEDIUM_APP.'/api/v1/leads', $contact + ['name' => 'Asha Verma', 'source' => 'manual', 'request_key' => (string) Str::uuid()])->assertSuccessful()->json('data.id');
        }
        Desk::inStudio($studio, fn () => app(AiWorkspaceActions::class)->applyLead(app(LeadDirectory::class), $studio['owner']->user, $contact + ['name' => 'Asha Verma'], requestKey: (string) Str::uuid()));

        return (string) DB::table('lead_activity')->join('leads', 'leads.id', '=', 'lead_activity.lead_id')->where('leads.tenant_id', $studio['tenant'])
            ->whereIn('kind', ['lead.created', 'lead.resubmitted'])->orderByDesc('lead_activity.id')->value('leads.public_id');
    };
    $first = $save(['phone' => '+919811100001', 'email' => 'asha@verma.test']);
    $second = $save($again);
    expect($second === $first)->toBe($same)->and(DB::table('leads')->where('tenant_id', $studio['tenant'])->count())->toBe($same ? 1 : 2);
})->with(['api', 'assistant'])->with([
    'same phone' => [['phone' => '9811100001'], true], 'same email' => [['email' => 'ASHA@verma.test'], true],
    'same phone, other email' => [['phone' => '09811100001', 'email' => 'other@verma.test'], true],
    'somebody else' => [['phone' => '9811100002', 'email' => 'ravi@verma.test'], false],
]);

test('the API says whether the lead is new, and Sales is not shown a colleague\'s lead', function () {
    $studio = Desk::studio($this);
    Desk::as($this, $studio, 'owner');
    $body = fn (): array => ['name' => 'Asha Verma', 'phone' => '+919811100001', 'source' => 'manual', 'request_key' => (string) Str::uuid()];
    $this->postJson(MEDIUM_APP.'/api/v1/leads', $body())->assertCreated()->assertJsonPath('data.duplicate', false);
    $this->postJson(MEDIUM_APP.'/api/v1/leads', $body())->assertOk()->assertJsonPath('data.duplicate', true);
    DB::table('leads')->where('tenant_id', $studio['tenant'])->update(['assignee_id' => $studio['sohan']->id]);
    Desk::as($this, $studio, 'sara');
    $refused = $this->postJson(MEDIUM_APP.'/api/v1/leads', $body())->assertConflict();
    expect($refused->json())->not->toHaveKey('data')->and((int) DB::table('leads')->where('tenant_id', $studio['tenant'])->value('submission_count'))->toBe(2);
});

test('the website script answers a known and an unknown contact alike', function () {
    $studio = Desk::studio($this);
    $siteKey = 'ssk_'.Str::lower(Str::random(20));
    DB::table('integration_connections')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $studio['tenant'], 'provider' => 'website', 'name' => 'Studio site', 'status' => 'connected',
        'site_key' => $siteKey, 'external_account_id' => 'https://studio.example', 'settings' => json_encode(['capture_forms' => true]), 'created_at' => now(), 'updated_at' => now()]);
    mediumEnquiry($studio, ['phone' => '9811100001']);
    $send = fn (string $phone, string $key) => $this->withHeaders(['Origin' => 'https://studio.example'])->postJson('http://forms.atelier.test/lead-capture/'.$siteKey,
        ['form_id' => 'contact', 'page_url' => 'https://studio.example/contact', 'fields' => ['name' => 'X', 'phone' => $phone], 'request_key' => $key])->assertOk()->json();
    $known = $send('9811100001', $key = (string) Str::ulid());
    $unknown = $send('9811100002', (string) Str::ulid());
    $twice = $send('9811100001', $key);
    expect(array_keys($known))->toBe(['status', 'reference'])->and(array_keys($unknown))->toBe(array_keys($known))
        ->and($known['status'])->toBe($unknown['status'])->and($twice)->toBe($known)
        ->and(DB::table('leads')->where('tenant_id', $studio['tenant'])->count())->toBe(2);
});

// ---------------------------------------------------------------------------------------------------------------------
// The studio logo on a dark menu

function mediumLogo(bool $clear): string
{
    $image = imagecreatetruecolor(60, 30);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagefill($image, 0, 0, $clear ? imagecolorallocatealpha($image, 0, 0, 0, 127) : imagecolorallocate($image, 255, 255, 255));
    imagefilledrectangle($image, 5, 5, 20, 20, imagecolorallocate($image, 230, 95, 10));
    imagefilledrectangle($image, 10, 10, 14, 14, imagecolorallocate($image, 255, 255, 255));
    imagefilledrectangle($image, 30, 5, 50, 20, imagecolorallocate($image, 28, 15, 6));
    $path = tempnam(sys_get_temp_dir(), 'logo');
    imagepng($image, $path);

    return $path;
}

test('black lettering of a transparent logo turns light, its colours and its background stay', function () {
    $source = mediumLogo(true);
    $before = md5_file($source);
    $made = LogoOnDark::file($source);
    $logo = imagecreatefrompng((string) $made);
    $at = fn (int $x, int $y): array => array_values(imagecolorsforindex($logo, imagecolorat($logo, $x, $y)));
    expect($at(40, 12)[0])->toBeGreaterThan(220)->and($at(7, 7))->toBe([230, 95, 10, 0])->and($at(12, 12))->toBe([255, 255, 255, 0])->and($at(1, 1)[3])->toBe(127)
        ->and(md5_file($source))->toBe($before)->and(LogoOnDark::file($source))->toBe($made);
    File::delete([$source, (string) $made]);
});

test('a logo with its own white background is left alone', function () {
    expect(LogoOnDark::file($source = mediumLogo(false)))->toBeNull();
    File::delete($source);
});

test('the dark menu shows the light lettering, a white menu and the quotation the logo as it is', function (string $theme, bool $light) {
    $studio = Desk::studio($this);
    Desk::as($this, $studio, 'owner');
    $source = mediumLogo(true);
    $this->post(MEDIUM_APP.'/settings/appearance/logo', ['logo' => UploadedFile::fake()->createWithContent('logo.png', (string) file_get_contents($source))])->assertRedirect();
    DB::table('tenants')->where('id', $studio['tenant'])->update(['ui_theme' => $theme]);
    $page = $this->get(MEDIUM_APP.'/leads')->assertOk();
    $light ? $page->assertSee('tone=light') : $page->assertDontSee('tone=light');
    expect(ClientTheme::from($theme)->hasDarkMenu())->toBe($light);
    $plain = $this->get(MEDIUM_APP.'/workspace-brand/logo')->assertOk()->baseResponse->getFile()->getContent();
    $toned = $this->get(MEDIUM_APP.'/workspace-brand/logo?tone=light')->assertOk()->baseResponse->getFile()->getContent();
    expect($plain)->toBe(file_get_contents($source))->and($toned)->not->toBe($plain);
    File::delete($source);
})->with(['Indigo' => ['ivory', false], 'own colour' => ['custom', false], 'Harbour' => ['harbor', true], 'Walnut' => ['walnut', true], 'Carbon' => ['carbon', true], 'Ember' => ['ember', true]]);

test('every theme whose menu is dark in the style sheet is known as dark', function () {
    $css = (string) file_get_contents(resource_path('css/themes.css'));
    foreach (ClientTheme::cases() as $theme) {
        $dark = preg_match('/\[data-client-theme=\''.$theme->value.'\'\][^{}]*\{[^}]*--logo-plate: #fff/', $css) === 1;
        expect($theme->hasDarkMenu())->toBe($dark, $theme->value);
    }
});
