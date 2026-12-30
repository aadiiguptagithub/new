<?php

namespace App\Domain\Dashboard;

use App\Domain\Boq\BoqDesk;
use App\Domain\Boq\BoqQuotations;
use App\Domain\WhatsApp\WhatsAppModule;
use App\Support\WorkScheduleClock;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The rows behind a number of the dashboard. They are read only when somebody opens that number, and
 * only the first few of them; the full list has its own page.
 */
final class DashboardDetails
{
    private const ROWS = 10;

    private const PANEL_ROWS = 25;

    /** The dates the site visit panel offers besides the periods of the dashboard. */
    public const DATES = ['all' => 'All Dates', 'today' => 'Today'] + DashboardPeriod::OPTIONS;

    /** How the site visit panel sorts visits. Confirmed, done and reported count what the status card counts. */
    public const STATES = [
        'all' => 'All Statuses',
        'unconfirmed' => 'Not confirmed',
        'confirmed' => 'Confirmed',
        'on_way' => 'On the way',
        'on_site' => 'Reached / On site',
        'done' => 'Done',
        'reported' => 'Report submitted',
        'report_due' => 'Report pending',
    ];

    /** Stands for the visits nobody was sent on yet, where a member's id is expected. */
    public const NOBODY = 'none';

    public function __construct(private DashboardRecords $records, private DashboardNumbers $numbers, private DashboardLists $lists) {}

    /** The first leads of an alert, in the order of the Leads page, each with the moment the alert is about. */
    public function leads(DashboardScope $scope, string $alert): Collection
    {
        $tasks = fn (string $kind): Builder => DB::table('lead_tasks as due')->whereColumn('due.lead_id', 'lead.id')->whereColumn('due.tenant_id', 'lead.tenant_id')->where('due.kind', $kind);
        $leads = $this->numbers->alertLeads($scope, $alert)->addSelect(['lead.created_at', 'lead.intake']);
        match ($alert) {
            'overdue', 'today' => $leads->selectSub($tasks('follow_up')->where('due.state', 'open')->selectRaw('COALESCE(lead.callback_at, MIN(due.starts_at))'), 'moment'),
            'visit_scheduled' => $leads->selectSub($tasks('site_visit')->where('due.state', 'open')->selectRaw('MIN(due.starts_at)'), 'moment'),
            'boq_ready' => $leads->selectSub($tasks('site_visit')->where('due.visit_review_state', 'approved')->selectRaw('MAX(due.visit_reviewed_at)'), 'moment'),
            default => $leads->addSelect('lead.created_at as moment'),
        };

        return $this->withWhatsApp($leads->limit(self::ROWS)->get());
    }

    /** The first visits of an alert: the longest waiting first, sent reports the latest first. */
    public function visits(DashboardScope $scope, string $alert): Collection
    {
        [$condition, $bindings] = DashboardRecords::visitAlerts()[$alert];
        $visits = $this->records->visitLines($scope)->whereRaw($condition, $bindings)->addSelect(['lead.id as lead_id', 'lead.phone', 'lead.intake', 'lead.assignee_id as lead_assignee_id']);

        return $this->withWhatsApp(($alert === 'report_done' ? $visits->orderByDesc('task.visit_submitted_at') : $visits->orderBy('task.starts_at'))
            ->orderBy('task.id')->limit(self::ROWS)->get());
    }

    /** @return array{total: int, rows: Collection} the leads in a queue of the BOQ desk, the latest first */
    public function boqs(DashboardScope $scope, string $queue): array
    {
        $leads = BoqDesk::queue($this->lists->board($scope), $queue)->pluck('lead_id')->all();

        return ['total' => count($leads), 'rows' => $leads === [] ? collect() : $this->lists->desk($scope, $leads, self::ROWS)];
    }

    /**
     * What a member did in the period, the latest first: calls, follow-ups, site visits and BOQs, as
     * far as the person who looks may see them. $scope is narrowed to the member.
     *
     * @return array{total: int, rows: Collection}
     */
    public function activity(DashboardAccess $access, DashboardScope $scope, int $memberId): array
    {
        $period = $scope->period;
        $work = [];
        if ($access->team) {
            $work['call'] = $this->ofLead($period->limit($this->records->calls($scope), 'act.created_at'), 'act')
                ->addSelect(['act.created_at', 'act.created_at as moment', 'act.details', 'act.body'])->orderByDesc('act.created_at')->orderByDesc('act.id');
            $done = 'COALESCE(task.finished_at, task.starts_at)';
            $work['follow_up'] = $this->ofLead(DB::table('lead_tasks as task')->where('task.tenant_id', $this->records->tenantId())->where('task.kind', 'follow_up')
                ->where('task.state', '<>', 'cancelled')->where('task.assignee_id', $memberId)
                ->whereRaw("$done >= ? AND $done < ?", [$period->from->utc(), $period->until->utc()]), 'task')
                ->addSelect(['task.title', 'task.state', 'task.starts_at'])->selectRaw($done.' as moment')->orderByDesc('moment')->orderByDesc('task.id');
        }
        if ($access->seesAllVisits()) {
            $work['visit'] = $period->limit($this->records->visitLines($scope), 'task.starts_at')->addSelect('task.starts_at as moment')->orderByDesc('task.starts_at')->orderByDesc('task.id');
        }
        if ($access->boq && ($access->team || $access->desk)) {
            $quote = BoqQuotations::currentFirst(DB::table('boq_quotations as quote')->whereColumn('quote.template_id', 'work.id')->whereColumn('quote.tenant_id', 'work.tenant_id'), 'quote')->limit(1);
            $work['boq'] = $period->limit($this->records->boqs($scope), 'work.created_at')
                ->select(['lead.name as lead', 'lead.public_id as lead_public_id', 'lead.url_reference as lead_reference', 'work.name as boq', 'work.created_at as moment'])
                ->selectSub($quote->select('quote.status'), 'quotation')->orderByDesc('work.created_at')->orderByDesc('work.id');
        }
        $total = 0;
        $rows = collect();
        foreach ($work as $kind => $done) {
            $found = $done->selectRaw('COUNT(*) OVER () as total')->limit(self::ROWS)->get();
            $total += (int) ($found->first()->total ?? 0);
            $rows = $rows->merge($found->each(function (object $row) use ($kind): void {
                $row->kind = $kind;
            }));
        }

        return ['total' => $total, 'rows' => $rows->sortByDesc('moment')->take(self::ROWS)->values()];
    }

    /**
     * Site visits by date, visitor and state, the latest date first, with how many there are of each state.
     *
     * @param  DashboardScope  $scope  whose visits, whatever its period
     * @param  string|null  $visitor  a member's public id, NOBODY, or null for everybody
     * @param  key-of<self::DATES>  $dates
     * @param  key-of<self::STATES>  $state
     * @return array{counts: array<string, int>, rows: Collection}
     */
    public function panel(DashboardScope $scope, ?string $visitor, string $dates, string $state): array
    {
        $visits = $this->records->visitLines($scope)
            ->when($visitor === self::NOBODY, fn (Builder $open) => $open->whereNull('task.assignee_id'))
            ->when($visitor !== null && $visitor !== self::NOBODY, fn (Builder $theirs) => $theirs->where('visitor.public_id', $visitor));
        $clock = WorkScheduleClock::current();
        match ($dates) {
            'all' => null,
            'today' => $visits->where('task.starts_at', '>=', $clock->today)->where('task.starts_at', '<', $clock->tomorrow),
            default => DashboardPeriod::of($dates)->limit($visits, 'task.starts_at'),
        };
        $started = "task.state = 'open' AND task.visit_started_at IS NOT NULL";
        $states = [
            'all' => '1 = 1',
            'unconfirmed' => "task.state = 'open' AND NOT ".DashboardRecords::CONFIRMED,
            'confirmed' => DashboardRecords::CONFIRMED,
            'on_way' => $started.' AND NOT '.DashboardRecords::REACHED,
            'on_site' => $started.' AND '.DashboardRecords::REACHED,
            'done' => DashboardRecords::DONE,
            'reported' => DashboardRecords::REPORTED,
            'report_due' => 'NOT '.DashboardRecords::REPORTED.' AND (task.visit_started_at IS NOT NULL OR '.DashboardRecords::DONE.')',
        ];
        $counts = (clone $visits)->select([]);
        foreach ($states as $key => $condition) {
            $counts->selectRaw("COALESCE(SUM($condition), 0) as `$key`");
        }
        $points = collect(['checkin', 'reached', 'checkout'])->map(fn (string $step): string => "JSON_EXTRACT(task.visit_report, '$.{$step}_location') as {$step}_point");

        return [
            'counts' => array_map(intval(...), (array) $counts->firstOrFail()),
            'rows' => $visits->whereRaw($states[$state])->selectRaw($points->implode(', '))
                ->orderByDesc('task.starts_at')->orderByDesc('task.id')->limit(self::PANEL_ROWS)->get(),
        ];
    }

    /** Everybody who was sent on a visit of this studio, also those who have left. */
    public function visitors(DashboardScope $scope): Collection
    {
        return $this->records->visitLines($scope)->select(['visitor.public_id', 'person.name'])->whereNotNull('person.name')
            ->distinct()->orderBy('person.name')->orderBy('visitor.public_id')->get();
    }

    /** Adds the number a line opens in WhatsApp: the one the client gave for it, or else their phone. */
    private function withWhatsApp(Collection $rows): Collection
    {
        return $rows->each(function (object $row): void {
            $row->whatsapp = WhatsAppModule::ofLead($row->phone, json_decode((string) $row->intake, true)['whatsapp'] ?? null);
        });
    }

    /** Joins the lead a record is about, with what its line prints. */
    private function ofLead(Builder $rows, string $alias): Builder
    {
        return $rows->join('leads as lead', fn (JoinClause $join) => $join->on('lead.id', '=', $alias.'.lead_id')->on('lead.tenant_id', '=', $alias.'.tenant_id'))
            ->whereNull('lead.archived_at')->select(['lead.name as lead', 'lead.public_id as lead_public_id', 'lead.url_reference as lead_reference']);
    }
}
