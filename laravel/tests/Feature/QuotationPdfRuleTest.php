<?php

// Audit issue 3 · a quotation never goes out without the PDF it promised.
//   A server that cannot make PDFs refuses the PDF send before anything changes; the web link still goes.
//   A PDF that fails while being written stops the email; nothing is queued and the draft stays a draft.
//   The queued email checks once more: no PDF file, no email, and the reason is written on the quotation.
//   Where Chromium cannot run (shared hosting) PHP writes the PDF, with the same numbers as the web page.

use App\Domain\Boq\Jobs\SendDirectQuotationEmail;
use App\Domain\Boq\QuotationDelivery;
use App\Domain\Boq\QuotationPdf;
use App\Domain\Boq\QuotationSheet;
use App\Domain\Entitlements\PlanPrice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

function pdfShare(TestCase $test, array $studio, object $quote, string $channel, string $include, string $by = 'bela'): TestResponse
{
    Desk::as($test, $studio, $by);

    return $test->postJson($quote->url.'/share', ['channel' => $channel, 'include' => $include, 'phone' => '9876543210', 'recipient_email' => 'client@example.test']);
}

/** What must not move when a send is refused. */
function pdfState(object $quote): array
{
    $row = DB::table('boq_quotations')->where('id', $quote->id)->first(['status', 'revision', 'sent_at', 'review_state', 'reviewed_by']);

    return (array) $row + ['events' => Desk::events($quote)];
}

/** Runs the queued quotation email the way the mail worker does. */
function pdfRunEmail(SendDirectQuotationEmail $job): void
{
    app()->call([$job, 'handle']);
}

/** A snapshot of one quotation paper, with the given lines. */
function pdfSnapshot(array $lines, array $more = []): array
{
    $subtotal = array_sum(array_map(fn (array $line): int => (int) ($line['amounts']['subtotal_minor'] ?? 0), $lines));

    return $more + ['number' => 'Q-2026-000777', 'edition' => 3, 'date' => '2026-12-27', 'currency' => 'INR',
        'company' => ['name' => 'Demo Interiors', 'tagline' => 'Homes that feel like you', 'address' => '12 MG Road, Indore', 'gstin' => '23ABCDE1234F1Z5', 'email' => 'hello@demo.test', 'phone' => '+91 98765 43210'],
        'recipient' => ['id' => 'x', 'name' => 'Aarav Mehta', 'email' => 'aarav@example.test', 'phone' => '9876501234'], 'title' => '3BHK full interior',
        'lines' => $lines, 'charge_label' => 'Transport',
        'totals' => ['subtotal_minor' => $subtotal, 'discount_minor' => 0, 'taxable_minor' => $subtotal, 'tax_minor' => (int) round($subtotal * 0.18), 'total_minor' => (int) round($subtotal * 1.18),
            'additional_charge_minor' => 0, 'charge_tax_minor' => 0, 'grand_total_minor' => (int) round($subtotal * 1.18)]];
}

function pdfLine(string $room, string $name, string $quantity, int $subtotal, ?string $specification = null): array
{
    return ['room' => $room, 'name' => $name, 'specification' => $specification, 'quantity' => $quantity, 'unit' => 'sqft',
        'amounts' => ['subtotal_minor' => $subtotal, 'discount_minor' => 0, 'taxable_minor' => $subtotal, 'tax_minor' => (int) round($subtotal * 0.18), 'total_minor' => (int) round($subtotal * 1.18)]];
}

/** Writes the PDF with PHP alone (Chromium switched off) and returns its bytes. */
function pdfWrite(array $snapshot, ?int $tenant = null): string
{
    config(['boq.chromium_binary' => false]);
    $writer = new QuotationPdf;
    $delivery = (object) ['tenant_id' => $tenant ?? 990000 + random_int(1, 9999), 'public_id' => (string) Str::ulid()];
    try {
        $hash = $writer->render($delivery, $snapshot);
        $bytes = File::get($writer->path($delivery));
        expect($hash)->toBe(hash('sha256', $bytes));

        return $bytes;
    } finally {
        File::deleteDirectory(dirname($writer->path($delivery)));
    }
}

// ---------------------------------------------------------------- 1. a server that cannot make PDFs

it('sends nothing when the PDF cannot be made at all', function (string $channel, string $include, ?string $state, string $by): void {
    [$studio, , , $quote] = Desk::quoted($this, $state);
    Desk::fakeSending('missing');
    $before = pdfState($quote);

    pdfShare($this, $studio, $quote, $channel, $include, $by)->assertStatus(409)->assertJsonPath('message', QuotationDelivery::PDF_UNAVAILABLE);

    // Not approved on the way, not marked sent, nothing queued, no link or file made.
    expect(pdfState($quote))->toBe($before)
        ->and(DB::table('boq_quotation_deliveries')->where('quotation_id', $quote->id)->count())->toBe(0);
    Bus::assertNotDispatched(SendDirectQuotationEmail::class);
})->with([
    'email with PDF, approved draft, by the Maker' => ['email', 'pdf', 'approved', 'esha'],
    'email with link and PDF, approved draft, by the Maker' => ['email', 'both', 'approved', 'esha'],
    'WhatsApp with PDF, approved draft, by the Maker' => ['whatsapp', 'pdf', 'approved', 'esha'],
    'WhatsApp with link and PDF, approved draft, by the Maker' => ['whatsapp', 'both', 'approved', 'esha'],
    'email with PDF, fresh draft, by the BOQ Lead' => ['email', 'pdf', null, 'bela'],
    'WhatsApp with PDF, fresh draft, by the BOQ Lead' => ['whatsapp', 'pdf', null, 'bela'],
    'WhatsApp with both, draft waiting for approval, by the Owner' => ['whatsapp', 'both', 'pending', 'owner'],
    'email with PDF again, already with the client' => ['email', 'pdf', 'sent', 'bela'],
    'WhatsApp with PDF again, already with the client' => ['whatsapp', 'pdf', 'sent', 'esha'],
    'email with both, final quotation' => ['email', 'both', 'accepted', 'bela'],
]);

it('still sends the web link from a server that cannot make PDFs', function (string $channel, string $status): void {
    [$studio, , , $quote] = Desk::quoted($this, 'approved');
    Desk::fakeSending('missing');

    $result = pdfShare($this, $studio, $quote, $channel, 'weblink', 'esha')->assertOk()->json();

    expect($result['web_link_url'])->toContain('/quotation/')->and(Desk::quoteRow($quote->public_id)->status)->toBe($status);
    $channel === 'email' ? Bus::assertDispatched(SendDirectQuotationEmail::class, fn ($job) => $job->pdfDeliveryPublicId === null && $job->include === 'weblink')
        : Bus::assertNotDispatched(SendDirectQuotationEmail::class);
})->with(['by email' => ['email', 'send_queued'], 'by WhatsApp' => ['whatsapp', 'sent']]);

// ---------------------------------------------------------------- 2. the PDF fails while it is written

it('queues no email when the PDF fails, and leaves the quotation as it was', function (string $include, ?string $state, string $by): void {
    [$studio, , , $quote] = Desk::quoted($this, $state);
    Desk::fakeSending('fails');

    pdfShare($this, $studio, $quote, 'email', $include, $by)->assertStatus(409)->assertJsonPath('message', QuotationDelivery::PDF_FAILED);

    $row = Desk::quoteRow($quote->public_id);
    expect($row->status)->toBe($state === 'sent' ? 'sent' : 'draft')->and(Desk::events($row))->not->toContain('email_queued')->not->toContain('email_sent');
    Bus::assertNotDispatched(SendDirectQuotationEmail::class);
    // The failed attempt is on record and holds no file.
    $failed = DB::table('boq_quotation_deliveries')->where('quotation_id', $quote->id)->where('mode', 'pdf')->get();
    expect($failed)->toHaveCount(1)->and($failed[0])->status->toBe('failed')->failure_code->toBe('render_failed')->pdf_hash->toBeNull();
})->with([
    'PDF only, approved draft' => ['pdf', 'approved', 'esha'],
    'link and PDF, approved draft' => ['both', 'approved', 'esha'],
    'PDF only, fresh draft sent by the BOQ Lead' => ['pdf', null, 'bela'],
    'PDF only, sent again' => ['pdf', 'sent', 'bela'],
]);

it('says plainly that a WhatsApp quotation is marked sent when only its PDF failed', function (string $include): void {
    [$studio, , , $quote] = Desk::quoted($this, 'approved');
    Desk::fakeSending('fails');

    pdfShare($this, $studio, $quote, 'whatsapp', $include, 'esha')->assertStatus(409)->assertJsonPath('message', QuotationDelivery::PDF_FAILED_AFTER_SENT);

    expect(Desk::quoteRow($quote->public_id)->status)->toBe('sent');
})->with(['pdf', 'both']);

it('opens the printable page when the PDF download fails', function (string $pdf): void {
    [$studio, , , $quote] = Desk::quoted($this, 'approved');
    Desk::fakeSending($pdf);
    Desk::as($this, $studio, 'esha');

    $this->get($quote->url.'/download.pdf')->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')->assertSee($quote->number)->assertSee('Alpha Client');
})->with(['missing', 'fails']);

// ---------------------------------------------------------------- 3. the PDF is there

it('sends the PDF it promised', function (string $channel, string $include): void {
    [$studio, , , $quote] = Desk::quoted($this, 'approved');
    Desk::fakeSending();

    $result = pdfShare($this, $studio, $quote, $channel, $include, 'esha')->assertOk()->json();

    $ready = DB::table('boq_quotation_deliveries')->where('quotation_id', $quote->id)->where('mode', 'pdf')->where('status', 'ready')->get();
    expect($ready)->toHaveCount(1)->and($ready[0]->pdf_hash)->not->toBeNull();
    if ($channel === 'email') {
        Bus::assertDispatched(SendDirectQuotationEmail::class, fn ($job) => $job->pdfDeliveryPublicId === $ready[0]->public_id && $job->include === $include);
        expect(Desk::quoteRow($quote->public_id)->status)->toBe('send_queued');
    } else {
        expect($result['public_pdf_url'])->toContain('/pdf?expires=')->toContain('signature=')->and(rawurldecode($result['whatsapp_url']))->toContain('Download PDF: ')
            ->and(Desk::quoteRow($quote->public_id)->status)->toBe('sent');
    }
})->with([
    'email, PDF only' => ['email', 'pdf'], 'email, link and PDF' => ['email', 'both'],
    'WhatsApp, PDF only' => ['whatsapp', 'pdf'], 'WhatsApp, link and PDF' => ['whatsapp', 'both'],
]);

// ---------------------------------------------------------------- 4. the queued email checks again

it('lets the queued email leave only with its PDF', function (string $include, string $mishap, string $status, string $lastEvent): void {
    [$studio, , , $quote] = Desk::quoted($this, 'approved');
    Desk::fakeSending();
    pdfShare($this, $studio, $quote, 'email', $include, 'esha')->assertOk();
    $job = Bus::dispatched(SendDirectQuotationEmail::class)->first();
    $pdf = DB::table('boq_quotation_deliveries')->where('quotation_id', $quote->id)->where('mode', 'pdf')->first();
    match ($mishap) {
        'none' => null,
        'the file was removed' => File::delete(app(QuotationPdf::class)->path($pdf)),
        'the record was removed' => DB::table('boq_quotation_deliveries')->where('id', $pdf->id)->delete(),
        'the record lost its file mark' => DB::table('boq_quotation_deliveries')->where('id', $pdf->id)->update(['pdf_hash' => null]),
    };
    $this->flushSession();
    auth()->forgetGuards();

    pdfRunEmail($job);

    $row = Desk::quoteRow($quote->public_id);
    $events = DB::table('boq_quotation_events')->where('quotation_id', $quote->id)->orderBy('id')->get();
    expect($row->status)->toBe($status)->and($events->last()->kind)->toBe($lastEvent);
    if ($lastEvent === 'email_failed') {
        expect($row->sent_at)->toBeNull()
            ->and(json_decode($events->last()->details, true))->toMatchArray(['recipient' => 'client@example.test', 'include' => $include,
                'reason' => 'The quotation PDF was not available, so the email was not sent.']);
    }
})->with([
    'PDF only, all in place' => ['pdf', 'none', 'sent', 'email_sent'],
    'link and PDF, all in place' => ['both', 'none', 'sent', 'email_sent'],
    'PDF only, file removed meanwhile' => ['pdf', 'the file was removed', 'draft', 'email_failed'],
    'link and PDF, file removed meanwhile' => ['both', 'the file was removed', 'draft', 'email_failed'],
    'PDF only, record removed meanwhile' => ['pdf', 'the record was removed', 'draft', 'email_failed'],
    'PDF only, record without a file' => ['pdf', 'the record lost its file mark', 'draft', 'email_failed'],
]);

it('sends a link-only email without asking for a PDF', function (): void {
    [$studio, , , $quote] = Desk::quoted($this, 'approved');
    Desk::fakeSending('missing');
    pdfShare($this, $studio, $quote, 'email', 'weblink', 'esha')->assertOk();
    $this->flushSession();
    auth()->forgetGuards();

    pdfRunEmail(Bus::dispatched(SendDirectQuotationEmail::class)->first());

    expect(Desk::quoteRow($quote->public_id)->status)->toBe('sent')->and(Desk::events($quote))->toContain('email_sent')->not->toContain('email_failed');
});

it('keeps a quotation that was already sent as sent when a later PDF email cannot leave', function (): void {
    [$studio, , , $quote] = Desk::quoted($this, 'sent');
    Desk::fakeSending();
    pdfShare($this, $studio, $quote, 'email', 'pdf', 'bela')->assertOk();
    File::delete(app(QuotationPdf::class)->path(DB::table('boq_quotation_deliveries')->where('quotation_id', $quote->id)->where('mode', 'pdf')->first()));
    $this->flushSession();
    auth()->forgetGuards();

    pdfRunEmail(Bus::dispatched(SendDirectQuotationEmail::class)->first());

    $row = Desk::quoteRow($quote->public_id);
    expect($row->status)->toBe('sent')->and($row->sent_at)->not->toBeNull()->and(Desk::events($row))->toContain('email_failed')->not->toContain('email_sent');
});

// ---------------------------------------------------------------- 5. PHP writes the PDF where Chromium cannot run

it('can make PDFs without Chromium', function (mixed $binary, bool $expected): void {
    config(['boq.chromium_binary' => $binary]);

    expect((new QuotationPdf)->hasRenderer())->toBe($expected);
})->with([
    'Chromium switched off' => [false, true],
    'a Chromium path that does not exist' => ['C:/nowhere/chrome-headless-shell.exe', true],
    'nothing configured' => [null, true],
]);

it('writes a real PDF with PHP alone', function (array $snapshot, int $minPages): void {
    $bytes = pdfWrite($snapshot);

    expect(substr($bytes, 0, 5))->toBe('%PDF-')->and(strlen($bytes))->toBeGreaterThan(2000)->toBeLessThan(5_000_000)
        ->and(substr(rtrim($bytes), -5))->toBe('%%EOF')
        ->and(preg_match_all('~/Type\s*/Page\b(?!s)~', $bytes))->toBeGreaterThanOrEqual($minPages);
})->with([
    'one line' => [fn () => pdfSnapshot([pdfLine('Living room', 'TV unit', '56.0000', 10080000)]), 1],
    'three rooms, a line without a room' => [fn () => pdfSnapshot([pdfLine('Living room', 'TV unit', '56', 10080000, '18mm BWP ply'), pdfLine('Kitchen', 'Base cabinets', '14.5000', 4200000),
        pdfLine('', 'Site cleaning', '1', 500000), pdfLine('Bedroom', 'Wardrobe', '84.2500', 12637500)]), 1],
    'payment schedule, own terms, charge and validity' => [fn () => pdfSnapshot([pdfLine('Living room', 'TV unit', '56', 10080000)], ['quote_valid_until' => '2027-01-15',
        'terms_conditions' => "• 50% advance\n- One year warranty\n\n* Site must be handed over clean",
        'payment_schedule' => [['label' => 'Advance', 'percent' => '33.33', 'amount_minor' => 3964404], ['label' => 'Midway', 'percent' => '33.33', 'amount_minor' => 3964404], ['label' => 'Handover', 'percent' => '33.34', 'amount_minor' => 3965592]]]), 1],
    'a quantity of zero has no rate' => [fn () => pdfSnapshot([pdfLine('Living room', 'Lump sum design fee', '0', 2500000)]), 1],
    'markup that would break a page' => [fn () => pdfSnapshot([pdfLine('<b>Living</b> & "Dining"', '<script>alert(1)</script> Sofa', '2', 4000000, 'Fabric: <i>velvet</i> & leather')]), 1],
    'a very long specification' => [fn () => pdfSnapshot([pdfLine('Living room', 'Wall panelling', '120', 30000000, str_repeat('Veneer finish with PU polish on 12mm MDF backing, fixed on a seasoned wooden frame. ', 30))]), 1],
    'no company details beyond the name' => [fn () => ['company' => ['name' => 'Solo Studio', 'tagline' => null, 'address' => null, 'gstin' => null, 'email' => null, 'phone' => null],
        'recipient' => ['id' => 'x', 'name' => 'Client', 'email' => null, 'phone' => null]] + pdfSnapshot([pdfLine('Room', 'Item', '1', 100000)]), 1],
    '160 lines run over several pages' => [fn () => pdfSnapshot(array_map(fn (int $i): array => pdfLine('Room '.intdiv($i, 20), 'Item number '.$i, (string) ($i + 1), 100000 * ($i + 1), 'Specification of item '.$i), range(0, 159))), 3],
]);

it('writes the studio logo into the PHP-made PDF when it can read it, and goes without otherwise', function (?string $logo, bool $drawn): void {
    $html = view('workspace.quotations.print-portable', ['snapshot' => pdfSnapshot([pdfLine('Room', 'Item', '1', 100000)]), 'statusLabel' => 'Sent', 'companyLogo' => $logo])->render();

    expect(str_contains($html, '<img class="logo"'))->toBe($drawn && extension_loaded('gd'))->and($html)->toContain('Demo Interiors');
})->with([
    'a PNG logo' => ['data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true],
    'a JPEG logo' => ['data:image/jpeg;base64,/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=', true],
    'an SVG logo is left out' => ['data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciLz4=', false],
    'a WebP logo is left out' => ['data:image/webp;base64,UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA==', false],
    'a web address is never fetched' => ['https://example.test/logo.png', false],
    'no logo' => [null, false],
]);

it('downloads a PHP-made PDF from the quotation page when Chromium cannot run', function (): void {
    [$studio, , , $quote] = Desk::quoted($this, 'approved');
    config(['boq.chromium_binary' => false]);
    Desk::as($this, $studio, 'esha');
    try {
        $response = $this->get($quote->url.'/download.pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');

        expect(File::get($response->baseResponse->getFile()->getPathname()))->toStartWith('%PDF-');
        $ready = DB::table('boq_quotation_deliveries')->where('quotation_id', $quote->id)->where('mode', 'pdf')->where('status', 'ready')->first();
        expect($ready)->not->toBeNull()->and($ready->pdf_hash)->toBe(hash_file('sha256', app(QuotationPdf::class)->path($ready)));
    } finally {
        File::deleteDirectory(storage_path('app/private/quotations/'.$studio['tenant']));
    }
});

it('attaches a PHP-made PDF to the email when Chromium cannot run', function (): void {
    [$studio, , , $quote] = Desk::quoted($this, 'approved');
    Bus::fake([SendDirectQuotationEmail::class]);
    config(['boq.chromium_binary' => false]);
    try {
        pdfShare($this, $studio, $quote, 'email', 'pdf', 'esha')->assertOk();
        $job = Bus::dispatched(SendDirectQuotationEmail::class)->first();
        $pdf = DB::table('boq_quotation_deliveries')->where('public_id', $job->pdfDeliveryPublicId)->first();
        expect(File::get(app(QuotationPdf::class)->verifiedPath($pdf)))->toStartWith('%PDF-');
        $this->flushSession();
        auth()->forgetGuards();

        pdfRunEmail($job);

        expect(Desk::quoteRow($quote->public_id)->status)->toBe('sent')->and(Desk::events($quote))->toContain('email_sent');
    } finally {
        File::deleteDirectory(storage_path('app/private/quotations/'.$studio['tenant']));
    }
});

// ---------------------------------------------------------------- 6. the PHP-made paper says what the web page says

it('prints the same lines, rates and totals as the web page', function (array $lines, array $more): void {
    $snapshot = pdfSnapshot($lines, $more);
    $money = fn (int $minor): string => '₹'.PlanPrice::formatIndian($minor);
    // Every tag is a word break, so the cells of a row read one after the other with single spaces.
    $text = fn (string $html): string => str_replace(' .', '.', html_entity_decode((string) preg_replace('/\s+/u', ' ', strip_tags(str_replace('<', ' <', $html))), ENT_QUOTES | ENT_HTML5));
    $web = $text(view('workspace.quotations.document', ['snapshot' => $snapshot, 'templateKey' => 'editorial', 'statusLabel' => 'Sent', 'companyLogo' => null])->render());
    $pdf = $text(view('workspace.quotations.print-portable', ['snapshot' => $snapshot, 'statusLabel' => 'Sent', 'companyLogo' => null])->render());

    $number = 0;
    foreach (QuotationSheet::rooms($snapshot) as $room) {
        foreach ([$web, $pdf] as $paper) {
            expect($paper)->toContain($room['name'])->toContain($money($room['total_minor']));
        }
        foreach ($room['lines'] as $line) {
            expect($line['number'])->toBe(++$number);
            // number, name, unit, quantity, rate, amount: one after the other on both papers
            $row = $line['number'].' '.$line['name'].($line['specification'] === null ? '' : ' '.$line['specification']).' '.$line['unit'].' '.$line['quantity'].' '
                .($line['rate_minor'] === null ? '—' : $money($line['rate_minor'])).' '.$money($line['amount_minor']);
            expect($web)->toContain($row)->and($pdf)->toContain($row);
        }
    }
    foreach (QuotationSheet::terms($snapshot, fn ($date) => CarbonImmutable::parse($date)->format('d M Y')) as $term) {
        expect($web)->toContain($term)->and($pdf)->toContain($term);
    }
    foreach (['subtotal_minor', 'taxable_minor', 'tax_minor', 'grand_total_minor'] as $total) {
        expect($pdf)->toContain($money($snapshot['totals'][$total]))->and($web)->toContain($money($snapshot['totals'][$total]));
    }
    expect($pdf)->toContain('Q-2026-000777 · V3')->toContain('Aarav Mehta')->toContain('Demo Interiors');
})->with([
    'whole quantities' => [[pdfLine('Living room', 'TV unit', '56', 10080000), pdfLine('Living room', 'False ceiling', '180', 2700000)], []],
    'quantities with decimals' => [[pdfLine('Living room', 'TV unit', '56.0000', 10080000), pdfLine('Kitchen', 'Counter', '14.5000', 4200000), pdfLine('Kitchen', 'Dado tiles', '33.3333', 999999)], []],
    'a rate that rounds' => [[pdfLine('Bedroom', 'Wardrobe', '7', 1000000), pdfLine('Bedroom', 'Loft', '3', 1000000)], []],
    'a line without a room and one with a specification' => [[pdfLine('', 'Site cleaning', '1', 500000), pdfLine('Kitchen', 'Base cabinets', '14', 4200000, 'Marine ply, acrylic shutters')], []],
    'rooms that come back later in the list' => [[pdfLine('Living room', 'TV unit', '56', 10080000), pdfLine('Kitchen', 'Counter', '14', 4200000), pdfLine('Living room', 'Sofa', '1', 6500000)], []],
    'a quantity of zero' => [[pdfLine('Living room', 'Design fee', '0', 2500000)], []],
    'an older quotation that kept only the total' => [[['room' => 'Hall', 'name' => 'Panelling', 'specification' => null, 'quantity' => '10', 'unit' => 'sqft',
        'amounts' => ['discount_minor' => 5000, 'tax_minor' => 17100, 'total_minor' => 112100]]], []],
    'own terms and a validity date' => [[pdfLine('Living room', 'TV unit', '56', 10080000)], ['quote_valid_until' => '2027-01-15', 'terms_conditions' => "• 50% advance\n- One year warranty"]],
    'standard terms with a validity date' => [[pdfLine('Living room', 'TV unit', '56', 10080000)], ['quote_valid_until' => '2027-02-01']],
    'standard terms without a date' => [[pdfLine('Living room', 'TV unit', '56', 10080000)], []],
]);

it('numbers the lines room after room', function (): void {
    $rooms = QuotationSheet::rooms(pdfSnapshot([pdfLine('A', 'a1', '1', 100), pdfLine('B', 'b1', '1', 200), pdfLine('A', 'a2', '1', 300), pdfLine('', 'x1', '1', 400), pdfLine('B', 'b2', '2', 500)]));

    expect(array_map(fn (array $room): array => [$room['name'], $room['total_minor'], array_column($room['lines'], 'name', 'number')], $rooms))->toBe([
        ['A', 400, [1 => 'a1', 2 => 'a2']], ['B', 700, [3 => 'b1', 4 => 'b2']], ['General interior works', 400, [5 => 'x1']],
    ]);
});
