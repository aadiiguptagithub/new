<?php

namespace App\Domain\Retention;

use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\StorageAllowance;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a company without a running paid plan keeps beyond the Free plan: projects, BOQs, quotations and files.
 * Team members, lead forms and WhatsApp numbers are not data: they are never counted here and never deleted.
 *
 * A limit of 0 on a plan is never a reason to delete anything.
 *
 * @phpstan-type Excess array<string, array{used: int, limit: int, over: int}>
 */
class FreeLimitExcess
{
    private const LIMITS = ['projects' => 'project_limit', 'boqs' => 'boq_limit', 'quotations' => 'quotation_limit', 'storage' => 'storage_limit_bytes'];

    /** Active companies on a free plan, or whose plan or trial is over. Not those with a payment on its way. */
    public function studios(?int $tenantId = null): Builder
    {
        $now = now();
        $open = static fn (string $table, string $column, array $states, bool $in = true): \Closure => static fn (Builder $payment) => $payment->selectRaw('1')->from($table)
            ->whereColumn($table.'.tenant_id', 't.id')->whereIn($table.'.'.$column, $states, not: ! $in);

        return DB::table('tenants as t')->join('tenant_subscriptions as s', 's.tenant_id', '=', 't.id')->join('plan_versions as v', 'v.id', '=', 's.plan_version_id')
            ->when($tenantId !== null, fn (Builder $one) => $one->where('t.id', $tenantId))
            ->where('t.status', 'active')->where('s.status', '<>', 'suspended')
            ->where(fn (Builder $unpaid) => $unpaid
                ->where(fn (Builder $free) => $free->where('v.monthly_amount_minor', 0)->where('v.annual_amount_minor', 0))
                ->orWhere('s.status', 'expired')
                ->orWhere(fn (Builder $trial) => $trial->where('s.status', 'trial')->where('s.ends_at', '<=', $now))
                ->orWhere(fn (Builder $plan) => $plan->whereIn('s.status', ['active', 'grace'])->where('s.ends_at', '<=', $now)->where('s.grace_ends_at', '<=', $now)))
            ->whereNotExists($open('manual_subscription_payments', 'state', ['pending']))
            ->whereNotExists($open('billing_orders', 'status', ['creating', 'reconciling', 'ready']))
            ->whereNotExists($open('billing_mandates', 'state', ['cancelled', 'completed', 'expired'], in: false));
    }

    /** @return Excess what this company keeps beyond the Free plan, or nothing */
    public function of(int $tenantId): array
    {
        return $this->all($tenantId)[$tenantId] ?? [];
    }

    /** @return array<int, Excess> by company, only those that are over */
    public function all(?int $tenantId = null): array
    {
        $free = Plan::freeOnSale();
        $found = [];
        $this->studios($tenantId)->select(['s.id', 's.tenant_id', 'v.monthly_amount_minor', 'v.annual_amount_minor', ...array_map(static fn (string $column): string => 'v.'.$column, array_values(self::LIMITS))])
            ->chunkById(500, function (Collection $studios) use ($free, &$found): void {
                $used = $this->used($studios->pluck('tenant_id')->all());
                foreach ($studios as $studio) {
                    // A company on a free plan is measured by its own plan, everyone else by the free plan on sale.
                    $plan = (int) $studio->monthly_amount_minor === 0 && (int) $studio->annual_amount_minor === 0 ? $studio : $free;
                    $excess = $plan === null ? [] : $this->beyond((int) $studio->tenant_id, $used[(int) $studio->tenant_id] ?? [], $plan);
                    if ($excess !== []) {
                        $found[(int) $studio->tenant_id] = $excess;
                    }
                }
            }, 's.id', 'id');

        return $found;
    }

    /**
     * @param  array<string, int>  $used
     * @return Excess
     */
    private function beyond(int $tenantId, array $used, object $plan): array
    {
        $excess = [];
        foreach (self::LIMITS as $kind => $column) {
            $limit = (int) ($plan->{$column} ?? 0);
            $amount = $used[$kind] ?? 0;
            if ($limit < 1 || $amount <= $limit) {
                continue;
            }
            $over = $amount - $limit;
            if ($kind === 'storage') {
                // The counter alone never decides: only files that are really there count, and only those can go.
                $files = StudioFiles::bytes($tenantId);
                $amount = min($amount, $files + (int) DB::table('company_documents')->where('tenant_id', $tenantId)->where('state', '<>', 'rejected')->sum('size_bytes'));
                $over = min($amount - $limit, $files);
            }
            if ($over > 0) {
                $excess[$kind] = ['used' => $amount, 'limit' => $limit, 'over' => $over];
            }
        }

        return $excess;
    }

    /**
     * Counted the way the plan counts it. Projects count only when they are in both the counter and the list.
     *
     * @param  list<int>  $tenants
     * @return array<int, array<string, int>>
     */
    private function used(array $tenants): array
    {
        $used = [];
        foreach (DB::table('entitlement_usage')->whereIn('tenant_id', $tenants)->whereIn('resource', ['projects', 'storage'])->get(['tenant_id', 'resource', 'used']) as $row) {
            $used[(int) $row->tenant_id][(string) $row->resource] = (int) $row->used;
        }
        $count = static fn (Builder $rows, string $what): Collection => $rows->whereIn('tenant_id', $tenants)->groupBy('tenant_id')->selectRaw('tenant_id, '.$what.' total')->pluck('total', 'tenant_id');
        $projects = $count(DB::table('projects'), 'COUNT(*)');
        foreach ($tenants as $tenant) {
            $used[(int) $tenant]['projects'] = min($used[(int) $tenant]['projects'] ?? 0, (int) ($projects[$tenant] ?? 0));
        }
        foreach ($count(DB::table('boq_templates')->where('kind', 'scope')->where('status', 'active'), 'COUNT(*)') as $tenant => $total) {
            $used[(int) $tenant]['boqs'] = (int) $total;
        }
        foreach ($count(DB::table('boq_quotations'), 'COUNT(DISTINCT template_id)') as $tenant => $total) {
            $used[(int) $tenant]['quotations'] = (int) $total;
        }

        return $used;
    }

    /** @param Excess $excess */
    public static function inWords(array $excess): string
    {
        $words = ['projects' => ['confirmed project', 'confirmed projects'], 'boqs' => ['BOQ', 'BOQs'], 'quotations' => ['quotation', 'quotations']];
        $parts = [];
        foreach (self::ordered($excess) as $kind => $row) {
            $parts[] = $kind === 'storage'
                ? StorageAllowance::label($row['used']).' of files (Free allows '.StorageAllowance::label($row['limit']).')'
                : number_format($row['used']).' '.$words[$kind][$row['used'] === 1 ? 0 : 1].' (Free allows '.number_format($row['limit']).')';
        }

        return self::sentence($parts);
    }

    /**
     * What goes when the date is reached.
     *
     * @param  Excess  $excess
     */
    public static function toDelete(array $excess): string
    {
        $words = [
            'projects' => ['the oldest project with its BOQ and quotations', 'the %s oldest projects with their BOQs and quotations'],
            'boqs' => ['the oldest BOQ with its quotations', 'the %s oldest BOQs with their quotations'],
            'quotations' => ['the oldest quotation', 'the %s oldest quotations'],
        ];
        $parts = [];
        foreach (self::ordered($excess) as $kind => $row) {
            $parts[] = $kind === 'storage' ? 'about '.StorageAllowance::label($row['over']).' of the oldest files'
                : sprintf($words[$kind][$row['over'] === 1 ? 0 : 1], number_format($row['over']));
        }

        return self::sentence($parts);
    }

    /** @param array<string, int> $deleted */
    public static function deletedInWords(array $deleted): string
    {
        $words = ['projects' => ['project', 'projects'], 'boqs' => ['BOQ', 'BOQs'], 'quotations' => ['quotation', 'quotations'], 'files' => ['file', 'files']];
        $parts = [];
        foreach ($words as $kind => [$one, $many]) {
            $total = (int) ($deleted[$kind] ?? 0);
            if ($total > 0) {
                $parts[] = number_format($total).' '.($total === 1 ? $one : $many).($kind === 'files' ? ' ('.StorageAllowance::label((int) ($deleted['bytes'] ?? 0)).')' : '');
            }
        }

        return self::sentence($parts);
    }

    /**
     * Projects first and files last, also when it comes back from the database, which keeps an order of its own.
     *
     * @param  Excess  $excess
     * @return Excess
     */
    private static function ordered(array $excess): array
    {
        return array_filter(array_replace(array_fill_keys(array_keys(self::LIMITS), null), $excess));
    }

    /** @param list<string> $parts */
    private static function sentence(array $parts): string
    {
        $last = array_pop($parts);

        return $last === null ? '' : ($parts === [] ? $last : implode(', ', $parts).' and '.$last);
    }
}
