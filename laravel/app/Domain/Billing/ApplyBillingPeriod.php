<?php

namespace App\Domain\Billing;

use App\Domain\Entitlements\Actions\ManageSubscriptions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ApplyBillingPeriod
{
    public function __construct(private ManageSubscriptions $subscriptions) {}

    /** Called while the tenant and its current subscription are locked. */
    public function handle(object $subscription, string $reference, int $amount, string $currency): void
    {
        $start = CarbonImmutable::now('UTC')->startOfSecond();
        $endsAt = CarbonImmutable::parse($subscription->ends_at, 'UTC');
        $graceAt = CarbonImmutable::parse($subscription->grace_ends_at, 'UTC');
        // After a free period there are no paid days left to add to, even when the company paid earlier.
        $previousGrant = ! ManageSubscriptions::runsOnFreePeriod($subscription) && DB::table('subscription_period_grants')
            ->where('tenant_id', $subscription->tenant_id)->where('subscription_id', $subscription->id)->exists();
        if ($previousGrant && $endsAt->greaterThan($start)) {
            $start = $endsAt;
        } elseif ($this->paidAndInGrace($subscription, $start, $endsAt, $graceAt)) {
            // The grace days were already used on the old period: the new one starts where it ended.
            $start = $endsAt;
        }

        $this->subscriptions->activateVerifiedPeriod(new VerifiedBillingPeriod($reference, (int) $subscription->tenant_id,
            (int) $subscription->plan_version_id, $subscription->cycle, $currency, $amount, $start, (int) $endsAt->diffInDays($graceAt)));
    }

    private function paidAndInGrace(object $subscription, CarbonImmutable $now, CarbonImmutable $endsAt, CarbonImmutable $graceAt): bool
    {
        $underlying = $subscription->status === 'suspended' ? ($subscription->suspended_from ?? null) : $subscription->status;

        return in_array($underlying, ['active', 'grace'], true)
            && $endsAt->lessThanOrEqualTo($now) && $graceAt->greaterThan($now)
            && ! ManageSubscriptions::runsOnFreePeriod($subscription);
    }
}
