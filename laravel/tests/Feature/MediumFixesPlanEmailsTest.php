<?php

use App\Domain\Billing\ManualSubscriptionPayments;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Platform\Actions\SaasEmails;
use App\Domain\Platform\Models\SoftwareProduct;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\PlanStates;

/*
 * The emails an owner gets about the plan: one per moment, never about old history, and none that is no longer true
 * when it leaves. Also: what the SaaS Admin may write on a software page, and what the website promises.
 */
uses(DatabaseTransactions::class, PlanStates::class);

const PLAN_MAIL_TYPES = ['trial-ending', 'plan-grace', 'plan-ended'];

beforeEach(function () {
    $this->withCredentials();
    $this->withoutMiddleware(ThrottleRequests::class);
    ['actor' => $this->admin, 'tenant' => $this->company, 'user' => $this->owner, 'plan' => $this->plan] = $this->entitlementFixture();
    $this->tenantId = (int) $this->company->id;
    DB::table('saas_email_outbox')->update(['state' => 'sent']);
});

/** @return list<string> the plan emails queued for the company */
function planMails(int $tenantId, ?string $state = null): array
{
    return DB::table('saas_email_outbox')->where('tenant_id', $tenantId)->whereIn('template', PLAN_MAIL_TYPES)
        ->when($state, fn ($mails) => $mails->where('state', $state))->orderBy('id')->pluck('template')->all();
}

test('P9 the owner gets the right email for each moment, once', function (string $state, array $expected) {
    $this->planState($this->tenantId, $state);
    $this->artisan('renewals:refresh')->assertSuccessful();
    expect(planMails($this->tenantId))->toBe($expected);
    $this->artisan('renewals:refresh')->assertSuccessful();
    $this->travel(3)->hours();
    $this->artisan('renewals:refresh')->assertSuccessful();
    expect(planMails($this->tenantId))->toBe($expected);

    // What was queued really leaves, with every placeholder filled in.
    app(SaasEmails::class)->deliver(app(PlatformSettings::class));
    expect(planMails($this->tenantId, 'sent'))->toBe($expected);
})->with([
    'trial with many days left' => ['trial', []],
    'trial about to end' => ['trial, 2 days left', ['trial-ending']],
    'trial over since yesterday' => ['trial over', ['plan-ended']],
    'trial over long ago' => ['trial over long ago', []],
    'paid period running' => ['paid', []],
    'extra days, not refreshed yet' => ['paid, extra days', ['plan-grace']],
    'extra days' => ['extra days', ['plan-grace']],
    'paid period over since yesterday' => ['paid, over', ['plan-ended']],
    'paid period over long ago' => ['over long ago', []],
    'on hold' => ['on hold', []],
]);

test('P9 a free plan and a closed company get none of these emails', function () {
    $free = $this->planOnSale('Free Starter', 0);
    $this->planState($this->tenantId, 'extra days');
    DB::table('tenant_subscriptions')->where('tenant_id', $this->tenantId)->update(['plan_id' => $free->id, 'plan_version_id' => $free->published_version_id]);
    ['tenant' => $closed] = $this->entitlementFixture();
    $this->planState((int) $closed->id, 'extra days');
    DB::table('tenants')->where('id', $closed->id)->update(['status' => 'suspended']);
    $this->artisan('renewals:refresh')->assertSuccessful();
    expect(planMails($this->tenantId))->toBe([])->and(planMails((int) $closed->id))->toBe([]);
});

test('P9 an email that is no longer true when it leaves is not sent', function (string $state, string $template) {
    $this->planState($this->tenantId, $state);
    $this->artisan('renewals:refresh')->assertSuccessful();
    expect(planMails($this->tenantId, 'pending'))->toBe([$template]);
    // Paid or extended in between.
    $this->planState($this->tenantId, 'paid');
    app(SaasEmails::class)->deliver(app(PlatformSettings::class));
    expect(planMails($this->tenantId, 'skipped'))->toBe([$template]);
})->with([['trial, 2 days left', 'trial-ending'], ['extra days', 'plan-grace'], ['paid, over', 'plan-ended']]);

test('P9 the next period gets its own emails', function () {
    $this->planState($this->tenantId, 'extra days');
    $this->artisan('renewals:refresh')->assertSuccessful();
    $this->travel(40)->days();
    $this->planState($this->tenantId, 'extra days');
    $this->artisan('renewals:refresh')->assertSuccessful();
    expect(planMails($this->tenantId))->toBe(['plan-grace', 'plan-grace']);
});

test('P9 a refused bank transfer is told to the owner with the reason', function (?string $note, string $reason) {
    Storage::fake('local');
    config(['company_documents.scanner' => null, 'company_documents.required' => false]);
    app(PlatformSettings::class)->change('gateway', fn (array $saved): array => ['manual_payment_enabled' => true, 'razorpay_enabled' => false, 'bank_account_holder' => 'Atelier', 'bank_name' => 'Bank',
        'bank_account_number' => '50100123456789', 'bank_ifsc' => 'HDFC0001234'] + $saved);
    $this->signIntoPanel($this->owner);
    $this->post('http://app.atelier.test/billing/bank-transfer', ['plan_version' => $this->plan->publishedVersion->public_id, 'cycle' => 'monthly', 'request_key' => (string) Str::uuid(), 'transaction_id' => 'UTR-MAIL-1',
        'proof' => UploadedFile::fake()->createWithContent('proof.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII=', true))])->assertRedirect();
    $payment = DB::table('manual_subscription_payments')->where('tenant_id', $this->tenantId)->sole();
    app(ManualSubscriptionPayments::class)->review($this->admin, $payment->public_id, false, $note);
    $mail = DB::table('saas_email_outbox')->where('tenant_id', $this->tenantId)->where('template', 'payment-rejected')->sole();
    expect(json_decode($mail->bindings, true))->toMatchArray(['amount' => '₹100.00', 'reason' => $reason]);
    app(SaasEmails::class)->deliver(app(PlatformSettings::class));
    expect(DB::table('saas_email_outbox')->where('id', $mail->id)->value('state'))->toBe('sent');
})->with([
    'with a reason' => ['The amount is ₹50 short.', 'The amount is ₹50 short.'],
    'without one' => [null, 'We did not find this payment in our account.'],
]);

// ---------------------------------------------------------------- S1 software page texts

test('S1 the software page takes ordinary signs and refuses only HTML tags', function (string $text, bool $accepted) {
    $this->signIntoPanel($this->admin);
    $answer = $this->from('http://admin.atelier.test/software/new')->postJson('http://admin.atelier.test/software', [
        'request_key' => (string) Str::uuid(), 'name' => 'Sign Desk', 'slug' => 'sign-desk', 'category' => 'Clinics', 'icon' => 'group', 'summary' => $text, 'hero_title' => 'Every appointment.',
        'hero_accent' => 'No missed calls.', 'hero_text' => 'Book and remind.', 'status' => 'published', 'position' => 60, 'pricing_source' => 'custom', 'pricing_note' => 'Without GST.',
        'login_mode' => 'link', 'login_url' => 'https://clinic.example.test/login', 'register_url' => '', 'highlights' => [['value' => '24x7', 'label' => 'Online booking']],
        'features' => [['icon' => 'group', 'title' => 'Book', 'text' => 'Day view.', 'points' => 'Reminders']],
        'plans' => [['name' => 'Basic', 'users' => '2 Users', 'price' => '4999', 'tax' => '+ GST', 'period' => 'per year', 'features' => 'Booking page']], 'faqs' => [['q' => 'App?', 'a' => 'In the browser.']],
    ]);
    if (! $accepted) {
        $answer->assertUnprocessable()->assertJsonFragment(['Write plain text here, without HTML tags.']);
        expect(SoftwareProduct::query()->where('slug', 'sign-desk')->exists())->toBeFalse();

        return;
    }
    expect($answer->getStatusCode())->toBeLessThan(400);
    $this->get('http://www.atelier.test/software/sign-desk')->assertOk()->assertSee($text);
})->with([
    'smaller than a price' => ['Setup in < 5 days', true],
    'bigger and smaller' => ['Teams > 3 and < 50', true],
    'a heart' => ['Made with <3', true],
    'an arrow' => ['Lead -> Quote <- Client', true],
    'and sign and quotes' => ['Design & Build "fast"', true],
    'a bold tag' => ['A <b>bold</b> claim', false],
    'a script' => ['Hi <script>alert(1)</script>', false],
    'a closing tag' => ['Broken</div>', false],
    'a comment' => ['Hidden <!-- note -->', false],
    'a tag with a space' => ['Trick < img src=x onerror=alert(1)>', false],
]);

// ---------------------------------------------------------------- P13 the website says only what is true

test('P13 the website promises nothing the software does not do', function (string $page) {
    $html = Str::lower(strip_tags((string) $this->get('http://www.atelier.test'.$page)->assertOk()->getContent()));
    foreach (['14-day free trial', '14 day free trial', 'pro-rated', 'prorated', 'pro rata'] as $claim) {
        expect($html)->not->toContain($claim);
    }
})->with(['/', '/pricing', '/features']);
