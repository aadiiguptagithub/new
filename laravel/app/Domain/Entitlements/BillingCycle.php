<?php

namespace App\Domain\Entitlements;

use Carbon\CarbonInterface;

final class BillingCycle
{
    public const MONTHLY = 'monthly';

    public const QUARTERLY = 'quarterly';

    public const HALF_YEARLY = 'half_yearly';

    public const ANNUAL = 'annual';

    /** @var list<string> */
    public const VALUES = [
        self::MONTHLY,
        self::QUARTERLY,
        self::HALF_YEARLY,
        self::ANNUAL,
    ];

    public const VALIDATION_RULE = 'in:monthly,quarterly,half_yearly,annual';

    public static function normalize(?string $cycle): string
    {
        return in_array($cycle, self::VALUES, true) ? (string) $cycle : self::MONTHLY;
    }

    public static function months(string $cycle): int
    {
        return match ($cycle) {
            self::QUARTERLY => 3,
            self::HALF_YEARLY => 6,
            self::ANNUAL => 12,
            default => 1,
        };
    }

    public static function label(string $cycle): string
    {
        return match ($cycle) {
            self::QUARTERLY => 'Quarterly',
            self::HALF_YEARLY => 'Half-Yearly',
            self::ANNUAL => 'Yearly',
            default => 'Monthly',
        };
    }

    public static function paymentTerm(string $cycle): string
    {
        return match ($cycle) {
            self::QUARTERLY => '3 Months',
            self::HALF_YEARLY => '6 Months',
            self::ANNUAL => '12 Months',
            default => '1 Month',
        };
    }

    public static function periodSuffix(string $cycle): string
    {
        return match ($cycle) {
            self::QUARTERLY => '/ 3 mo',
            self::HALF_YEARLY => '/ 6 mo',
            self::ANNUAL => '/ yr',
            default => '/ mo',
        };
    }

    public static function billingNote(string $cycle): string
    {
        return match ($cycle) {
            self::QUARTERLY => 'Billed every 3 months in INR',
            self::HALF_YEARLY => 'Billed every 6 months in INR',
            self::ANNUAL => 'Billed yearly (12 months) in INR',
            default => 'Billed monthly in INR',
        };
    }

    public static function amountColumn(string $cycle): string
    {
        return match ($cycle) {
            self::QUARTERLY => 'quarterly_amount_minor',
            self::HALF_YEARLY => 'half_yearly_amount_minor',
            self::ANNUAL => 'annual_amount_minor',
            default => 'monthly_amount_minor',
        };
    }

    public static function amountFromVersion(object $version, string $cycle): int
    {
        $col = self::amountColumn($cycle);
        if (isset($version->{$col}) && (int) $version->{$col} > 0) {
            return (int) $version->{$col};
        }

        // Safe fallback for legacy plan versions created before quarterly/half_yearly columns existed
        $monthly = (int) ($version->monthly_amount_minor ?? 0);
        $annual = (int) ($version->annual_amount_minor ?? 0);

        return match ($cycle) {
            // A paid plan is never free for a year: a missing yearly price means twelve months.
            self::ANNUAL => $annual > 0 ? $annual : $monthly * 12,
            self::QUARTERLY => $monthly * 3,
            self::HALF_YEARLY => $monthly * 6,
            default => $monthly,
        };
    }

    public static function addPeriod(CarbonInterface $start, string $cycle): CarbonInterface
    {
        return match ($cycle) {
            self::QUARTERLY => $start->addMonthsNoOverflow(3),
            self::HALF_YEARLY => $start->addMonthsNoOverflow(6),
            self::ANNUAL => $start->addYearNoOverflow(),
            default => $start->addMonthNoOverflow(),
        };
    }

    public static function maxDays(string $cycle): int
    {
        return match ($cycle) {
            self::QUARTERLY => 95,
            self::HALF_YEARLY => 186,
            self::ANNUAL => 366,
            default => 32,
        };
    }

    public static function minDays(string $cycle): int
    {
        return match ($cycle) {
            self::QUARTERLY => 88,
            self::HALF_YEARLY => 178,
            self::ANNUAL => 364,
            default => 27,
        };
    }

    public static function sqlAmountCase(string $subAlias = 's', string $verAlias = 'v'): string
    {
        return "CASE {$subAlias}.cycle WHEN 'annual' THEN CASE WHEN {$verAlias}.annual_amount_minor > 0 THEN {$verAlias}.annual_amount_minor ELSE {$verAlias}.monthly_amount_minor * 12 END WHEN 'half_yearly' THEN CASE WHEN {$verAlias}.half_yearly_amount_minor > 0 THEN {$verAlias}.half_yearly_amount_minor ELSE {$verAlias}.monthly_amount_minor * 6 END WHEN 'quarterly' THEN CASE WHEN {$verAlias}.quarterly_amount_minor > 0 THEN {$verAlias}.quarterly_amount_minor ELSE {$verAlias}.monthly_amount_minor * 3 END ELSE {$verAlias}.monthly_amount_minor END";
    }

    /** The same price spread over the months it pays for, so terms can be added up as monthly revenue. */
    public static function sqlMonthlyCase(string $subAlias = 's', string $verAlias = 'v'): string
    {
        return 'ROUND(('.self::sqlAmountCase($subAlias, $verAlias).") / CASE {$subAlias}.cycle WHEN 'annual' THEN 12 WHEN 'half_yearly' THEN 6 WHEN 'quarterly' THEN 3 ELSE 1 END)";
    }

    /**
     * Every term with its label, for a billing cycle dropdown.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::VALUES as $cycle) {
            $options[$cycle] = self::label($cycle);
        }

        return $options;
    }
}
