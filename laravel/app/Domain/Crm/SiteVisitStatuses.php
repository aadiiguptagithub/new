<?php

namespace App\Domain\Crm;

use App\Domain\Entitlements\PlanConflict;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Studio-defined site visit statuses.
 *
 * A visit always has one of three fixed states (open, complete, cancelled) that the
 * schedule, reminders and reports rely on. A custom status is a studio's own name for
 * one of those states, so adding one never changes how a visit is counted.
 */
final class SiteVisitStatuses
{
    public const STATES = ['open' => 'Scheduled', 'complete' => 'Completed', 'cancelled' => 'Cancelled'];

    private const LIMIT = 50;

    public function __construct(private readonly TenantContext $context) {}

    public function query(): Builder
    {
        return DB::table('site_visit_statuses')->where('tenant_id', $this->context->id());
    }

    /** @return Collection<int, \stdClass> */
    public function all(): Collection
    {
        return $this->query()->orderBy('position')->orderBy('id')->get();
    }

    /** @return Collection<int, \stdClass> */
    public function withVisitCounts(): Collection
    {
        $tenantId = $this->context->id();

        return $this->query()
            ->select(['site_visit_statuses.*'])
            ->selectSub(
                DB::table('lead_tasks')->whereColumn('lead_tasks.visit_status_id', 'site_visit_statuses.id')
                    ->where('lead_tasks.tenant_id', $tenantId)->selectRaw('COUNT(*)'),
                'visits_count'
            )
            ->orderBy('position')->orderBy('id')->get();
    }

    public function create(string $name, string $countsAs): void
    {
        $name = trim($name);
        DB::transaction(function () use ($name, $countsAs): void {
            DB::table('tenants')->where('id', $this->context->id())->where('status', 'active')->lockForUpdate()->firstOrFail();
            $builtIn = array_map('mb_strtolower', self::STATES);
            if (in_array(mb_strtolower($name), $builtIn, true) || $this->query()->where('name', $name)->exists()) {
                throw new PlanConflict('That site visit status already exists.');
            }
            if ($this->query()->count() >= self::LIMIT) {
                throw new PlanConflict('This workspace has reached its site visit status limit.');
            }
            $this->query()->insert([
                'public_id' => (string) Str::ulid(), 'tenant_id' => $this->context->id(), 'name' => $name,
                'counts_as' => $countsAs, 'position' => (int) ($this->query()->max('position') ?? 0) + 10,
            ]);
        }, 3);
    }

    public function delete(string $publicId): void
    {
        DB::transaction(function () use ($publicId): void {
            $status = $this->query()->where('public_id', $publicId)->lockForUpdate()->firstOrFail();
            $inUse = DB::table('lead_tasks')->where('tenant_id', $this->context->id())->where('visit_status_id', $status->id)->exists();
            if ($inUse) {
                throw new PlanConflict('This status is used by existing site visits. Change those visits before removing it.');
            }
            $this->query()->where('id', $status->id)->delete();
        }, 3);
    }

    /**
     * Turns the value posted by a visit form into the fixed state plus the custom status, if any.
     *
     * @return array{state: string, visit_status_id: int|null}|null null when the value is not a known status
     */
    public function resolve(string $value): ?array
    {
        if (array_key_exists($value, self::STATES)) {
            return ['state' => $value, 'visit_status_id' => null];
        }
        if (! Str::isUlid($value)) {
            return null;
        }
        $status = $this->query()->where('public_id', $value)->first(['id', 'counts_as']);

        return $status === null ? null : ['state' => (string) $status->counts_as, 'visit_status_id' => (int) $status->id];
    }
}
