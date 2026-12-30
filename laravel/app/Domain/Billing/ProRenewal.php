<?php

namespace App\Domain\Billing;

use App\Domain\Entitlements\BillingCycle;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class ProRenewal
{
    /** Used until the SaaS admin saves another number under Settings → General. */
    public const GRACE_DAYS = 7;

    /** Grace days every paid plan gets after its period ends: the SaaS admin's setting, or 7. */
    public static function graceDays(): int
    {
        $days = app(PlatformSettings::class)->read('general')['default_grace_days'] ?? null;

        return is_numeric($days) && (int) $days >= 1 && (int) $days <= 30 ? (int) $days : self::GRACE_DAYS;
    }

    /** Every paid plan gets the same grace days after its period ends, whatever the plan is called. */
    public static function applies(object $version, string $cycle): bool
    {
        return BillingCycle::amountFromVersion($version, $cycle) > 0;
    }

    /** Every paid plan is reminded before it runs out, whatever it is called. */
    public static function remindable(object $version, string $cycle): bool
    {
        return BillingCycle::amountFromVersion($version, $cycle) > 0;
    }

    public function window(): ?object
    {
        $row = $this->subscription();
        if ($row === null || ! in_array($row->status, ['active', 'grace'], true)) {
            return null;
        }
        $at = static fn (string $time): CarbonImmutable => CarbonImmutable::parse($time, 'UTC');
        $due = $at($row->starts_at)->lessThanOrEqualTo(now()) && $at($row->ends_at)->lessThanOrEqualTo(now()->addDays(3)) && $at($row->grace_ends_at)->greaterThan(now());

        return $due && self::remindable($row, $row->cycle) ? $row : null;
    }

    /** The company's subscription with its plan, read once for a page. */
    public function subscription(): ?object
    {
        $tenantId = app(TenantContext::class)->id();
        $page = app()->bound('request') && request()->attributes->get('_active_http_dispatch') === true ? request()->attributes : null;
        $key = 'plan_subscription:'.$tenantId;
        if ($page?->has($key)) {
            return $page->get($key);
        }
        $row = DB::table('tenant_subscriptions as s')
            ->join('plan_versions as v', 'v.id', '=', 's.plan_version_id')
            ->where('s.tenant_id', $tenantId)
            ->first(['s.id', 's.status', 's.cycle', 's.starts_at', 's.ends_at', 's.grace_ends_at', 'v.plan_id', 'v.name', 'v.monthly_amount_minor', 'v.quarterly_amount_minor', 'v.half_yearly_amount_minor', 'v.annual_amount_minor']);
        $page?->set($key, $row);

        return $row;
    }

    public function reminder(Request $request): array
    {
        $row = $this->window();
        if (! $row) {
            return ['show' => false, 'retry' => 0];
        }

        $now = now()->timestamp;
        $end = CarbonImmutable::parse($row->ends_at, 'UTC');
        $grace = CarbonImmutable::parse($row->grace_ends_at, 'UTC');
        $past = $now >= $end->timestamp;
        $until = $past ? min($now + 600, $grace->timestamp) : $end->timestamp;
        // One notification per sign-in before expiry. Keep the grace timer across reloads and tabs.
        $key = 'pro-reminder:'.hash('sha256', implode('|', [
            $row->id, $row->ends_at, $request->user()->id, $request->session()->getId(),
            $past ? 'grace' : 'upcoming',
        ]));
        $show = Cache::add($key, $until, $until - $now);
        $next = $show ? $until : Cache::get($key, $until);

        return [
            'show' => $show,
            'retry' => max(1, $next - $now),
            'phase' => $past ? 'grace' : 'upcoming',
            'plan' => (string) $row->name,
            'date' => ($past ? $grace : $end)->setTimezone('Asia/Kolkata')->format('d M Y, g:i A').' IST',
        ];
    }
}
