<?php

namespace App\Domain\Billing;

use App\Domain\Entitlements\Actions\ManageSubscriptions;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\SubscriptionStatus;
use App\Domain\Platform\Actions\SaasEmails;
use App\Domain\Tenancy\TenantContext;
use App\Support\DisplayTime;
use Illuminate\Support\Facades\DB;

/** A company whose plan or trial is over goes back to the free plan by itself. Nothing it saved is deleted. */
class SwitchToFreePlan
{
    public function __construct(private TenantContext $context, private ManageSubscriptions $subscriptions, private SaasEmails $emails) {}

    public function handle(): PlanVersion
    {
        return DB::transaction(function (): PlanVersion {
            $tenantId = $this->context->id();
            DB::table('tenants')->where('id', $tenantId)->where('status', 'active')->lockForUpdate()->firstOrFail();
            $subscription = DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->lockForUpdate()->first();
            $free = Plan::freeOnSale();
            if ($subscription === null || $free === null) {
                throw new PlanConflict('There is no free plan to switch to right now. Please contact support.');
            }
            $reason = $this->blocked($subscription);
            if ($reason !== null) {
                throw new PlanConflict($reason);
            }
            $before = (string) DB::table('plan_versions')->where('id', $subscription->plan_version_id)->value('name');
            $this->subscriptions->startFreePeriod($subscription, $free);
            $this->emails->planChanged($tenantId, $before, (string) $free->name, (string) $subscription->public_id, (int) $subscription->revision + 1);

            return $free;
        }, 3);
    }

    /** Why the company cannot switch to Free right now, in words, or null when it can. */
    public function blocked(object $subscription): ?string
    {
        if ($subscription->status === SubscriptionStatus::Suspended->value) {
            return 'Your subscription is on hold. Please contact support.';
        }
        if (PlanVersion::query()->findOrFail($subscription->plan_version_id)->isFree()) {
            return 'Your company is already on a free plan.';
        }
        $running = SubscriptionStatus::from($subscription->status)->effective($subscription->ends_at, $subscription->grace_ends_at) === SubscriptionStatus::Active;
        if ($running && ! ManageSubscriptions::runsOnFreePeriod($subscription)) {
            return 'Your plan runs until '.DisplayTime::format($subscription->ends_at, 'd M Y').'. You can switch to Free after that.';
        }
        if (DB::table('manual_subscription_payments')->where('tenant_id', $subscription->tenant_id)->where('state', 'pending')->exists()) {
            return 'A payment you sent is being verified. Please wait for that first.';
        }
        if (UpgradeSubscriptionPlan::paysAutomatically((int) $subscription->tenant_id)) {
            return 'Automatic payment is still on for your plan. Ask support to stop it first.';
        }
        if (DB::table('billing_orders')->where('tenant_id', $subscription->tenant_id)->whereIn('status', ['creating', 'reconciling', 'ready'])->exists()) {
            return 'An online payment is still open. Complete it or cancel it first.';
        }

        return null;
    }
}
