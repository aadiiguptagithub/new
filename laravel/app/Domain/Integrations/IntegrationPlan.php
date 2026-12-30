<?php

namespace App\Domain\Integrations;

use App\Domain\Entitlements\BillingCycle;
use App\Domain\Entitlements\SubscriptionStatus;
use Illuminate\Support\Facades\DB;

final class IntegrationPlan
{
    public static function activePlanVersion(int $tenantId): ?object
    {
        $tenant = DB::table('tenants')->where('id', $tenantId)->first(['status']);
        if ($tenant?->status !== 'active') {
            return null;
        }

        $subscription = DB::table('tenant_subscriptions as s')
            ->join('plan_versions as pv', 'pv.id', '=', 's.plan_version_id')
            ->where('s.tenant_id', $tenantId)
            ->orderByDesc('s.id')
            ->first([
                's.status', 's.starts_at', 's.ends_at', 's.grace_ends_at',
                'pv.meta_integration', 'pv.google_integration',
                'pv.unlimited_leads', 'pv.boq_pdf_only', 'pv.conversion_api',
                'pv.personal_whatsapp', 'pv.whatsapp_business_api', 'pv.whatsapp_qr_limit', 'pv.whatsapp_api_limit',
                'pv.automation_level', 'pv.site_visit', 'pv.mobile_app',
                'pv.web_access', 'pv.custom_seats', 'pv.custom_storage',
            ]);

        if ($subscription === null || now()->lessThan($subscription->starts_at)) {
            return null;
        }

        $effective = SubscriptionStatus::from((string) $subscription->status)
            ->effective($subscription->ends_at, $subscription->grace_ends_at);

        return $effective->allowsAccess() ? $subscription : null;
    }

    /**
     * True when the company had a subscription and it has run out or been suspended. A free plan
     * whose period is only waiting for its automatic renewal does not count as lapsed.
     */
    public static function lapsed(int $tenantId): bool
    {
        $subscription = DB::table('tenant_subscriptions as s')
            ->join('plan_versions as pv', 'pv.id', '=', 's.plan_version_id')
            ->where('s.tenant_id', $tenantId)
            ->orderByDesc('s.id')
            ->first(['s.status', 's.cycle', 's.ends_at', 's.grace_ends_at', 'pv.monthly_amount_minor', 'pv.quarterly_amount_minor', 'pv.half_yearly_amount_minor', 'pv.annual_amount_minor']);
        if ($subscription === null) {
            return false;
        }
        $status = SubscriptionStatus::from((string) $subscription->status);
        if ($status->effective($subscription->ends_at, $subscription->grace_ends_at)->allowsAccess()) {
            return false;
        }

        return in_array($status, [SubscriptionStatus::Expired, SubscriptionStatus::Suspended, SubscriptionStatus::Trial], true)
            || BillingCycle::amountFromVersion($subscription, (string) $subscription->cycle) > 0;
    }

    /**
     * True while the SaaS admin keeps the subscription on hold. Only then an enquiry is refused. After a plan has
     * merely ended it is still saved, because a refused one is lost for good: the studio cannot work on it until it
     * has a plan again, see AuthorizeCrmWrite.
     */
    public static function onHold(int $tenantId): bool
    {
        return DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->where('status', SubscriptionStatus::Suspended->value)->exists();
    }

    /** True when the company's plan does not include this feature. Its dates do not matter here: see lapsed(). */
    public static function leavesOut(int $tenantId, string $feature): bool
    {
        $version = DB::table('tenant_subscriptions as s')->join('plan_versions as pv', 'pv.id', '=', 's.plan_version_id')
            ->where('s.tenant_id', $tenantId)->orderByDesc('s.id')->first(['pv.meta_integration', 'pv.google_integration']);

        return $version !== null && ! (bool) ($version->{$feature} ?? false);
    }

    /**
     * True when the running plan sends quotations as a PDF only: no client web link.
     * A studio without a running plan is stopped by the other gates, not by this one.
     */
    public static function pdfOnly(int $tenantId): bool
    {
        $version = self::activePlanVersion($tenantId);

        return $version !== null && (bool) ($version->boq_pdf_only ?? false);
    }

    public static function allows(int $tenantId, string $feature): bool
    {
        $pv = self::activePlanVersion($tenantId);
        if ($pv === null) {
            return false;
        }

        return match ($feature) {
            'automation' => in_array((string) ($pv->automation_level ?? 'none'), ['standard', 'advanced'], true),
            'automation_advanced' => (string) ($pv->automation_level ?? 'none') === 'advanced',
            'boq_full' => ! (bool) ($pv->boq_pdf_only ?? false),
            default => (bool) ($pv->{$feature} ?? false),
        };
    }
}
