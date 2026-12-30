<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class WorkspaceAnnouncements
{
    public static function visibleForTenant(int $tenantId, mixed $now = null): Builder
    {
        $now ??= now();

        return DB::table('platform_announcements as pa')
            ->leftJoin('tenant_subscriptions as ts', fn ($join) => $join->on('ts.tenant_id', '=', DB::raw($tenantId)))
            ->leftJoin('plan_versions as pv', 'pv.id', '=', 'ts.plan_version_id')
            ->where(fn ($q) => $q->whereNull('pa.tenant_id')->orWhere('pa.tenant_id', $tenantId))
            ->where(fn ($q) => $q->whereNull('pa.target_plan_id')->orWhereColumn('pa.target_plan_id', 'pv.plan_id'))
            ->where(fn ($q) => $q->whereNull('pa.target_subscription_status')->orWhereColumn('pa.target_subscription_status', 'ts.status'))
            ->whereNull('pa.withdrawn_at')
            ->where('pa.published_at', '<=', $now)
            ->where('pa.starts_at', '<=', $now)
            ->where('pa.ends_at', '>', $now);
    }
}
