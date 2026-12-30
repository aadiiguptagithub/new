<?php

namespace App\Domain\Crm;

use App\Domain\Entitlements\EntitlementDenied;
use App\Domain\Entitlements\PlanExtras;
use App\Support\DisplayTime;
use Illuminate\Support\Facades\DB;

/**
 * The leads a month of a plan without "Unlimited leads". It stops people from adding more by hand. A lead that comes
 * in by itself (Meta, website, WhatsApp) is always saved, because a refused one would be lost for good.
 */
final class LeadAllowance
{
    /** @return array{limit: int, used: int} limit 0 means no limit */
    public static function of(int $tenantId): array
    {
        $version = DB::table('tenant_subscriptions as s')->join('plan_versions as pv', 'pv.id', '=', 's.plan_version_id')
            ->where('s.tenant_id', $tenantId)->first(['pv.id', 'pv.unlimited_leads']);
        $limit = $version === null ? 0 : PlanExtras::leadsPerMonth($version);

        return ['limit' => $limit, 'used' => $limit === 0 ? 0 : DB::table('leads')->where('tenant_id', $tenantId)
            ->where('created_at', '>=', DisplayTime::now()->startOfMonth()->utc())->count()];
    }

    public static function ensureOneMore(int $tenantId): void
    {
        $leads = self::of($tenantId);
        if ($leads['limit'] > 0 && $leads['used'] >= $leads['limit']) {
            throw new EntitlementDenied('Your plan allows '.number_format($leads['limit']).' leads a month and '.number_format($leads['used'])
                .' came in this month. Leads from Meta, your website and WhatsApp are still saved. To add more yourself, choose a bigger plan.');
        }
    }
}
