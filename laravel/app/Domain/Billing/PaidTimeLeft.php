<?php

namespace App\Domain\Billing;

use App\Domain\Entitlements\Actions\ManageSubscriptions;
use App\Domain\Entitlements\BillingCycle;
use App\Domain\Entitlements\Models\PlanVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What is left of the time a company paid for. When it moves to another plan the money of those days moves along,
 * not the days: it pays for fewer days of a dearer plan and for more days of a cheaper one.
 */
final readonly class PaidTimeLeft
{
    /** Nobody is paid ahead for longer than this, so the end stays a date the database can hold. */
    private const LONGEST_DAYS = 1826;

    private function __construct(public string $plan, private int $seconds, private float $monthly, private CarbonImmutable $now) {}

    /** Null when nothing paid is running: a trial, a free plan, a period staff gave without a payment, or an ended plan. */
    public static function of(object $subscription): ?self
    {
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $seconds = CarbonImmutable::parse($subscription->ends_at, 'UTC')->getTimestamp() - $now->getTimestamp();
        $current = $seconds > 0 ? PlanVersion::query()->find($subscription->plan_version_id) : null;
        $monthly = $current === null ? 0.0 : self::monthly($current, (string) $subscription->cycle);
        if ($monthly <= 0.0 || ManageSubscriptions::runsOnFreePeriod($subscription) || ! DB::table('subscription_period_grants')
            ->where('tenant_id', $subscription->tenant_id)->where('subscription_id', $subscription->id)->exists()) {
            return null;
        }

        return new self((string) $current->name, $seconds, $monthly, $now);
    }

    public function days(): int
    {
        return (int) ceil($this->seconds / 86400);
    }

    public function daysOn(PlanVersion $target, string $cycle): int
    {
        return (int) ceil($this->secondsOn($target, $cycle) / 86400);
    }

    /** When the time left would run out on this plan. A period bought now starts there. */
    public function endsOn(PlanVersion $target, string $cycle): CarbonImmutable
    {
        return $this->now->addSeconds($this->secondsOn($target, $cycle));
    }

    /** When the plan would run out if one period of it were bought now. */
    public function untilWithPeriod(PlanVersion $target, string $cycle): CarbonImmutable
    {
        return CarbonImmutable::instance(BillingCycle::addPeriod($this->endsOn($target, $cycle), $cycle));
    }

    private function secondsOn(PlanVersion $target, string $cycle): int
    {
        $price = self::monthly($target, $cycle);

        return $price <= 0.0 ? 0 : (int) min(round($this->seconds * $this->monthly / $price), max($this->seconds, self::LONGEST_DAYS * 86400));
    }

    private static function monthly(PlanVersion $version, string $cycle): float
    {
        return $version->amountForCycle($cycle) / BillingCycle::months($cycle);
    }
}
