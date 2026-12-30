<?php

namespace App\Domain\Dashboard;

use App\Domain\Boq\BoqLeadScope;
use App\Domain\Crm\SiteVisitWorkflow;
use App\Domain\Tenancy\TenantContext;
use App\Support\WorkScheduleClock;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * The rows the dashboard counts, always joined to their lead as "lead". Archived leads and cancelled
 * visits are never counted, so every card and every table of the page speaks of the same records.
 */
final class DashboardRecords
{
    /** The client said yes, or the visit went ahead without asking. */
    public const CONFIRMED = "(task.visit_started_at IS NOT NULL OR task.state = 'complete' OR COALESCE(JSON_UNQUOTE(JSON_EXTRACT(task.visit_report, '$.confirmation.status')), '') = 'confirmed')";

    /** The visitor marked "Reached Site". */
    public const REACHED = "(JSON_EXTRACT(task.visit_report, '$.reached_location') IS NOT NULL)";

    /** The visitor reached the site, or the visit was closed. */
    public const DONE = "(task.state = 'complete' OR ".self::REACHED.')';

    /** The visitor sent the report. */
    public const REPORTED = '(task.visit_submitted_at IS NOT NULL)';

    public function __construct(private TenantContext $context, private BoqLeadScope $boqLeads) {}

    public function tenantId(): int
    {
        return $this->context->id();
    }

    public function leads(DashboardScope $scope): Builder
    {
        return DB::table('leads as lead')->where('lead.tenant_id', $this->context->id())->whereNull('lead.archived_at')
            ->when($scope->leads !== null, fn (Builder $leads) => $leads->where('lead.assignee_id', $scope->leads));
    }

    public function calls(DashboardScope $scope): Builder
    {
        return DB::table('lead_activity as act')->where('act.tenant_id', $this->context->id())->where('act.kind', 'lead.call')
            ->when($scope->caller !== null, fn (Builder $calls) => $calls->where('act.user_id', $scope->caller));
    }

    public function visits(DashboardScope $scope): Builder
    {
        return $this->ofLead(DB::table('lead_tasks as task')->where('task.kind', 'site_visit')->where('task.state', '<>', 'cancelled'), 'task')
            ->when($scope->visits !== null, fn (Builder $visits) => $this->tiedTo($visits, $scope->visits, $scope->visitsBy, 'task.assignee_id'));
    }

    /** visits() with what a line about a visit prints; SiteVisitBadges::step() reads how far it is from it. */
    public function visitLines(DashboardScope $scope): Builder
    {
        return $this->visits($scope)
            ->leftJoin('memberships as visitor', fn (JoinClause $join) => $join->on('visitor.id', '=', 'task.assignee_id')->on('visitor.tenant_id', '=', 'task.tenant_id'))
            ->leftJoin('users as person', 'person.id', '=', 'visitor.user_id')
            ->select(['task.public_id', 'task.assignee_id', 'task.starts_at', 'task.location', 'task.state', 'task.visit_started_at', 'task.visit_submitted_at', 'task.visit_review_state',
                'lead.name as lead', 'lead.public_id as lead_public_id', 'lead.url_reference as lead_reference', 'person.name as visitor'])
            ->selectRaw(self::CONFIRMED.' as confirmed, '.self::REACHED.' as reached');
    }

    /**
     * What waits in the site visits section now, as its own pages sort it: for each alert the condition
     * on a row of visits() and its bindings.
     *
     * @return array<string, array{string, list<mixed>}>
     */
    public static function visitAlerts(): array
    {
        $clock = WorkScheduleClock::current();
        $late = $clock->now->subMinutes(SiteVisitWorkflow::OVERDUE_GRACE_MINUTES);
        $waiting = "task.state = 'open' AND task.visit_started_at IS NULL";

        return [
            'today' => [$waiting.' AND task.starts_at >= ? AND task.starts_at < ?', [$late, $clock->tomorrow]],
            'upcoming' => [$waiting.' AND task.starts_at >= ?', [$clock->tomorrow]],
            'overdue' => [$waiting.' AND task.starts_at < ?', [$late]],
            'unassigned' => [$waiting.' AND task.assignee_id IS NULL', []],
            'report_due' => ["task.state = 'open' AND task.visit_started_at IS NOT NULL AND task.visit_submitted_at IS NULL", []],
            'report_done' => ['task.visit_submitted_at >= ?', [$clock->today]],
            'review' => ["task.visit_submitted_at IS NOT NULL AND task.visit_review_state = 'pending'", []],
        ];
    }

    /** BOQs built for a lead. */
    public function boqs(DashboardScope $scope): Builder
    {
        return $this->commercial(DB::table('boq_templates as work')->where('work.kind', 'scope')->where('work.status', '<>', 'archived'), $scope);
    }

    /** Leads turned into a client and a project, with the final quotation they were won on. */
    public function wins(DashboardScope $scope): Builder
    {
        return $this->commercial(DB::table('lead_conversions as work')->join('boq_quotations as quote', fn (JoinClause $join) => $join
            ->on('quote.id', '=', 'work.quotation_id')->on('quote.tenant_id', '=', 'work.tenant_id')), $scope);
    }

    /** Quotations of a BOQ that are not replaced or refused. */
    public function quotations(DashboardScope $scope): Builder
    {
        return $this->commercial(DB::table('boq_quotations as work')->whereIn('work.status', ['draft', 'send_queued', 'sent', 'accepted']), $scope);
    }

    /**
     * A member's share of the work, one line per member. Everybody who worked on a lead is credited
     * with it once: who holds it, who visited it and who builds its BOQ.
     *
     * @param  Builder  $work  boqs() or wins()
     * @return array<int, object{pieces: int, amount: int}>
     */
    public function shares(Builder $work, string $amount = '0'): array
    {
        $rows = $work->select(['work.id as piece'])->selectRaw($amount.' as amount');
        $owners = (clone $rows)->whereNotNull('lead.assignee_id')->addSelect('lead.assignee_id as member_id');
        $visitors = (clone $rows)->join('lead_tasks as trip', fn (JoinClause $join) => $join->on('trip.lead_id', '=', 'lead.id')->on('trip.tenant_id', '=', 'lead.tenant_id'))
            ->where('trip.kind', 'site_visit')->where('trip.state', '<>', 'cancelled')->whereNotNull('trip.assignee_id')->addSelect('trip.assignee_id as member_id');
        $makers = (clone $rows)->join('lead_boq_assignments as given', fn (JoinClause $join) => $join->on('given.lead_id', '=', 'lead.id')->on('given.tenant_id', '=', 'lead.tenant_id'))
            ->whereNotNull('given.maker_id')->addSelect('given.maker_id as member_id');

        return DB::query()->fromSub($owners->union($visitors)->union($makers), 'share')->groupBy('member_id')
            ->selectRaw('member_id, COUNT(*) as pieces, COALESCE(SUM(amount), 0) as amount')->get()
            ->mapWithKeys(fn (object $row): array => [(int) $row->member_id => (object) ['pieces' => (int) $row->pieces, 'amount' => (int) $row->amount]])->all();
    }

    private function commercial(Builder $rows, DashboardScope $scope): Builder
    {
        return $this->boqLeads->limit($this->ofLead($rows, 'work'), 'lead.id')
            ->when($scope->boqs !== null, fn (Builder $mine) => $this->tiedTo($mine, $scope->boqs, $scope->boqsBy));
    }

    private function ofLead(Builder $rows, string $alias): Builder
    {
        return $rows->join('leads as lead', fn (JoinClause $join) => $join->on('lead.id', '=', $alias.'.lead_id')->on('lead.tenant_id', '=', $alias.'.tenant_id'))
            ->where($alias.'.tenant_id', $this->context->id())->whereNull('lead.archived_at');
    }

    /**
     * Keep the rows whose lead is tied to the member in one of these ways.
     *
     * @param  list<string>  $ways
     * @param  string|null  $visitor  the visitor column, when the rows themselves are visits
     */
    private function tiedTo(Builder $rows, int $member, array $ways, ?string $visitor = null): Builder
    {
        return $rows->where(function (Builder $any) use ($member, $ways, $visitor): void {
            if (in_array('owner', $ways, true)) {
                $any->orWhere('lead.assignee_id', $member);
            }
            if (in_array('visitor', $ways, true)) {
                $visitor !== null
                    ? $any->orWhere($visitor, $member)
                    : $any->orWhereExists(fn (Builder $trip) => $trip->from('lead_tasks as trip')->whereColumn('trip.lead_id', 'lead.id')->whereColumn('trip.tenant_id', 'lead.tenant_id')
                        ->where('trip.kind', 'site_visit')->where('trip.state', '<>', 'cancelled')->where('trip.assignee_id', $member));
            }
            if (in_array('maker', $ways, true)) {
                $any->orWhereExists(fn (Builder $given) => $given->from('lead_boq_assignments as given')->whereColumn('given.lead_id', 'lead.id')->whereColumn('given.tenant_id', 'lead.tenant_id')
                    ->where('given.maker_id', $member));
            }
        });
    }
}
