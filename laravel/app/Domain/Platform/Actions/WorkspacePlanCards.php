<?php

namespace App\Domain\Platform\Actions;

use App\Domain\Billing\SaleTax;
use App\Domain\Entitlements\BillingCycle;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Entitlements\PlanExtras;
use App\Domain\Entitlements\PlanPrice;
use App\Domain\Entitlements\StorageAllowance;
use App\Domain\WhatsApp\WhatsAppModule;

/** The BOQ app's published plans as price cards for the public website. */
class WorkspacePlanCards
{
    private const CYCLE_UNITS = [
        BillingCycle::MONTHLY => 'per month',
        BillingCycle::QUARTERLY => 'per 3 months',
        BillingCycle::HALF_YEARLY => 'per 6 months',
        BillingCycle::ANNUAL => 'per year',
    ];

    public function __construct(private SaleTax $tax) {}

    /** @var list<array<string, mixed>>|null */
    private ?array $cards = null;

    /**
     * Published plans, cheapest first. The figures shown first are the monthly ones.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->cards ??= $this->build();
    }

    /** @return list<array<string, mixed>> */
    private function build(): array
    {
        $plans = Plan::query()
            ->onSale()
            ->with('publishedVersion')
            ->get()
            ->filter(fn (Plan $plan): bool => $plan->publishedVersion !== null)
            ->sortBy([
                fn (Plan $a, Plan $b): int => $a->publishedVersion->monthly_amount_minor <=> $b->publishedVersion->monthly_amount_minor,
                fn (Plan $a, Plan $b): int => $a->id <=> $b->id,
            ])
            ->values();

        $paid = $plans->filter(fn (Plan $plan): bool => ! $this->free($plan->publishedVersion))->values();
        $popularId = $paid->count() >= 2 ? $paid[1]->id : null;

        $cards = [];
        foreach ($plans as $plan) {
            /** @var PlanVersion $version */
            $version = $plan->publishedVersion;

            $cycles = [];
            foreach (BillingCycle::VALUES as $cycle) {
                $amount = $version->amountForCycle($cycle);
                $cycles[$cycle] = [
                    'price' => $amount === 0 ? 'Free' : $this->rupees($amount),
                    'gst' => $amount === 0 ? '' : $this->tax->note(),
                    'period' => $amount === 0 ? 'no card needed' : self::CYCLE_UNITS[$cycle],
                    'href' => route('website.sign-up', ['plan' => $version->public_id, 'cycle' => $cycle]),
                ];
            }

            $cards[] = [
                'name' => (string) $version->name,
                'users' => ($version->custom_seats ?? false) ? 'Custom users' : $version->seat_limit.' '.((int) $version->seat_limit === 1 ? 'User' : 'Users'),
                'popular' => $plan->id === $popularId,
                'free' => $this->free($version),
                'features' => $this->features($version),
                'cycles' => $cycles,
            ] + $cycles[BillingCycle::MONTHLY];
        }

        return $cards;
    }

    private function free(PlanVersion $version): bool
    {
        return $version->monthly_amount_minor < 100 && $version->annual_amount_minor < 100;
    }

    /** @return list<string> */
    private function features(PlanVersion $version): array
    {
        $boqLimit = (int) ($version->boq_limit ?? 0);
        $pdfOnly = (bool) ($version->boq_pdf_only ?? false);

        $lines = [
            ($version->custom_seats ?? false) ? 'Custom user logins' : $version->seat_limit.' user '.((int) $version->seat_limit === 1 ? 'login' : 'logins'),
            ($version->custom_storage ?? false) ? 'Custom storage' : StorageAllowance::label((int) $version->storage_limit_bytes).' storage',
            ($version->unlimited_leads ?? true) ? 'Unlimited leads' : (PlanExtras::leadsPerMonth($version) > 0 ? PlanVersion::leadAllowanceLabel($version).' leads' : null),
            ($boqLimit > 0 ? 'Up to '.number_format($boqLimit).' BOQs' : 'Unlimited BOQs').($pdfOnly ? ' (PDF)' : ''),
            $version->meta_integration ? 'Meta lead integration' : null,
            ($version->google_integration ?? false) ? 'Google lead integration' : null,
            ($version->conversion_api ?? false) ? 'Conversion API' : null,
            ($version->personal_whatsapp ?? false) ? 'Personal WhatsApp'.$this->numbers((int) ($version->whatsapp_qr_limit ?? 0)) : null,
            ($version->whatsapp_business_api ?? false) ? (WhatsAppModule::enabled() ? 'WhatsApp Business API'.$this->numbers((int) ($version->whatsapp_api_limit ?? 0)) : 'WhatsApp Business API (coming soon)') : null,
            match ((string) ($version->automation_level ?? 'none')) {
                'advanced' => 'Advanced automation',
                'standard' => 'Automation',
                default => null,
            },
            ($version->site_visit ?? false) ? 'Site visits' : null,
            ($version->mobile_app ?? false) ? 'Mobile app' : null,
            ($version->web_access ?? true) ? 'Web access' : null,
        ];

        return array_values(array_filter($lines, fn (?string $line): bool => $line !== null));
    }

    private function rupees(int $minor): string
    {
        $text = PlanPrice::formatIndian($minor);

        return '₹'.(str_ends_with($text, '.00') ? substr($text, 0, -3) : $text);
    }

    private function numbers(int $limit): string
    {
        return $limit === 0 ? '' : ' ('.$limit.' '.($limit === 1 ? 'number' : 'numbers').')';
    }
}
