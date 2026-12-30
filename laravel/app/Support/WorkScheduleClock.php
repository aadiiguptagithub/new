<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class WorkScheduleClock
{
    public const TIMEZONE = 'Asia/Kolkata';

    private function __construct(
        public CarbonImmutable $now,
        public CarbonImmutable $today,
        public CarbonImmutable $tomorrow,
        public CarbonImmutable $dayAfterTomorrow,
    ) {}

    public static function current(): self
    {
        $now = CarbonImmutable::now(self::TIMEZONE);
        $today = $now->startOfDay();

        return new self($now->utc(), $today->utc(), $today->addDay()->utc(), $today->addDays(2)->utc());
    }

    public function active(Builder $query): Builder
    {
        return $query->where('task.state', 'open')
            ->where(fn (Builder $rows) => $rows->whereNull('task.snoozed_until')->orWhere('task.snoozed_until', '<=', $this->now));
    }

    /**
     * Work that needs attention today: open, not snoozed, due before tonight (India time), on a lead
     * that is not archived. The dashboard, sidebar badge, notifications and the Follow-ups page all
     * count from this one definition so their numbers agree.
     */
    public function dueByTonight(int $tenantId, ?int $onlyAssigneeId = null): Builder
    {
        return $this->active(DB::table('lead_tasks as task')
            ->join('leads as lead', fn ($join) => $join->on('lead.id', '=', 'task.lead_id')->on('lead.tenant_id', '=', 'task.tenant_id'))
            ->where('task.tenant_id', $tenantId)
            ->whereNull('lead.archived_at')
            ->where('task.starts_at', '<', $this->tomorrow)
            ->when($onlyAssigneeId !== null, fn (Builder $rows) => $rows->where('task.assignee_id', $onlyAssigneeId)));
    }
}
