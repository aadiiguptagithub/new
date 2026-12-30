<?php

use App\Domain\Billing\SaasInvoiceDocument;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Platform\Actions\SaasEmails;
use App\Domain\Tenancy\PaperColors;
use App\Infrastructure\Billing\RazorpayAccount;
use App\Support\AmountInWords;
use App\Support\PhpPdf;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const LINK_ADMIN = 'http://admin.atelier.test';

/** A paid Razorpay invoice of the fixture company. */
function linkInvoice(object $test, array $more = []): object
{
    $number = 'ABQ-RZ-'.Str::ulid();
    DB::table('saas_invoices')->insert($more + [
        'number' => $number, 'tenant_id' => $test->company->id, 'plan_version_id' => $test->version, 'company_name' => $test->company->name,
        'plan_name' => 'Studio', 'source' => 'checkout', 'source_id' => random_int(900_000_000, 999_999_999), 'channel' => 'razorpay', 'cycle' => 'annual',
        'amount_minor' => 12_34_567_50, 'currency' => 'INR', 'provider_account' => (new RazorpayAccount('rzp_test_link', '', 'acc_link', null))->fingerprint(), 'provider_payment_id' => 'pay_'.Str::random(14), 'issued_at' => now()->subDay(),
    ]);

    return DB::table('saas_invoices')->where('number', $number)->sole();
}

/** @return list<array{to: string, subject: string, text: string, html: string}> */
function linkMails(): array
{
    return collect(app('mailer')->getSymfonyTransport()->messages())->map(function ($sent): array {
        $mail = $sent->getOriginalMessage();

        return ['to' => $mail->getTo()[0]->getAddress(), 'subject' => (string) $mail->getSubject(), 'text' => (string) $mail->getTextBody(), 'html' => (string) $mail->getHtmlBody()];
    })->values()->all();
}

beforeEach(function () {
    $this->withCredentials();
    config(['mail.default' => 'array', 'boq.chromium_binary' => false]);
    $fixture = $this->entitlementFixture();
    [$this->company, $this->owner, $this->admin] = [$fixture['tenant'], $fixture['user'], $fixture['actor']];
    $this->version = (int) DB::table('plan_versions')->min('id');
    DB::table('saas_email_outbox')->where('state', 'pending')->update(['state' => 'skipped']);
});

test('the link opens only the invoice it was made for, and only while it is valid', function (string $case, int $status) {
    $invoice = linkInvoice($this);
    $other = linkInvoice($this);
    $link = app(SaasInvoiceDocument::class)->link($invoice);
    $url = match ($case) {
        'as sent' => $link,
        'signature changed' => $link.'0',
        'no signature' => strtok($link, '?'),
        'another invoice' => str_replace($invoice->number, $other->number, $link),
        'later date written in' => preg_replace('/expires=\d+/', 'expires='.now()->addYears(5)->timestamp, $link),
        'expired' => app(SaasInvoiceDocument::class)->link($invoice, now()->subMinute()),
        'unknown number' => app(SaasInvoiceDocument::class)->link((object) ['number' => 'ABQ-RZ-NOTHERE']),
    };
    foreach ([$url, str_replace($invoice->number.'?', $invoice->number.'/pdf?', $url)] as $at => $address) {
        // The page's own signature does not open the PDF: that has its own link on the page.
        $response = $this->get($address)->assertStatus($at === 0 ? $status : 403);
        $status === 200 && $at === 0
            ? $response->assertSee($this->company->name)->assertSee('₹12,34,567.50')->assertSee('data-print-page', false)
            : $response->assertSee('This invoice link does not work any more')->assertDontSee($this->company->name)->assertDontSee('12,34,567');
    }
})->with([
    'as sent' => ['as sent', 200], 'signature changed' => ['signature changed', 403], 'no signature' => ['no signature', 403],
    'another invoice' => ['another invoice', 403], 'later date written in' => ['later date written in', 403], 'expired' => ['expired', 403], 'unknown number' => ['unknown number', 403],
]);

test('the page offers the PDF, needs no sign-in and is kept from search engines', function () {
    $invoice = linkInvoice($this);
    $page = $this->get(app(SaasInvoiceDocument::class)->link($invoice))->assertOk()->assertSee('noindex', false);
    expect($page->headers->get('Cache-Control'))->toContain('no-store')->and($page->headers->getCookies())->toBe([]);

    $pdf = $this->get($page->viewData('pdfUrl'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF-')->and($pdf->headers->get('Content-Disposition'))->toStartWith('attachment; filename="INV-');

    $this->travel(366)->days();
    $this->get($page->viewData('pdfUrl'))->assertForbidden();
});

test('the paper states what happened to the money', function (array $more, int $refund, string $status, string $net, string $words) {
    $invoice = linkInvoice($this, $more);
    if ($refund > 0) {
        DB::table('saas_refunds')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $this->company->id, 'invoice_id' => $invoice->id, 'reference' => encrypt('R'), 'reference_hash' => hash('sha256', $invoice->number),
            'amount_minor' => $refund, 'state' => 'approved', 'recorded_by' => $this->admin->id, 'request_key_hash' => hash('sha256', (string) Str::uuid()), 'reviewed_by' => PlatformUser::factory()->create(['role' => 'finance'])->id, 'reviewed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }
    $paper = app(SaasInvoiceDocument::class)->paper($invoice);
    expect($paper['status'])->toBe($status)->and($paper['net'])->toBe($net)->and((string) $paper['words'])->toBe($words)
        ->and(array_column($paper['rows'], 0))->toBe($refund > 0 ? ['Subtotal', 'GST', 'Amount paid', 'Approved refunds'] : ['Subtotal', 'GST', 'Amount paid'])
        ->and($paper['rows'][1][1])->toBe('Not charged');
    // The web page and the PDF writer's page state the same facts.
    foreach (['platform.saas-invoices.paper', 'platform.saas-invoices.pdf-portable'] as $view) {
        $text = html_entity_decode((string) preg_replace('/\s+/u', ' ', strip_tags(str_replace('<', ' <', view($view, ['paper' => $paper])->render()))));
        expect($text)->toContain($status)->toContain($net)->toContain($paper['number'])->toContain($invoice->number)->toContain((string) $invoice->provider_payment_id)->toContain($this->company->name);
    }
    expect(PhpPdf::write(view('platform.saas-invoices.pdf-portable', ['paper' => $paper])->render()))->toStartWith('%PDF-');
})->with([
    'paid' => [[], 0, 'Paid', '₹12,34,567.50', 'Rupees Twelve Lakh Thirty Four Thousand Five Hundred Sixty Seven and Fifty Paise Only'],
    'part given back' => [[], 34_567_50, 'Partially refunded', '₹12,00,000.00', 'Rupees Twelve Lakh Only'],
    'all given back' => [[], 12_34_567_50, 'Refunded', '₹0.00', 'Rupees Zero Only'],
    'cancelled' => [['cancelled_at' => '2026-12-20 10:00:00', 'cancel_reason' => 'Entered twice'], 0, 'Cancelled', '₹0.00', 'Rupees Zero Only'],
]);

test('the foot of the paper shows the address and contact saved in SaaS Admin', function (array $general, array $website, array $expected) {
    foreach (['general' => $general, 'website' => $website] as $section => $values) {
        $revision = (int) (DB::table('platform_settings')->where('section', $section)->value('revision') ?? 0);
        app(PlatformSettings::class)->update($section, $revision, $values, $this->admin->id, app(RecordPlatformAudit::class));
    }
    $paper = app(SaasInvoiceDocument::class)->paper(linkInvoice($this));
    expect(array_diff_key($paper['contact'], ['site' => 1]))->toBe($expected);
    foreach (['platform.saas-invoices.paper', 'platform.saas-invoices.pdf-portable'] as $view) {
        $html = view($view, ['paper' => $paper])->render();
        // Once in the From block, once in the foot.
        foreach ($expected as $value) {
            expect(substr_count($html, e($value)))->toBe(2);
        }
        expect($html)->toContain('Invoice ID '.$paper['number']);
    }
})->with([
    'support details first' => [['support_email' => 'help@saas.test', 'support_phone' => '0532 123456'], ['address' => "12 Civil Lines\nPrayagraj 211001", 'contact_email' => 'sell@saas.test', 'contact_phone' => '+91 90000 00001'],
        ['address' => '12 Civil Lines, Prayagraj 211001', 'email' => 'help@saas.test', 'phone' => '0532 123456']],
    'website details without support' => [['support_email' => '', 'support_phone' => null], ['address' => 'One line', 'contact_email' => 'sell@saas.test', 'contact_phone' => '+91 90000 00001'],
        ['address' => 'One line', 'email' => 'sell@saas.test', 'phone' => '+91 90000 00001']],
    'nothing filled in' => [['support_email' => '', 'support_phone' => ''], ['address' => '', 'contact_email' => '', 'contact_phone' => ''], []],
]);

test('the signature uploaded under branding is printed until the invoice is cancelled', function () {
    $this->signIntoPanel($this->admin);
    $save = function (array $more) {
        $revision = (int) (DB::table('platform_settings')->where('section', 'branding')->value('revision') ?? 0);

        return $this->from(LINK_ADMIN.'/settings/branding')->patch(LINK_ADMIN.'/settings/branding', ['request_key' => (string) Str::uuid(), 'revision' => $revision, 'brand_name' => 'Atelier BOQ', 'current_password' => 'acceptance-test-passphrase', ...$more]);
    };
    $folder = storage_path('app/branding');
    $before = glob($folder.'/signature-*') ?: [];
    try {
        $white = imagecreatetruecolor(600, 200);
        imagefill($white, 0, 0, 0xFFFFFF);
        imagepng($white, $blank = tempnam(sys_get_temp_dir(), 'sign'));
        foreach (['No signature could be seen' => new UploadedFile($blank, 'blank.png', 'image/png', null, true), 'must be a file of type' => UploadedFile::fake()->create('note.pdf', 20, 'application/pdf')] as $why => $file) {
            $save(['signature_file' => $file])->assertRedirect(LINK_ADMIN.'/settings/branding');
            $this->get(LINK_ADMIN.'/settings/branding')->assertSee($why);
        }
        $paper = fn (array $more = []): array => app(SaasInvoiceDocument::class)->paper(linkInvoice($this, $more));
        expect($paper()['brand']['signature'])->toBeNull();

        $save(['signature_file' => new UploadedFile(signaturePhoto(), 'sign.jpg', 'image/jpeg', null, true)])->assertRedirect(LINK_ADMIN.'/settings/branding');
        $signature = $paper()['brand']['signature'];
        expect($signature)->toStartWith('data:image/png;base64,')->and($paper(['cancelled_at' => now(), 'cancel_reason' => 'Twice'])['brand']['signature'])->toBeNull();
        // The grey paper of the photo is gone, only the ink is left.
        $image = imagecreatefromstring(base64_decode(substr($signature, 22)));
        expect(imagecolorat($image, 0, 0) >> 24 & 0x7F)->toBe(127)->and(imagesx($image))->toBeLessThanOrEqual(600);
        foreach (['platform.saas-invoices.paper', 'platform.saas-invoices.pdf-portable'] as $view) {
            expect(view($view, ['paper' => $paper()])->render())->toContain($signature);
        }
        // It is not a public picture like the logo.
        $this->get(LINK_ADMIN.'/brand-asset/signature')->assertNotFound();
        $save(['remove_signature' => '1'])->assertRedirect(LINK_ADMIN.'/settings/branding');
        expect($paper()['brand']['signature'])->toBeNull();
    } finally {
        array_map('unlink', array_diff(glob($folder.'/signature-*') ?: [], $before));
    }
});

/** Dark ink on a sheet of grey paper, as a phone sees it. */
function signaturePhoto(): string
{
    $image = imagecreatetruecolor(900, 500);
    imagefill($image, 0, 0, (int) imagecolorallocate($image, 214, 212, 205));
    imagesetthickness($image, 8);
    imageline($image, 200, 320, 420, 180, (int) imagecolorallocate($image, 20, 30, 90));
    imageline($image, 420, 180, 700, 330, (int) imagecolorallocate($image, 20, 30, 90));
    imagejpeg($image, $path = tempnam(sys_get_temp_dir(), 'sign'), 90);

    return $path;
}

test('the invoice email carries the link whatever its template says', function (?string $body, bool $twice) {
    if ($body !== null) {
        $revision = (int) (DB::table('platform_settings')->where('section', 'email-templates')->value('revision') ?? 0);
        app(PlatformSettings::class)->update('email-templates', $revision, ['template_key' => 'subscription-invoice', 'template_name' => 'Subscription invoice',
            'template_trigger' => 'subscription-invoice', 'template_subject' => 'Invoice {{invoice_no}}', 'template_body' => $body], $this->admin->id, app(RecordPlatformAudit::class));
    }
    $invoice = linkInvoice($this);
    app(SaasEmails::class)->enqueue($this->company->id, 'subscription-invoice', $invoice->number, ['invoice_no' => $invoice->number]);
    $this->artisan('platform:send-saas-emails')->assertSuccessful();
    $this->artisan('platform:send-saas-emails')->assertSuccessful();

    $mails = linkMails();
    $number = app(SaasInvoiceDocument::class)->paper($invoice)['number'];
    expect($mails)->toHaveCount(1)->and($mails[0]['to'])->toBe($this->owner->email)->and($mails[0]['subject'])->toBe('Invoice '.$number)
        ->and(substr_count($mails[0]['text'], '/invoice/'.$invoice->number))->toBe(1)
        ->and($mails[0]['html'])->toContain('View invoice')->toContain($number)->toContain('₹12,34,567.50')->not->toContain('{{');
    expect(str_contains($mails[0]['text'], 'View, print or download it here:'))->toBe(! $twice);
    preg_match('#https?://\S+/invoice/\S+#', $mails[0]['text'], $found);
    $this->get($found[0])->assertOk()->assertSee($number);
    $this->assertDatabaseHas('saas_email_outbox', ['tenant_id' => $this->company->id, 'event_key' => $invoice->number, 'state' => 'sent']);
})->with([
    'the standard text' => [null, false],
    'an own text without the link' => ['Invoice {{invoice_no}} for {{company}} is available in your workspace.', false],
    'an own text with the link' => ['{{company}}: {{plan}}, {{amount}}. Open {{invoice_link}}', true],
]);

test('SaaS Admin sends the invoice again to the owner, once per click', function () {
    $invoice = linkInvoice($this);
    $url = LINK_ADMIN.'/invoices/'.$invoice->number;
    $this->freezeTime();
    $this->signIntoPanel($this->admin);
    $this->get($url)->assertOk()->assertSee('Not emailed to the company yet.')->assertSee('Email to company')->assertSee('Open web link');

    $this->post($url.'/email')->assertRedirect($url);
    $this->get($url)->assertSee($this->owner->email);
    $this->post($url.'/email')->assertRedirect($url);
    expect(DB::table('saas_email_outbox')->where('tenant_id', $this->company->id)->where('template', 'subscription-invoice')->count())->toBe(1);
    $this->get($url)->assertSee('The email to the company is on its way.');

    $this->artisan('platform:send-saas-emails')->assertSuccessful();
    $this->get($url)->assertSee('Emailed to the company on');
    $this->travel(2)->minutes();
    $this->post($url.'/email')->assertRedirect($url);
    $this->artisan('platform:send-saas-emails')->assertSuccessful();
    expect(linkMails())->toHaveCount(2)
        ->and(DB::table('platform_audit_events')->where('action', 'billing.invoice.emailed')->where('actor_id', $this->admin->id)->count())->toBe(3);
});

test('nobody to send it to, or nobody allowed to send it', function (string $case) {
    $invoice = linkInvoice($this);
    $url = LINK_ADMIN.'/invoices/'.$invoice->number;
    match ($case) {
        'owner not verified' => DB::table('users')->where('id', $this->owner->id)->update(['email_verified_at' => null]),
        'owner left' => DB::table('memberships')->where('tenant_id', $this->company->id)->update(['status' => 'suspended']),
        'company deleted' => DB::table('saas_invoices')->where('id', $invoice->id)->update(['deleted_company' => json_encode(['contact_name' => 'Asha'])]),
        default => null,
    };
    $actor = str_starts_with($case, 'signed in as ') ? PlatformUser::factory()->create(['role' => substr($case, 13), 'password' => 'acceptance-test-passphrase']) : $this->admin;
    if ($case !== 'signed out') {
        $this->signIntoPanel($actor);
    }
    $response = $this->from($url)->post($url.'/email');
    match (true) {
        $case === 'signed out' => $response->assertRedirect(),
        $actor !== $this->admin => $response->assertForbidden(),
        default => $response->assertRedirect($url),
    };
    if ($actor === $this->admin && $case !== 'signed out') {
        $this->get($url)->assertOk()->assertSee($case === 'company deleted' ? 'Company deleted' : 'no active owner with a verified email address');
    }
    expect(DB::table('saas_email_outbox')->where('tenant_id', $this->company->id)->where('template', 'subscription-invoice')->exists())->toBeFalse();
    if ($case === 'company deleted') {
        $this->get($url)->assertOk()->assertDontSee('Email to company')->assertSee('Company deleted');
    }
})->with(['owner not verified', 'owner left', 'company deleted', 'signed in as support', 'signed out']);

test('amounts are written out the Indian way', function (int $minor, string $words) {
    expect(AmountInWords::rupees($minor))->toBe($words);
})->with([
    [0, 'Rupees Zero Only'], [100, 'Rupee One Only'], [1, 'Rupees Zero and One Paise Only'], [1_100, 'Rupees Eleven Only'], [2_000, 'Rupees Twenty Only'], [9_999, 'Rupees Ninety Nine and Ninety Nine Paise Only'],
    [10_000, 'Rupees One Hundred Only'], [100_100, 'Rupees One Thousand One Only'], [17_03_384_28, 'Rupees Seventeen Lakh Three Thousand Three Hundred Eighty Four and Twenty Eight Paise Only'],
    [1_00_00_000_00, 'Rupees One Crore Only'], [1250_00_00_000_00, 'Rupees One Thousand Two Hundred Fifty Crore Only'], [-500, 'Rupees Zero Only'],
]);

test('the invoice has the colour of the SaaS theme, on the page and in the PDF made by PHP', function (string $theme) {
    app(PlatformSettings::class)->change('branding', fn (array $saved): array => ['brand_theme' => $theme] + $saved);
    $invoice = linkInvoice($this);
    $document = app(SaasInvoiceDocument::class);

    $this->get($document->link($invoice))->assertOk()->assertSee('data-paper="'.$theme.'"', false);
    $pdf = view('platform.saas-invoices.pdf-portable', ['paper' => $document->paper($invoice)])->render();
    foreach (PaperColors::THEMES as $name => [$main]) {
        expect(str_contains($pdf, $main))->toBe($name === $theme, $name);
    }
})->with(['ivory', 'amber', 'lagoon', 'midnight']);
