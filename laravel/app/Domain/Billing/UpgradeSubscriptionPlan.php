<?php

namespace App\Domain\Billing;

use App\Domain\Entitlements\Actions\ManageSubscriptions;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\PlanUsage;
use App\Support\DisplayTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class UpgradeSubscriptionPlan
{
    /** The company is on a free plan, for the first time or again after a paid one, and may buy any plan on sale. */
    public function eligible(object $subscription): bool
    {
        return $subscription->status !== 'suspended' && $this->currentPrice($subscription) === 0;
    }

    /**
     * The company is on a paid plan and may move to another one at any time, in the middle of a period too:
     * see PaidTimeLeft for the days it already paid for.
     */
    public function changeable(object $subscription): bool
    {
        return $subscription->status !== 'suspended' && $this->currentPrice($subscription) > 0 && ! self::paysAutomatically((int) $subscription->tenant_id);
    }

    /** An automatic payment goes on for the plan it was set up for, so that has to be stopped before the plan changes. */
    public static function paysAutomatically(int $tenantId): bool
    {
        return DB::table('billing_mandates')->where('tenant_id', $tenantId)->whereNotIn('state', ['cancelled', 'completed', 'expired'])->exists();
    }

    /** Why the current plan cannot be paid for online yet, in words. */
    public function paidUntil(object $subscription): string
    {
        return 'Your current plan is already paid until '.DisplayTime::format($subscription->ends_at, 'd M Y').'. You can renew it online in the last '
            .self::RENEW_WITHIN_DAYS.' days, or choose another plan now.';
    }

    /** An active paid period can be renewed online once it is this close to its end. */
    public const RENEW_WITHIN_DAYS = 7;

    /**
     * The company may pay online for the paid plan it is already on: a trial of it, a period staff
     * assigned that still waits for its first payment, or a paid period that is ending or over.
     */
    public function payable(object $subscription): bool
    {
        if ($subscription->status === 'suspended') {
            return false;
        }
        $version = PlanVersion::query()->find($subscription->plan_version_id);
        if ($version === null || $version->amountForCycle($subscription->cycle) < 100) {
            return false;
        }
        if (in_array($subscription->status, ['trial', 'grace', 'expired'], true)) {
            return true;
        }

        return $subscription->status === 'active'
            && (CarbonImmutable::parse($subscription->ends_at, 'UTC')->lessThanOrEqualTo(CarbonImmutable::now('UTC')->addDays(self::RENEW_WITHIN_DAYS))
                || ManageSubscriptions::runsOnFreePeriod($subscription));
    }

    public function ensureCapacity(int $tenantId, PlanVersion $target): void
    {
        $shortfall = PlanUsage::beyond(PlanUsage::of($tenantId), $target);
        if ($shortfall !== null) {
            throw new PlanConflict('The paid plan must accommodate the company’s current usage: '.$shortfall.'.');
        }
    }

    /** The caller holds the tenant and subscription locks. */
    public function apply(BillingOrder $order, object $subscription): object
    {
        if ((int) $subscription->id !== $order->upgrade_from_subscription_id) {
            throw new PlanConflict('This payment belongs to another subscription. Reconcile the captured payment before applying the new plan.');
        }
        // The customer has already paid. If staff moved the company to the plan it paid for in
        // the meantime, there is nothing left to switch: the payment only needs its period.
        if ((int) $subscription->plan_version_id === $order->plan_version_id && $subscription->cycle === $order->cycle
            && $subscription->status !== 'suspended') {
            return $subscription;
        }
        // A newer free version is still a free plan. A paid one has to be the plan the customer saw when it chose the new one.
        $asOrdered = (int) $subscription->plan_version_id === (int) $order->upgrade_from_version_id && $this->changeable($subscription);
        if (! $asOrdered && ! $this->eligible($subscription)) {
            throw new PlanConflict('The subscription changed after this checkout. Reconcile the captured payment before applying the new plan.');
        }

        return $this->switchTo($subscription, PlanVersion::query()->findOrFail($order->plan_version_id), $order->cycle);
    }

    /**
     * Move the company to the plan it paid for, online or by a bank transfer the SaaS admin checked. What is left of
     * a paid period is turned into days of the new plan of the same worth, and the new period is added after them.
     * Free days are not kept, so the paid period starts today. The caller holds the tenant and subscription locks.
     */
    public function switchTo(object $subscription, PlanVersion $target, string $cycle): object
    {
        if ((int) $subscription->plan_version_id === (int) $target->id && $subscription->cycle === $cycle) {
            return $subscription;
        }
        $this->ensureCapacity((int) $subscription->tenant_id, $target);
        $changes = ['plan_id' => $target->plan_id, 'plan_version_id' => $target->id, 'cycle' => $cycle];
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $endsAt = CarbonImmutable::parse($subscription->ends_at, 'UTC');
        $paid = PaidTimeLeft::of($subscription);
        if ($paid !== null) {
            $changes['ends_at'] = $paid->endsOn($target, $cycle);
            $changes['grace_ends_at'] = $changes['ends_at']->addSeconds((int) $endsAt->diffInSeconds(CarbonImmutable::parse($subscription->grace_ends_at, 'UTC')));
        } elseif ($endsAt->greaterThan($now) || $this->currentPrice($subscription) === 0) {
            $changes['status'] = 'trial';
            if ($endsAt->greaterThan($now) && CarbonImmutable::parse($subscription->starts_at, 'UTC')->lessThan($now)) {
                $changes += ['ends_at' => $now, 'grace_ends_at' => $now];
            }
        }
        DB::table('tenant_subscriptions')->where('tenant_id', $subscription->tenant_id)->where('id', $subscription->id)->update($changes);

        return DB::table('tenant_subscriptions')->where('tenant_id', $subscription->tenant_id)->where('id', $subscription->id)->firstOrFail();
    }

    private function currentPrice(object $subscription): int
    {
        return PlanVersion::query()->findOrFail($subscription->plan_version_id)->amountForCycle($subscription->cycle);
    }
}
