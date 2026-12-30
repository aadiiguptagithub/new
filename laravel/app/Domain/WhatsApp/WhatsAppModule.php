<?php

namespace App\Domain\WhatsApp;

use App\Domain\Entitlements\EntitlementDenied;
use App\Domain\Entitlements\PlanExtras;
use App\Domain\Entitlements\PlanPrice;
use App\Domain\Entitlements\PlanStatus;
use App\Domain\Integrations\IntegrationPlan;
use App\Support\PhoneDigits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The on/off switch, the plan rule and the phone format every part of the module shares. */
final class WhatsAppModule
{
    public static function enabled(): bool
    {
        return (bool) config('whatsapp.enabled');
    }

    /** The number a lead is written to: the WhatsApp number given for it, or else its phone. */
    public static function ofLead(?string $phone, mixed $given): ?string
    {
        return (is_string($given) ? self::phone($given) : null) ?? self::phone($phone);
    }

    /** Connecting and sending belong to the plan. Reading what already arrived does not. */
    public static function requirePlan(int $tenantId, string $type = 'official'): void
    {
        if (! self::inPlan($tenantId, $type)) {
            throw new EntitlementDenied('Your plan does not include '.($type === LinkedNumbers::TYPE ? 'personal WhatsApp numbers' : 'the WhatsApp Business API').'. Change it in Plan & Billing.');
        }
    }

    public static function inPlan(int $tenantId, string $type = 'official'): bool
    {
        return IntegrationPlan::allows($tenantId, $type === LinkedNumbers::TYPE ? 'personal_whatsapp' : 'whatsapp_business_api');
    }

    /** @return array{official: bool, qr: bool} which kinds of number the plan includes */
    public static function plans(int $tenantId): array
    {
        return ['official' => self::inPlan($tenantId), 'qr' => self::inPlan($tenantId, LinkedNumbers::TYPE)];
    }

    /**
     * The paid plans on sale that include WhatsApp, cheapest first, as "Interior Pro (₹1,999 a month)".
     *
     * @return list<string>
     */
    public static function plansOnSale(): array
    {
        return DB::table('plans')->join('plan_versions as version', 'version.id', '=', 'plans.published_version_id')
            ->where('plans.status', PlanStatus::Published->value)->whereNotIn('plans.id', PlanExtras::hidden())->where('version.whatsapp_business_api', true)->where('version.monthly_amount_minor', '>', 0)
            ->orderBy('version.monthly_amount_minor')->orderBy('plans.id')->get(['version.name', 'version.monthly_amount_minor as price'])
            ->map(static fn (object $plan): string => $plan->name.' (₹'.Str::chopEnd(PlanPrice::formatIndian((int) $plan->price), '.00').' a month)')->values()->all();
    }

    /** How many numbers of one kind the company may have. The plan decides; 0 there means the standard maximum. */
    public static function limit(int $tenantId, string $type = 'official'): int
    {
        $plan = IntegrationPlan::activePlanVersion($tenantId);
        $own = (int) ($type === LinkedNumbers::TYPE ? $plan->whatsapp_qr_limit ?? 0 : $plan->whatsapp_api_limit ?? 0);

        return $own > 0 ? $own : (int) config('whatsapp.max_numbers', 20);
    }

    /** Digits with the country code, as WhatsApp writes numbers, or null when it is no phone number. */
    public static function phone(?string $typed): ?string
    {
        $typed = trim(PhoneDigits::latin((string) $typed));
        if ($typed === '' || preg_match('/\A\+?[\d\s().\-]+\z/', $typed) !== 1) {
            return null;
        }
        $digits = (string) preg_replace('/\D+/', '', $typed);
        if (str_starts_with($typed, '+')) {
            return preg_match('/\A[1-9]\d{7,14}\z/', $digits) === 1 ? $digits : null;
        }
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        // A leading 0 is the Indian trunk prefix, not part of the number.
        if (strlen($digits) === 11 && $digits[0] === '0') {
            $digits = substr($digits, 1);
        }
        if (strlen($digits) === 10) {
            $digits = '91'.$digits;
        }

        return preg_match('/\A[1-9]\d{10,14}\z/', $digits) === 1 ? $digits : null;
    }

    public static function display(?string $digits): ?string
    {
        if ($digits === null || $digits === '') {
            return null;
        }

        return preg_match('/\A91(\d{5})(\d{5})\z/', $digits, $part) === 1 ? "+91 {$part[1]} {$part[2]}" : '+'.$digits;
    }
}
