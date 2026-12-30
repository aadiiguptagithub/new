<?php

namespace App\Domain\Boq;

use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\EntitlementDenied;
use App\Domain\Entitlements\SubscriptionStatus;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use LogicException;

class BoqAccess
{
    public function __construct(private TenantContext $context) {}

    public function allows(): bool
    {
        return app(ManageQuota::class)->snapshot()['access'];
    }

    public function lock(): object
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('BOQ subscription authority requires a transaction.');
        }
        $tenant = DB::table('tenants')->where('id', $this->context->id())->lockForUpdate()->firstOrFail();
        $subscription = DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->lockForUpdate()->first();
        if ($tenant->status !== 'active' || $subscription === null || now()->lessThan($subscription->starts_at)
            || ! SubscriptionStatus::from($subscription->status)->effective($subscription->ends_at, $subscription->grace_ends_at)->allowsAccess()) {
            throw new EntitlementDenied('An available subscription is required to change BOQs or send quotations.');
        }

        return $tenant;
    }

    /** BOQs counted against the plan: those of leads that are not archived. */
    public static function boqsUsed(int $tenantId): int
    {
        return DB::table('boq_templates')->where('tenant_id', $tenantId)->where('kind', 'scope')->where('status', 'active')->count();
    }

    /** Quotations counted against the plan: one per BOQ. Its later versions (V2, V3…) are the same quotation. */
    public static function quotationsUsed(int $tenantId): int
    {
        return DB::table('boq_quotations')->where('tenant_id', $tenantId)->distinct()->count('template_id');
    }

    /**
     * @return array{boq_limit: int, quotation_limit: int}
     */
    public function planLimits(int $tenantId): array
    {
        $version = DB::table('tenant_subscriptions as s')
            ->join('plan_versions as pv', 'pv.id', '=', 's.plan_version_id')
            ->where('s.tenant_id', $tenantId)
            ->orderByDesc('s.id')
            ->first(['pv.boq_limit', 'pv.quotation_limit']);

        return [
            'boq_limit' => (int) ($version->boq_limit ?? 0),
            'quotation_limit' => (int) ($version->quotation_limit ?? 0),
        ];
    }
}
