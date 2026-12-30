<?php

// The 24 small faults of the test of 29 December 2026: leads, visits, BOQ, Meta token, panel buttons and SaaS Admin.
// Each rule is read from every side that matters: who, which spelling, before and after. The expected result of a case
// stands next to it. WhatsApp and the AI assistant have files of their own (SmallFixesWhatsAppTest, SmallFixesAiTest).

use App\Domain\Boq\BoqAccess;
use App\Domain\Boq\BoqTemplateService;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Crm\VisitMedia;
use App\Domain\Entitlements\Models\Plan;
use App\Http\Controllers\Website\LeadIntegrationWebhookController;
use App\Http\Controllers\Website\PublicWidgetController;
use App\Support\BoqReferenceImage;
use App\Support\PhoneDigits;
use App\Support\PhotoOrientation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\FakeMeta;
use Tests\Support\PanelSession;
use Tests\Support\PlanCatalogue;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class, PlanCatalogue::class);

const SMALL_APP = 'http://app.atelier.test';
const SMALL_ADMIN = 'http://admin.atelier.test';
const SMALL_AJAX = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

// ---------------------------------------------------------------------------------------------------------------------
// Phone numbers

dataset('spellings of one Indian number', [
    'ten digits' => ['9811100001'],
    'with +91' => ['+91 98111 00001'],
    'with 91' => ['919811100001'],
    'with a leading 0' => ['09811100001'],
    'with 091' => ['091-98111-00001'],
    'with 0091' => ['0091 9811100001'],
    'Hindi digits' => ['९८१११००००१'],
    'Hindi digits with +91' => ['+९१ ९८१११ ००००१'],
    'Gujarati digits' => ['૯૮૧૧૧૦૦૦૦૧'],
    'Tamil digits' => ['௯௮௧௧௧௦௦௦௦௧'],
]);

test('one person is found again however the number is typed', function (string $typed) {
    expect(LeadDirectory::normalizePhone($typed))->toBe('9811100001');
    $studio = Desk::studio($this);
    $save = fn (string $phone): object => Desk::inStudio($studio, fn () => app(LeadDirectory::class)->record(['name' => 'Meera Shah', 'source' => 'organic_website', 'phone' => $phone], 'form:'.Str::uuid(), null, true));
    $first = $save('+919811100001');
    expect($save($typed)->id)->toBe($first->id)->and($save('9811100002')->id)->not->toBe($first->id);
})->with('spellings of one Indian number');

test('numbers of other countries and broken numbers stay what they are', function (string $typed, string $key, string $field) {
    expect(PhoneDigits::key($typed))->toBe($key)->and(PhoneDigits::typed($typed))->toBe($field);
})->with([
    'Dubai with 00' => ['00971 50 123 4567', '971501234567', '+971 50 123 4567'],
    'Dubai with +' => ['+971501234567', '971501234567', '+971501234567'],
    'London with 0044' => ['00442079460000', '442079460000', '+442079460000'],
    'too short after 00' => ['0012345', '0012345', '0012345'],
    'only zeros' => ['0000000000', '0000000000', '0000000000'],
    'a word' => ['call me', '', 'call me'],
    'an extension is not cut off' => ['0091 9811100001 x12', '91981110000112', '0091 9811100001 x12'],
    'nothing' => ['', '', ''],
]);

test('a lead saved earlier with the 0091 of its number is found by the plain number', function (string $stored) {
    $studio = Desk::studio($this);
    $old = Desk::lead($studio, 'Old spelling', handOver: 'none');
    DB::table('leads')->where('id', $old->id)->update(['phone' => $stored, 'phone_normalized' => $stored]);
    $again = Desk::inStudio($studio, fn () => app(LeadDirectory::class)->record(['name' => 'Same person', 'source' => 'organic_website', 'phone' => '9811100001'], 'form:'.Str::uuid(), null, true));
    expect($again->id)->toBe($old->id);
})->with(['with 0091' => ['00919811100001'], 'with 091' => ['0919811100001'], 'plain' => ['9811100001']]);

test('the public enquiry form takes a number in Hindi digits or with 0091', function (string $typed, int $status) {
    $studio = Desk::studio($this);
    $origin = 'https://studio-'.$studio['tenant'].'.example';
    $form = Desk::inStudio($studio, fn () => app(LeadForms::class)->publish(['kind' => 'lead', 'title' => 'Consultation form', 'origins' => [$origin], 'theme' => 'orange',
        'fields' => app(LeadFormSchema::class)->fields('Project scope | text | required')]));
    $this->withHeaders(['Origin' => $origin])->postJson('http://forms.atelier.test/widget/'.$form->public_id, ['name' => 'Asha', 'phone' => $typed, 'consent' => '1',
        'request_key' => (string) Str::uuid(), 'answers' => ['field_1' => 'Kitchen']])->assertStatus($status);
    expect(DB::table('leads')->where('tenant_id', $studio['tenant'])->pluck('phone_normalized')->all())->toBe($status === 201 ? ['9811100001'] : []);
})->with([
    'plain' => ['9811100001', 201], 'Hindi digits' => ['९८१११००००१', 201], '0091' => ['0091 98111 00001', 201], '+91' => ['+919811100001', 201],
    'letters' => ['nine eight one', 422], 'too short' => ['98111', 422],
]);

test('many visitors of one office can send the form, a script cannot', function (int $sent, int $status) {
    $studio = Desk::studio($this);
    $origin = 'https://studio-'.$studio['tenant'].'.example';
    $form = Desk::inStudio($studio, fn () => app(LeadForms::class)->publish(['kind' => 'lead', 'title' => 'Consultation form', 'origins' => [$origin], 'theme' => 'orange',
        'fields' => app(LeadFormSchema::class)->fields('Project scope | text | required')]));
    RateLimiter::increment('atelier:'.config('app.env').':widget-tenant-ip-day:'.$studio['tenant'].':'.hash('sha256', '127.0.0.1'), 86400, $sent);
    $this->withHeaders(['Origin' => $origin])->postJson('http://forms.atelier.test/widget/'.$form->public_id, ['name' => 'Asha', 'phone' => '9811100001', 'consent' => '1',
        'request_key' => (string) Str::uuid(), 'answers' => ['field_1' => 'Kitchen']])->assertStatus($status);
})->with(['the first' => [0, 201], 'after 40, the old limit' => [40, 201], 'the 200th' => [199, 201], 'the 201st' => [200, 429]]);

test('the daily limits leave room for a busy day', function () {
    expect(PublicWidgetController::DAILY_ENQUIRIES_PER_NETWORK)->toBeGreaterThanOrEqual(200)
        ->and(LeadIntegrationWebhookController::DAILY_WEBSITE_LEADS)->toBeGreaterThanOrEqual(10000);
});

// ---------------------------------------------------------------------------------------------------------------------
// What the client said about the BOQ: the bell keeps it back until the visit is reviewed, as the lead page does

test('the handler of a lead reads the client answer in the bell only after the visit is approved', function (string $state, bool $told) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Alpha Client', handOver: 'none');
    Desk::visitAt($this, $studio, $lead, $state, ['boq_answer' => 'yes']);
    Desk::as($this, $studio, 'sara');
    $bell = html_entity_decode(strip_tags((string) $this->withHeaders(SMALL_AJAX)->get(SMALL_APP.'/notifications/feed')->assertOk()->json('html')));
    expect($bell)->toContain('Site visit submitted: Alpha Client');
    expect(preg_match('/BOQ[^.]{0,40}(yes|wants)|wants[^.]{0,20}BOQ/i', $bell) === 1)->toBe($told);
})->with(['waiting for the review' => ['submitted', false], 'sent back to the visitor' => ['needs_follow_up', false], 'approved' => ['approved', true]]);

// ---------------------------------------------------------------------------------------------------------------------
// Photos and videos of a visit

/** A photo 40 wide and 20 high as the sensor saw it: red on its left half, blue on its right, with the camera's note. */
function smallPhoto(string $type, int $side, bool $little = true): string
{
    $image = imagecreatetruecolor(40, 20);
    imagefilledrectangle($image, 0, 0, 19, 19, imagecolorallocate($image, 220, 20, 20));
    imagefilledrectangle($image, 20, 0, 39, 19, imagecolorallocate($image, 20, 20, 220));
    ob_start();
    $type === 'webp' ? imagewebp($image, null, 100) : imagejpeg($image, null, 95);
    $bytes = (string) ob_get_clean();
    $note = $little ? 'II*'."\0".pack('V', 8).pack('v', 1).pack('vvVvv', 0x0112, 3, 1, $side, 0).pack('V', 0)
        : 'MM'."\0*".pack('N', 8).pack('n', 1).pack('nnNnn', 0x0112, 3, 1, $side, 0).pack('N', 0);
    if ($type === 'webp') {
        $chunk = 'EXIF'.pack('V', strlen($note)).$note;

        return 'RIFF'.pack('V', strlen($bytes) - 8 + strlen($chunk)).substr($bytes, 8).$chunk;
    }

    return "\xFF\xD8\xFF\xE1".pack('n', strlen($note) + 8)."Exif\0\0".$note.substr($bytes, 2);
}

/** Where the red half is once the photo stands the right way up. */
function smallRedSide(GdImage $image): string
{
    [$w, $h] = [imagesx($image), imagesy($image)];
    foreach (['left' => [2, $h / 2], 'right' => [$w - 3, $h / 2], 'top' => [$w / 2, 2], 'bottom' => [$w / 2, $h - 3]] as $side => [$x, $y]) {
        $opposite = ['left' => [$w - 3, $h / 2], 'right' => [2, $h / 2], 'top' => [$w / 2, $h - 3], 'bottom' => [$w / 2, 2]][$side];
        $red = fn (array $at): bool => (imagecolorat($image, (int) $at[0], (int) $at[1]) >> 16 & 255) > 128;
        if ($red([$x, $y]) && ! $red($opposite) && ($side === 'left' || $side === 'right') === ($w > $h)) {
            return $side;
        }
    }

    return 'nowhere';
}

dataset('sides a phone can be held', [
    // side, width x height when upright, where the red half then is
    'upright' => [1, '40x20', 'left'], 'mirrored' => [2, '40x20', 'right'], 'upside down' => [3, '40x20', 'right'], 'mirrored upside down' => [4, '40x20', 'left'],
    'mirrored, turned left' => [5, '20x40', 'top'], 'turned right' => [6, '20x40', 'top'], 'mirrored, turned right' => [7, '20x40', 'bottom'], 'turned left' => [8, '20x40', 'bottom'],
]);

test('a photo keeps the side the phone was held on', function (int $side, string $size, string $red) {
    foreach (['jpeg' => true, 'webp' => false] as $type => $little) {
        $bytes = smallPhoto($type, $side, $little);
        expect(PhotoOrientation::of($bytes))->toBe($side);
        $upright = PhotoOrientation::upright(imagecreatefromstring($bytes), $bytes);
        expect(imagesx($upright).'x'.imagesy($upright))->toBe($size)->and(smallRedSide($upright))->toBe($red);
    }
})->with('sides a phone can be held');

test('a photo without a readable note stays as it is', function (string $bytes) {
    expect(PhotoOrientation::of($bytes))->toBe(1);
})->with([
    'nothing' => [''], 'not a photo' => ['hello'], 'cut off' => fn () => substr(smallPhoto('jpeg', 6), 0, 24), 'cut off inside the note' => fn () => substr(smallPhoto('jpeg', 6), 0, 14),
    'side 9 does not exist' => fn () => smallPhoto('jpeg', 9), 'a png' => fn () => UploadedFile::fake()->image('a.png', 8, 8)->get(),
    'a webp with a broken size' => ["RIFF\x10\0\0\0WEBPEXIF\xFF\xFF\xFF\xFF"],
]);

/** A visit of today with its folder, and the address its files go to. */
function smallVisit(TestCase $test, array $studio): string
{
    $visit = Desk::visitAt($test, $studio, Desk::lead($studio, 'Photo Client', handOver: 'none'), 'started');
    Desk::as($test, $studio, 'vik');

    return $visit->url;
}

test('an uploaded photo of a visit is stored upright', function () {
    $url = smallVisit($this, Desk::studio($this));
    $file = $this->postJson($url.'/attachments', ['files' => [UploadedFile::fake()->createWithContent('wall.jpg', smallPhoto('jpeg', 6))]])->assertCreated()->json('attachments.0');
    $stored = storage_path('app/private/'.DB::table('lead_task_attachments')->where('public_id', $file['id'])->value('stored_path'));
    $image = imagecreatefromwebp($stored);
    expect($file['mime_type'])->toBe('image/webp')->and(imagesx($image).'x'.imagesy($image))->toBe('20x40')->and(smallRedSide($image))->toBe('top');
    $this->deleteJson($url.'/attachments/'.$file['id'])->assertOk();
});

test('a reference picture of a BOQ item is stored upright too', function () {
    $stored = (new ReflectionMethod(BoqReferenceImage::class, 'encodeWebp'))->invoke(null, smallPhoto('jpeg', 8), 'image/jpeg', 800, 90);
    $image = imagecreatefromstring($stored);
    expect(imagesx($image))->toBeLessThan(imagesy($image))->and(smallRedSide($image))->toBe('bottom');
});

test('a video is kept as the phone made it when the server cannot convert', function (string $name, string $brand, string $mime) {
    $url = smallVisit($this, Desk::studio($this));
    config(['visit_media.ffmpeg' => 'no-such-program-'.Str::random(6)]);
    expect(VisitMedia::converts())->toBeFalse();
    $bytes = pack('N', 24).'ftyp'.$brand.pack('N', 512).$brand.'mp41'.pack('N', 8).'free'.str_repeat("\0", 64);
    $file = $this->postJson($url.'/attachments', ['files' => [UploadedFile::fake()->createWithContent($name, $bytes)]])->assertCreated()->json('attachments.0');
    $row = DB::table('lead_task_attachments')->where('public_id', $file['id'])->first();
    expect($file['mime_type'])->toBe($mime)->and((string) file_get_contents(storage_path('app/private/'.$row->stored_path)))->toBe($bytes)
        ->and($row->stored_path)->toEndWith('.'.pathinfo($name, PATHINFO_EXTENSION));
    $this->get(str_replace('/attachments', '', $url).'/files/'.$file['id'].'?inline=1')->assertOk()->assertHeader('Content-Type', $mime);
    // A page can never be sent as a "video".
    $this->postJson($url.'/attachments', ['files' => [UploadedFile::fake()->createWithContent('x.mp4', '<html><script>alert(1)</script></html>')]])->assertUnprocessable();
    $this->deleteJson($url.'/attachments/'.$file['id'])->assertOk();
})->with(['android' => ['hall.mp4', 'isom', 'video/mp4'], 'iphone' => ['hall.mov', 'qt  ', 'video/quicktime']]);

test('whether the server can convert is asked once an hour', function () {
    config(['visit_media.ffmpeg' => 'no-such-program-'.Str::random(6)]);
    expect(VisitMedia::converts())->toBeFalse();
    Cache::put('visit-media:converts:'.md5((string) config('visit_media.ffmpeg')), 1, 60);
    expect(VisitMedia::converts())->toBeTrue();
});

// ---------------------------------------------------------------------------------------------------------------------
// The Meta access token is told before it ends

test('the bell tells in time that the Meta access token ends', function (?int $days, ?string $title, array $row = []) {
    $fixture = $this->integrationFixture();
    $connection = (new FakeMeta)->connect((int) $fixture['tenant']->id, $row);
    $settings = json_decode($connection->settings, true);
    $settings['health']['expires_at'] = $days === null ? 0 : now()->addDays($days)->timestamp;
    DB::table('integration_connections')->where('id', $connection->id)->update(['settings' => json_encode($settings)]);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $bell = (string) $this->withHeaders(SMALL_AJAX)->get(SMALL_APP.'/notifications/feed')->assertOk()->json('html');
    $title === null ? expect($bell)->not->toContain('The Meta access token') : expect($bell)->toContain($title);
})->with([
    'never ends' => [null, null], 'in 20 days' => [20, null], 'in 13 days' => [13, 'The Meta access token ends on'], 'tomorrow' => [1, 'The Meta access token ends on'],
    'ended yesterday' => [-1, 'The Meta access token has ended'],
    'Meta refused it already' => [3, null, ['status' => 'needs_attention']], 'paused by the studio' => [3, null, ['status' => 'paused']],
]);

test('only who may look after integrations is told about the token', function (string $who, bool $told) {
    $studio = Desk::studio($this);
    Desk::plan($studio, ['meta_integration' => true]);
    $connection = (new FakeMeta)->connect($studio['tenant']);
    DB::table('integration_connections')->where('id', $connection->id)->update(['settings' => json_encode(['health' => ['expires_at' => now()->addDays(3)->timestamp]])]);
    Desk::as($this, $studio, $who);
    $bell = (string) $this->withHeaders(SMALL_AJAX)->get(SMALL_APP.'/notifications/feed')->assertOk()->json('html');
    expect(str_contains($bell, 'The Meta access token'))->toBe($told);
})->with(['Owner' => ['owner', true], 'Sales' => ['sara', false], 'Estimator' => ['esha', false], 'Viewer' => ['vera', false], 'Site Visitor' => ['vik', false]]);

// ---------------------------------------------------------------------------------------------------------------------
// Buttons of the panel

test('"Open lead" on a BOQ and on its quotations opens a page for everybody who sees it', function (string $who, string $page) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Alpha Client');
    Desk::give($studio, $lead, 'esha');
    $boq = Desk::boq($studio, $lead);
    Desk::quote($studio, $boq);
    Desk::as($this, $studio, $who);
    $expected = $page === 'lead' ? '/leads/'.$lead->url_reference : '/boqs/leads/'.$lead->url_reference;
    foreach (['/boqs/'.$boq['scope'], '/quotations?scope='.$boq['scope'], '/quotations?lead='.$lead->url_reference] as $path) {
        $html = (string) $this->followingRedirects()->get(SMALL_APP.$path)->assertOk()->getContent();
        expect($html)->toContain('href="'.SMALL_APP.$expected.'"');
    }
    $this->get(SMALL_APP.$expected)->assertOk();
})->with([
    'Owner' => ['owner', 'lead'], 'Manager' => ['mona', 'lead'], 'BOQ Lead' => ['bela', 'boq'], 'BOQ Maker' => ['esha', 'boq'], 'Viewer' => ['vera', 'boq'],
]);

test('snooze and resume say what happened', function () {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Call Client', handOver: 'none');
    Desk::as($this, $studio, 'sara');
    $this->post(SMALL_APP.'/follow-ups', ['lead' => $lead->public_id, 'assignee' => $studio['sara']->public_id, 'work_form' => 'new', 'tz' => 'Asia/Kolkata', 'task_type' => 'call',
        'title' => 'Discuss tiles', 'priority' => 'high', 'work_date' => now('Asia/Kolkata')->addDay()->toDateString(), 'work_time' => '10:00', 'request_key' => (string) Str::uuid()])->assertRedirect();
    $url = SMALL_APP.'/follow-ups/'.$lead->public_id.'/'.DB::table('lead_tasks')->where('lead_id', $lead->id)->value('public_id').'/snooze';
    $this->patch($url)->assertRedirect(SMALL_APP.'/follow-ups?due=snoozed');
    $this->get(SMALL_APP.'/follow-ups?due=snoozed')->assertOk()->assertSee('Follow-up snoozed for 2 hours.');
    $this->patch($url, ['resume' => 1])->assertRedirect(SMALL_APP.'/follow-ups?due=open');
    $this->get(SMALL_APP.'/follow-ups?due=open')->assertOk()->assertSee('Follow-up is open again.');
});

test('a new lead status returns to the page it was added on', function (array $from, string $to) {
    $studio = Desk::studio($this);
    Desk::as($this, $studio, 'owner');
    $this->post(SMALL_APP.'/leads/statuses', $from + ['status_name' => 'Warm '.Str::random(4), 'stage' => 'active'])->assertRedirect(SMALL_APP.$to);
    $this->get(SMALL_APP.$to)->assertOk()->assertSee('Lead status added.');
})->with(['Leads' => [[], '/leads'], 'Archive' => [['from_archive' => 1], '/archive'], 'Lead statuses' => [['from_statuses' => 1], '/settings/lead-statuses']]);

test('the archive page sends its own name with the status form, the leads page does not', function () {
    $studio = Desk::studio($this);
    Desk::as($this, $studio, 'owner');
    $this->get(SMALL_APP.'/archive')->assertOk()->assertSee('name="from_archive"', false);
    $this->get(SMALL_APP.'/leads')->assertOk()->assertDontSee('name="from_archive"', false);
});

test('the contact address of the website opens the contact pop-up', function () {
    $this->get('http://www.atelier.test/contact')->assertRedirect('http://www.atelier.test#contact');
});

// ---------------------------------------------------------------------------------------------------------------------
// SaaS Admin

test('saving a member without a change says so on the page of the company', function (array $change, bool $saved, string $says) {
    $fixture = $this->entitlementFixture();
    $user = Desk::member((int) $fixture['tenant']->id, 'sales', 'Sara Sales');
    $this->withCredentials();
    $this->signIntoPanel($fixture['actor']);
    $company = SMALL_ADMIN.'/companies/'.$fixture['tenant']->public_id;
    $input = $change + ['request_key' => (string) Str::uuid(), 'revision' => 1, 'role' => 'sales', 'status' => 'active'];
    $answer = $this->from($company)->patch($company.'/members/'.$user->public_id, $input);
    expect($answer->status())->toBe(302)->and((string) $answer->headers->get('Location'))->toContain('/companies/');
    $this->get((string) $answer->headers->get('Location'))->assertOk()->assertSee($says);
    // The API still answers with its own code.
    if (! $saved) {
        $this->patchJson(SMALL_ADMIN.'/api/v1/platform/companies/'.$fixture['tenant']->public_id.'/members/'.$user->public_id, ['request_key' => (string) Str::uuid()] + $input)->assertConflict();
    }
})->with([
    'nothing changed' => [[], false, 'The membership already has this role and status.'],
    'a page that is out of date' => [['revision' => 9, 'role' => 'manager'], false, 'This company changed. Refresh before making another change.'],
    'a new role' => [['role' => 'manager'], true, 'Membership updated and sessions revoked.'],
]);

test('the dashboard card of the periods opens a page its reader may see', function (string $role, string $page) {
    $this->withCredentials();
    $this->planActor($role);
    $html = (string) $this->get(SMALL_ADMIN.'/')->assertOk()->getContent();
    if (str_contains($html, 'Periods ending in 7 days')) {
        expect($html)->toContain('href="'.SMALL_ADMIN.$page.'"');
    }
    $this->get(SMALL_ADMIN.$page)->assertOk();
})->with(['Owner' => ['owner', '/renewals'], 'Finance' => ['finance', '/subscriptions'], 'Operations' => ['operations', '/renewals']]);

test('a company whose plan ended stays on the renewals list for 90 days', function (string $status, int $endedDaysAgo, bool $listed, string $company = 'active') {
    $fixture = $this->entitlementFixture();
    $tenant = (int) $fixture['tenant']->id;
    $this->withCredentials();
    $this->signIntoPanel($fixture['actor']);
    $counter = function (): int {
        $this->app->forgetScopedInstances();

        return (int) $this->getJson(SMALL_ADMIN.'/api/v1/platform/dashboard')->assertOk()->json('metrics.Periods ending in 7 days', 0);
    };
    DB::table('tenants')->where('id', $tenant)->update(['status' => $company]);
    DB::table('tenant_subscriptions')->where('tenant_id', $tenant)->update(['status' => $status, 'suspended_from' => $status === 'suspended' ? 'trial' : null, 'starts_at' => now()->subDays(200), 'ends_at' => now()->subDays($endedDaysAgo), 'grace_ends_at' => now()->subDays($endedDaysAgo)]);
    DB::table('renewal_work')->where('tenant_id', $tenant)->delete();
    DB::table('renewal_work')->insert(['tenant_id' => $tenant, 'subscription_id' => DB::table('tenant_subscriptions')->where('tenant_id', $tenant)->value('id'),
        'kind' => 'trial-end', 'due_at' => DB::table('tenant_subscriptions')->where('tenant_id', $tenant)->value('ends_at'), 'created_at' => now()]);
    $this->artisan('renewals:refresh')->assertSuccessful();
    expect(DB::table('renewal_work')->where('tenant_id', $tenant)->whereNull('resolved_at')->exists())->toBe($listed);
    $rows = collect($this->getJson(SMALL_ADMIN.'/api/v1/platform/renewals?per_page=100')->assertOk()->json('data'))->pluck('company');
    expect($rows->contains($fixture['tenant']->public_id))->toBe($listed);
    if ($listed && $status === 'expired') {
        $this->get(SMALL_ADMIN.'/renewals')->assertOk()->assertSee('Ended '.$endedDaysAgo.'d ago');
        $with = $counter();
        DB::table('renewal_work')->where('tenant_id', $tenant)->delete();
        expect($counter())->toBe($with);
    }
})->with([
    'ended 1 day ago' => ['expired', 1, true], 'ended 89 days ago' => ['expired', 89, true], 'ended 91 days ago' => ['expired', 91, false],
    'company suspended' => ['expired', 1, false, 'suspended'], 'subscription suspended' => ['suspended', 1, false],
]);

test('the plan cards tell what a plan has not, and whether it is bigger or smaller', function (int $other, string $label) {
    $fixture = $this->entitlementFixture();
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['monthly_amount_minor' => 200000, 'annual_amount_minor' => 2000000, 'site_visit' => true]);
    $target = Plan::factory()->create();
    $target->forceFill(['status' => 'published', 'published_version_id' => $target->latest_version_id])->save();
    DB::table('plan_versions')->where('id', $target->latest_version_id)->update(['name' => 'Other plan', 'monthly_amount_minor' => $other, 'annual_amount_minor' => $other * 10, 'site_visit' => false]);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $html = (string) $this->get(SMALL_APP.'/billing')->assertOk()->getContent();
    expect(preg_replace('/\s+/', ' ', $html))->toContain($label.' Other plan');
    // A line that says "No" never carries the tick, and one that says anything else never the cross.
    preg_match_all('#<li class="(is-off|)">\s*(<svg.*?</svg>)(.*?)</li>#s', $html, $lines, PREG_SET_ORDER);
    expect($lines)->not->toBeEmpty();
    foreach ($lines as [, $class, , $text]) {
        expect($class === 'is-off')->toBe(preg_match('/:\s*No\s*$/', trim(preg_replace('/\s+/', ' ', strip_tags($text)))) === 1, trim(strip_tags($text)));
    }
})->with(['a bigger plan' => [500000, 'Upgrade to'], 'a smaller plan' => [50000, 'Switch to']]);

// ---------------------------------------------------------------------------------------------------------------------
// An archived BOQ gives its place in the plan back

test('the plan counts the BOQs in use, not the archived ones', function () {
    $studio = Desk::studio($this);
    Desk::plan($studio, ['boq_limit' => 2]);
    $one = Desk::boq($studio, Desk::lead($studio, 'Client One'));
    Desk::boq($studio, Desk::lead($studio, 'Client Two'));
    $third = Desk::lead($studio, 'Client Three');
    $change = fn (string $status, array $boq) => Desk::inStudio($studio, fn (): array => app(BoqTemplateService::class)->mutate('update', ['name' => 'Client One BOQ', 'status' => $status, 'revision' => (int) DB::table('boq_templates')->where('public_id', $boq['scope'])->value('revision'), 'request_key' => (string) Str::uuid()], $boq['scope']));
    expect(BoqAccess::boqsUsed($studio['tenant']))->toBe(2)
        ->and(fn () => Desk::boq($studio, $third))->toThrow(ValidationException::class, 'up to 2 lead BOQs');

    $change('archived', $one);
    expect(BoqAccess::boqsUsed($studio['tenant']))->toBe(1);
    Desk::boq($studio, $third);
    expect(BoqAccess::boqsUsed($studio['tenant']))->toBe(2)
        // Full again: bringing the first one back would be a third.
        ->and(fn () => $change('active', $one))->toThrow(ValidationException::class, 'up to 2 lead BOQs');
    Desk::plan($studio, ['boq_limit' => 3]);
    $change('active', $one);
    expect(BoqAccess::boqsUsed($studio['tenant']))->toBe(3);
    // 0 is a plan without a limit.
    Desk::plan($studio, ['boq_limit' => 0]);
    Desk::boq($studio, Desk::lead($studio, 'Client Four'));
    expect(BoqAccess::boqsUsed($studio['tenant']))->toBe(4);
});
