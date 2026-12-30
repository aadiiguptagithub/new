<?php

namespace Tests\Support;

use App\Domain\Entitlements\Models\Plan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Puts a company's plan into each moment of its life, and decides which plans are on sale. */
trait PlanStates
{
    use EntitlementFixture;
    use PanelSession;

    /** state => [saved status, days until the end, days until the end of the extra days, paid for] */
    public const PLAN_STATES = [
        'trial' => ['trial', 10, 13, false],
        'trial, 2 days left' => ['trial', 2, 5, false],
        'trial over' => ['trial', -1, 2, false],
        'trial over long ago' => ['expired', -10, -7, false],
        'paid' => ['active', 20, 27, true],
        'paid, extra days' => ['active', -1, 6, true],
        'extra days' => ['grace', -1, 6, true],
        'paid, over' => ['active', -8, -1, true],
        'over long ago' => ['expired', -20, -13, true],
        'on hold' => ['suspended', 20, 27, true],
    ];

    protected function planState(int $tenantId, string $state): object
    {
        [$status, $ends, $grace, $paid] = self::PLAN_STATES[$state];
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $row = DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->firstOrFail();
        DB::table('tenant_subscriptions')->where('id', $row->id)->update([
            'status' => $status, 'suspended_from' => $status === 'suspended' ? 'active' : null, 'starts_at' => $now->subDays(40),
            'ends_at' => $now->addDays($ends), 'grace_ends_at' => $now->addDays($grace), 'revision' => $row->revision + 1,
        ]);
        if ($paid) {
            DB::table('subscription_events')->insert(['tenant_id' => $tenantId, 'subscription_id' => $row->id, 'revision' => $row->revision + 1,
                'action' => 'period.activated', 'from_status' => 'trial', 'to_status' => $status]);
        }

        return $this->subscriptionOf($tenantId);
    }

    protected function subscriptionOf(int $tenantId): object
    {
        return DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->firstOrFail();
    }

    /** A published plan. Prices in paise, ['monthly' => 0] makes it a free one. */
    protected function planOnSale(string $name, int $monthly, array $terms = []): Plan
    {
        $plan = Plan::factory()->create(['name' => $name]);
        DB::table('plan_versions')->where('id', $plan->latest_version_id)->update(['name' => $name, 'monthly_amount_minor' => $monthly, 'annual_amount_minor' => $monthly * 10] + $terms);
        $plan->forceFill(['status' => 'published', 'published_version_id' => $plan->latest_version_id])->save();

        return $plan->refresh();
    }

    /** Only these plans stay on sale. */
    protected function sellOnly(Plan ...$plans): void
    {
        DB::table('plans')->whereNotIn('id', array_map(static fn (Plan $plan): int => (int) $plan->id, $plans))->update(['status' => 'archived']);
    }

    /** A team member of the company with a built-in role. */
    protected function teamMember(int $tenantId, string $role): object
    {
        return BoqDeskFixture::member($tenantId, $role, Str::headline($role));
    }
}
