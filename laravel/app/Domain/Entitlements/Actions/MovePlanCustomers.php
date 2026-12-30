<?php

namespace App\Domain\Entitlements\Actions;

use App\Domain\Billing\UpgradeSubscriptionPlan;
use App\Domain\Entitlements\BillingCycle;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Entitlements\PlanUsage;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Platform\Actions\SaasEmails;
use App\Support\DisplayTime;
use App\Support\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Takes the companies that are still on an older price version of a plan to the one on sale now. */
class MovePlanCustomers
{
    /** Up to this many companies are moved while the admin waits; more go through the queue. */
    public const AT_ONCE = 50;

    public function __construct(private ManageSubscriptions $subscriptions, private SaasEmails $emails, private RecordPlatformAudit $audit) {}

    public static function waiting(Plan $plan): Builder
    {
        return DB::table('tenant_subscriptions')->where('plan_id', $plan->id)->where('plan_version_id', '<>', $plan->published_version_id ?? 0);
    }

    /** @return array{moved: int, over_limit: int, paying: int} */
    public function handle(Plan $plan, PlanVersion $version, int $actorId, bool $acceptOverLimit): array
    {
        $result = ['moved' => 0, 'over_limit' => 0, 'paying' => 0];
        self::waiting($plan)->select(['id'])->chunkById(100, function ($rows) use ($version, $actorId, $acceptOverLimit, &$result): void {
            foreach ($rows as $row) {
                $result[$this->move((int) $row->id, $version, $actorId, $acceptOverLimit)]++;
            }
        });
        $this->audit->handle($actorId, 'plan.customers_moved', $plan->public_id, changes: ['plan' => $plan->code, 'version' => $version->version] + $result);

        return $result;
    }

    /** @return 'moved'|'over_limit'|'paying' */
    private function move(int $subscriptionId, PlanVersion $version, int $actorId, bool $acceptOverLimit): string
    {
        return DB::transaction(function () use ($subscriptionId, $version, $actorId, $acceptOverLimit): string {
            $tenantId = (int) DB::table('tenant_subscriptions')->where('id', $subscriptionId)->value('tenant_id');
            DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->firstOrFail();
            $row = DB::table('tenant_subscriptions')->where('id', $subscriptionId)->lockForUpdate()->firstOrFail();
            if ((int) $row->plan_id !== $version->plan_id || (int) $row->plan_version_id === $version->id) {
                return 'moved';
            }
            // A payment that is already on its way was made for the old price.
            if ($this->paying($tenantId)) {
                return 'paying';
            }
            if (! $acceptOverLimit && PlanUsage::beyond(PlanUsage::of($tenantId), $version) !== null) {
                return 'over_limit';
            }
            $before = BillingCycle::amountFromVersion(DB::table('plan_versions')->where('id', $row->plan_version_id)->firstOrFail(), (string) $row->cycle);
            $after = $version->amountForCycle((string) $row->cycle);
            $updated = $this->subscriptions->placeOn($row, $version, (string) $row->cycle, 'subscription.new_version', $actorId);
            if ($after > 0 && $after !== $before) {
                $this->emails->enqueue($tenantId, 'plan-price-changed', $row->public_id.':'.$updated->revision, [
                    'plan' => (string) $version->name, 'old_amount' => Money::format($before, $version->currency),
                    'amount' => Money::format($after, $version->currency), 'date' => DisplayTime::format($updated->ends_at, 'd F Y'),
                ]);
            }

            return 'moved';
        }, 3);
    }

    private function paying(int $tenantId): bool
    {
        return DB::table('billing_orders')->where('tenant_id', $tenantId)->whereIn('status', ['creating', 'reconciling', 'ready'])->exists()
            || DB::table('manual_subscription_payments')->where('tenant_id', $tenantId)->where('state', 'pending')->exists()
            || UpgradeSubscriptionPlan::paysAutomatically($tenantId);
    }
}
