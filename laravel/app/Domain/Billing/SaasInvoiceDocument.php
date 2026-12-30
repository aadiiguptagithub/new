<?php

namespace App\Domain\Billing;

use App\Domain\Entitlements\BillingCycle;
use App\Domain\Entitlements\PlanPrice;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Tenancy\PaperColors;
use App\Support\AmountInWords;
use App\Support\DisplayTime;
use App\Support\DocumentImage;
use App\Support\FriendlyUrl;
use App\Support\ReadableId;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * One subscription invoice as paper: the same facts for the SaaS Admin, for the company that paid it, for the
 * web page behind the link in its email, and for the PDF.
 */
class SaasInvoiceDocument
{
    /** How long the link in an invoice email opens the invoice. A new email brings a new link. */
    private const LINK_DAYS = 365;

    public function __construct(private PlatformSettings $settings, private SaasInvoicePdf $pdf) {}

    public function respond(object $invoice, bool $download): Response
    {
        $paper = $this->paper($invoice);
        $bytes = $this->pdf->renderBytes($paper);
        abort_if($bytes === null, 503, 'Invoice PDF is temporarily unavailable.');

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'Content-Disposition' => ($download ? 'attachment' : 'inline').'; filename="'.$paper['number'].'-'.(FriendlyUrl::slug($invoice->company_name) ?: 'invoice').'.pdf"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** The private web page of an invoice: view, print and download without signing in. */
    public function link(object $invoice, ?Carbon $until = null): string
    {
        return URL::temporarySignedRoute('public.invoice.show', $until ?? now()->addDays(self::LINK_DAYS), ['number' => $invoice->number]);
    }

    public function pdfLink(object $invoice, Carbon $until): string
    {
        return URL::temporarySignedRoute('public.invoice.pdf', $until, ['number' => $invoice->number]);
    }

    /**
     * Everything the invoice paper shows, ready to print.
     *
     * @return array<string, mixed>
     */
    public function paper(object $invoice): array
    {
        $branding = $this->settings->read('branding');
        $company = KeptInvoices::company($invoice);
        $tax = SaleTax::forInvoice($invoice);
        $amount = (int) $invoice->amount_minor;
        $refunded = (int) DB::table('saas_refunds')->where('invoice_id', $invoice->id)->where('tenant_id', $invoice->tenant_id)
            ->where('state', 'approved')->sum('amount_minor');
        $cancelled = $invoice->cancelled_at !== null;
        $net = $cancelled ? 0 : max(0, $amount - $refunded);
        $prefix = $invoice->currency === 'INR' ? '₹' : $invoice->currency.' ';
        $money = fn (int $minor): string => $prefix.($invoice->currency === 'INR' ? PlanPrice::formatIndian($minor) : PlanPrice::format($minor));
        $brand = (string) ($branding['brand_name'] ?? 'Atelier BOQ');
        $cycle = $invoice->cycle === null ? null : BillingCycle::label((string) $invoice->cycle);
        $taxable = $tax['taxable'] ?? $amount;

        return [
            'title' => $tax === null ? 'Invoice' : 'Tax Invoice',
            'number' => ReadableId::invoice($invoice->number, $invoice->issued_at, (int) $invoice->id),
            'ledger' => (string) $invoice->number,
            'issued' => DisplayTime::format($invoice->issued_at, 'd M Y'),
            'status' => $cancelled ? 'Cancelled' : ($refunded >= $amount ? 'Refunded' : ($refunded > 0 ? 'Partially refunded' : 'Paid')),
            'tone' => $cancelled ? 'void' : ($refunded > 0 ? 'refund' : 'paid'),
            'cancelled' => $cancelled ? ['at' => DisplayTime::format($invoice->cancelled_at, 'd M Y'), 'reason' => (string) $invoice->cancel_reason] : null,
            'brand' => [
                'name' => $brand,
                'mark' => mb_strtoupper(mb_substr((string) ($branding['brand_mark'] ?? $brand), 0, 2)),
                'tagline' => (string) ($branding['tagline'] ?? 'Interior BOQ & Studio SaaS Platform'),
                'logo' => $this->logo($branding),
                'signature' => $cancelled ? null : $this->signature($branding),
            ],
            // The theme of SaaS Admin.
            'colors' => PaperColors::ofPlatform(),
            'contact' => $this->contact($tax['seller']['address'] ?? ''),
            // With GST the seller is the registered business; without it the brand alone issues the invoice.
            'seller' => $tax === null ? null : $tax['seller'] + ['state' => $tax['seller_state']],
            'buyer' => [
                'name' => (string) $invoice->company_name,
                'contact' => $company?->contact_name,
                'reach' => array_values(array_filter([$company?->contact_email, $company?->phone])),
                'address' => implode(', ', array_filter([$company?->business_address, $company?->city])),
                'gstin' => $tax === null ? $company?->gstin : $tax['buyer_gstin'],
                'supply' => $tax['supply'] ?? null,
            ],
            'item' => [
                'name' => $invoice->plan_name.' Plan',
                'note' => $brand.' workspace subscription',
                'code' => isset($tax['sac']) ? 'SAC '.$tax['sac'] : null,
                'cycle' => $cycle ?? 'Subscription',
                'amount' => $money($taxable),
            ],
            'rows' => [
                [$tax === null ? 'Subtotal' : 'Taxable value', $money($taxable)],
                // Without GST that is said too, so nobody has to guess whether tax is in the amount.
                ...($tax === null ? [['GST', 'Not charged']] : array_map(fn (array $line): array => [$line[0], $money($line[1])], $tax['lines'])),
                ['Amount paid', $money($amount)],
                ...($refunded > 0 ? [['Approved refunds', '− '.$money($refunded)]] : []),
            ],
            'tax' => $tax === null ? 'Not charged' : implode(' + ', array_map(fn (array $line): string => $line[0].' '.$money($line[1]), $tax['lines'])),
            'net' => $money($net),
            'words' => $invoice->currency === 'INR' ? AmountInWords::rupees($net) : null,
            'payment' => array_filter([
                'Payment method' => match ($invoice->channel) {
                    'razorpay' => 'Razorpay (online)',
                    'bank_transfer' => 'Bank transfer (NEFT / IMPS)',
                    'upi' => 'UPI',
                    default => 'Cash',
                },
                'Payment ID' => $this->reference($invoice),
                'Transaction ID' => KeptInvoices::transaction($invoice),
                'Settled on' => DisplayTime::format($invoice->issued_at, 'd M Y, g:i a', true),
                'Billing cycle' => $cycle,
                'Ledger reference' => (string) $invoice->number,
            ]),
            'notes' => array_filter([
                'This is a computer-generated invoice issued by '.$brand.'.',
                $cancelled ? 'It was cancelled and is kept for the record only.' : 'It is issued for a payment already received; nothing more is due on it.',
                $tax === null ? null : 'Tax is not payable on reverse charge.',
            ]),
        ];
    }

    /**
     * How to reach the seller, for the From block and the foot of the paper. The registered address wins when the
     * invoice carries GST; otherwise it is the address SaaS Admin keeps under Settings > Website.
     *
     * @return array<string, string> only the details that are filled in
     */
    private function contact(string $registered): array
    {
        $general = $this->settings->read('general');
        $website = $this->settings->websiteContent();
        $first = fn (string ...$values): string => (string) collect($values)->map(fn (string $value): string => trim($value))->first(fn (string $value): bool => $value !== '');

        return array_filter([
            'address' => $first($registered, implode(', ', array_filter(array_map('trim', preg_split('/\R/', $website['address']) ?: [])))),
            'email' => $first((string) ($general['support_email'] ?? ''), $website['contact_email']),
            'phone' => $first((string) ($general['support_phone'] ?? ''), $website['contact_phone']),
            'site' => (string) preg_replace('/\Awww\./', '', (string) parse_url(route('website.home'), PHP_URL_HOST)),
        ], fn (string $value): bool => $value !== '');
    }

    /** What the customer can quote for this payment: the Razorpay ID, or the number of the recorded payment. */
    private function reference(object $invoice): ?string
    {
        if ($invoice->source !== 'manual') {
            return $invoice->provider_payment_id;
        }
        $manual = KeptInvoices::manualPaymentId($invoice);

        return $manual === null ? null : ReadableId::payment($manual);
    }

    /** @param  array<string, mixed>  $branding */
    private function logo(array $branding): ?string
    {
        $path = $this->uploaded($branding, 'logo_path');

        return $path === null ? null : Cache::remember('saas-invoice-logo:v2:'.sha1($path.'|'.filemtime($path)), now()->addDays(30),
            fn (): ?string => filesize($path) > DocumentImage::LOGO_BYTES ? null : DocumentImage::dataUri(DocumentImage::logo((string) file_get_contents($path))));
    }

    /**
     * The signature from Settings > Branding, already cut out at the upload; null while there is none.
     *
     * @param  array<string, mixed>  $branding
     */
    public function signature(array $branding): ?string
    {
        $path = $this->uploaded($branding, 'signature_path');

        return $path === null ? null : DocumentImage::dataUri((string) file_get_contents($path));
    }

    /** @param  array<string, mixed>  $branding */
    private function uploaded(array $branding, string $key): ?string
    {
        $name = basename((string) ($branding[$key] ?? ''));
        $path = storage_path('app/branding/'.$name);

        return $name !== '' && is_file($path) ? $path : null;
    }
}
