<?php

namespace App\Domain\Billing;

use App\Domain\Entitlements\PlanPrice;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Support\GstState;
use Illuminate\Support\Facades\DB;

/**
 * GST on what companies pay for their plan, as SaaS Admin set it up. Off until it is switched on there: then nothing
 * is added and no invoice mentions it. A plan's price stays the price without what is added here.
 */
class SaleTax
{
    public const OFF = 'off';

    /** Plan prices are without GST: it is added when the company pays. */
    public const EXTRA = 'extra';

    /** Plan prices already hold the GST: the company pays the plan price. */
    public const INCLUDED = 'included';

    public function __construct(private PlatformSettings $settings) {}

    public function mode(): string
    {
        $mode = $this->settings->read('tax')['gst_mode'] ?? self::OFF;

        return in_array($mode, [self::EXTRA, self::INCLUDED], true) && $this->basisPoints() > 0 ? $mode : self::OFF;
    }

    public function on(): bool
    {
        return $this->mode() !== self::OFF;
    }

    /** The rate in percent as people write it: 18 or 12.5. */
    public function rate(): string
    {
        return self::percent($this->basisPoints());
    }

    /** What a company pays for a plan price. */
    public function total(int $price): int
    {
        return $this->mode() === self::EXTRA ? $price + $this->taxOn($price) : $price;
    }

    /** Shown after a plan price: "+ 18% GST", "incl. 18% GST" or nothing. */
    public function note(): string
    {
        return match ($this->mode()) {
            self::EXTRA => '+ '.$this->rate().'% GST',
            self::INCLUDED => 'incl. '.$this->rate().'% GST',
            default => '',
        };
    }

    /** How the amount to pay is made up: "₹1,000.00 + 18% GST ₹180.00", or null without GST. */
    public function breakup(int $price): ?string
    {
        return match ($this->mode()) {
            self::EXTRA => '₹'.PlanPrice::formatIndian($price).' + '.$this->rate().'% GST ₹'.PlanPrice::formatIndian($this->taxOn($price)),
            self::INCLUDED => 'incl. '.$this->rate().'% GST ₹'.PlanPrice::formatIndian($this->taxOn($price)),
            default => null,
        };
    }

    /**
     * What to save with a new payment for this plan price: the amount, and the GST in it when there is any.
     *
     * @return array{amount_minor: int, tax?: string}
     */
    public function charge(int $price): array
    {
        $values = $this->settings->read('tax');

        return ['amount_minor' => $this->total($price)] + ($this->on() ? ['tax' => json_encode([
            'rate' => $this->rate(), 'price' => $price, 'tax' => $this->taxOn($price),
            'sac' => (string) ($values['gst_sac'] ?? ''),
            'seller' => ['name' => (string) ($values['gst_legal_name'] ?? ''), 'address' => (string) ($values['gst_address'] ?? ''), 'gstin' => (string) ($values['gst_gstin'] ?? '')],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)] : []);
    }

    /** The plan price a payment was made for, without the GST that was added to it. */
    public static function price(object $payment): int
    {
        return (int) (self::recorded($payment)['price'] ?? $payment->amount_minor);
    }

    /**
     * The GST that was saved with a payment or an invoice.
     *
     * @return array<string, mixed>|null
     */
    public static function recorded(object $payment): ?array
    {
        $tax = json_decode((string) ($payment->tax ?? ''), true);

        return is_array($tax) ? $tax : null;
    }

    /** Copies the GST of the payment behind it on a new invoice, with the state of the company that decides how it splits. */
    public function onNewInvoice(object $invoice): void
    {
        $payment = match ($invoice->source) {
            'checkout' => DB::table('billing_orders as payment')->join('billing_captures as settled', 'settled.billing_order_id', '=', 'payment.id'),
            'mandate' => DB::table('billing_mandates as payment')->join('billing_mandate_charges as settled', 'settled.mandate_id', '=', 'payment.id'),
            default => DB::table('manual_subscription_payments as payment')->join('manual_subscription_payments as settled', 'settled.id', '=', 'payment.id'),
        };
        $tax = self::recorded($payment->where('settled.id', $invoice->source_id)->firstOrFail(['payment.*']));
        if ($tax === null) {
            return;
        }
        $buyer = GstState::code($gstin = DB::table('tenants')->where('id', $invoice->tenant_id)->value('gstin'));
        DB::table('saas_invoices')->where('id', $invoice->id)->update(['tax' => json_encode($tax + [
            'buyer_gstin' => $buyer === null ? null : $gstin,
            // Without a GSTIN the company counts as being in the seller's own state.
            'supply' => $buyer ?? GstState::code($tax['seller']['gstin'] ?? null),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
    }

    /**
     * What a tax invoice prints, or null for an invoice without GST.
     *
     * @return array{rate: string, sac: string, seller: array<string, string>, seller_state: string, buyer_gstin: ?string, supply: string, taxable: int, lines: list<array{0: string, 1: int}>}|null
     */
    public static function forInvoice(object $invoice): ?array
    {
        $tax = self::recorded($invoice);
        if ($tax === null) {
            return null;
        }
        $seller = (string) GstState::code($tax['seller']['gstin'] ?? null);
        $supply = (string) ($tax['supply'] ?? $seller);
        $amount = (int) $tax['tax'];
        $half = self::percent((int) round((float) $tax['rate'] * 50));

        return [
            'rate' => (string) $tax['rate'], 'sac' => (string) ($tax['sac'] ?? ''), 'seller' => $tax['seller'], 'seller_state' => GstState::label($seller),
            'buyer_gstin' => $tax['buyer_gstin'] ?? null, 'supply' => GstState::label($supply), 'taxable' => (int) $invoice->amount_minor - $amount,
            'lines' => $supply === $seller
                ? [['CGST '.$half.'%', intdiv($amount, 2)], ['SGST '.$half.'%', intdiv($amount, 2)]]
                : [['IGST '.$tax['rate'].'%', $amount]],
        ];
    }

    /** SQL for the amount a company would pay for this plan price today. */
    public function sqlTotal(string $price): string
    {
        return $this->mode() === self::EXTRA ? '('.$price.' + 2 * ROUND('.$price.' * '.$this->basisPoints().' / 20000))' : $price;
    }

    /** The GST in or on a plan price in paise. Always an even number, so that CGST and SGST are equal halves of it. */
    private function taxOn(int $price): int
    {
        $rate = $this->basisPoints();

        return 2 * (int) round($price * $rate / (2 * ($this->mode() === self::INCLUDED ? 10000 + $rate : 10000)));
    }

    private function basisPoints(): int
    {
        return (int) round(100 * (float) ($this->settings->read('tax')['gst_rate'] ?? 0));
    }

    private static function percent(int $basisPoints): string
    {
        return rtrim(rtrim(number_format($basisPoints / 100, 2, '.', ''), '0'), '.');
    }
}
