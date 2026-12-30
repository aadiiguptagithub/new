<?php

namespace App\Domain\Dashboard;

use App\Domain\Boq\BoqDesk;
use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\BoqWorkspace;
use App\Domain\Boq\Models\BoqCatalogueItem;
use App\Domain\Crm\LeadDirectory;
use App\Support\WorkScheduleClock;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The short lists of the dashboard: newest enquiries, open tasks, next visits, reports and the BOQ desk. */
final class DashboardLists
{
    private const ROWS = 5;

    public function __construct(
        private DashboardRecords $records,
        private LeadDirectory $directory,
        private BoqWorkspace $boqs,
        private BoqDesk $desk,
    ) {}

    /** The newest enquiries, each with the BOQ and quotation that speak for it now when the member may see BOQs. */
    public function recent(DashboardScope $scope, bool $withBoqs): Collection
    {
        $leads = $this->directory->list([])->addSelect(['lead.id', 'lead.intake'])
            ->when($scope->leads !== null, fn (Builder $mine) => $mine->where('lead.assignee_id', $scope->leads))
            ->reorder('lead.id', 'desc')->limit(self::ROWS)->get();
        $quotes = collect();
        if ($withBoqs && $leads->isNotEmpty()) {
            // The first row of a lead is the quotation that speaks for it: the final one before a refused newer version.
            $quotes = BoqQuotations::currentFirst(DB::table('boq_templates as boq')
                ->leftJoin('boq_quotations as quote', fn (JoinClause $join) => $join->on('quote.template_id', '=', 'boq.id')->on('quote.tenant_id', '=', 'boq.tenant_id'))
                ->where('boq.tenant_id', $this->records->tenantId())->whereIn('boq.lead_id', $leads->pluck('id')), 'quote')->orderByDesc('boq.id')
                ->get(['boq.lead_id', 'boq.name as boq', 'quote.edition', 'quote.status', 'quote.grand_total_minor as amount'])->unique('lead_id')->keyBy('lead_id');
        }

        return $leads->each(function (object $lead) use ($quotes): void {
            $said = is_string($lead->intake) ? json_decode($lead->intake, true) : null;
            $type = is_array($said) ? ($said['service'] ?? $said['property_type'] ?? null) : null;
            $lead->type = is_string($type) && $type !== '' ? $type : 'Residential';
            $lead->quote = $quotes->get($lead->id);
        });
    }

    /** Open tasks that are not snoozed, the most pressing first. */
    public function tasks(DashboardScope $scope): Collection
    {
        return $this->schedule($scope->leads)->orderBy('task.starts_at')->orderBy('task.id')->limit(self::ROWS)
            ->get(['task.public_id', 'task.title', 'task.kind', 'task.starts_at', 'lead.name as lead', 'lead.public_id as lead_public_id', 'lead.url_reference as lead_reference']);
    }

    /** Visits that have not started, the next one first. Overdue ones lead the list until somebody acts on them. */
    public function nextVisits(DashboardScope $scope): Collection
    {
        return $this->records->visitLines($scope)->where('task.state', 'open')->whereNull('task.visit_started_at')
            ->orderBy('task.starts_at')->orderBy('task.id')->limit(self::ROWS)->get();
    }

    /** Reports sent by visitors: those waiting for a review first, then the latest. */
    public function reports(DashboardScope $scope): Collection
    {
        return $this->records->visitLines($scope)->whereNotNull('task.visit_submitted_at')
            ->orderByRaw("task.visit_review_state = 'pending' DESC")->orderByDesc('task.visit_submitted_at')->limit(self::ROWS)->get();
    }

    /** Leads on the BOQ desk that are not a project yet, as BoqDesk::board() describes them. */
    public function board(DashboardScope $scope): Collection
    {
        $board = $this->desk->board($this->boqs->transferredLeads());

        return $scope->boqs === null ? $board : $board->where('maker_id', $scope->boqs)->values();
    }

    /**
     * The latest leads on the BOQ desk, with what BoqDesk::stage() reads.
     *
     * @param  list<int>|null  $leadIds  only these
     */
    public function desk(DashboardScope $scope, ?array $leadIds = null, int $rows = self::ROWS): Collection
    {
        return $this->desk->describe($this->boqs->transferredLeads()->select(['leads.public_id', 'leads.url_reference', 'leads.name', 'leads.boq_transferred_at']))
            ->selectSub($this->desk->boqCount(), 'boq_count')
            ->when($scope->boqs !== null, fn (Builder $leads) => $leads->where('given.maker_id', $scope->boqs))
            ->when($leadIds !== null, fn (Builder $leads) => $leads->whereIn('leads.id', $leadIds))
            ->latest('leads.boq_transferred_at')->orderByDesc('leads.id')->limit($rows)->get();
    }

    /**
     * The first things a new studio sets up, with what is done already.
     *
     * @return list<array{label: string, done: bool, route: string}>
     */
    public function firstSteps(DashboardAccess $access): array
    {
        $has = fn (string $table): Builder => DB::table($table)->where('tenant_id', $this->records->tenantId())->selectRaw('1')->limit(1);
        $steps = [];
        if ($access->leads) {
            $steps['leads'] = ['Add your first interior enquiry lead', $has('leads'), 'workspace.leads.index'];
        }
        if ($access->boq) {
            $steps['rates'] = ['Verify studio finishes & unit pricing in Rate Catalogue', $has('boq_catalogue_items')->where('status', '<>', BoqCatalogueItem::ONE_OFF), 'workspace.catalogue.index'];
            $steps['quotation'] = ['Build room-wise BOQ & convert to Quotation V1', $has('boq_quotations'), 'workspace.boq.builder'];
        }
        if ($access->company) {
            $steps['forms'] = ['Customize website popup design in Lead Forms', $has('lead_forms')->whereNull('archived_at'), 'workspace.lead-forms.index'];
        }
        if ($steps === []) {
            return [];
        }
        $found = DB::query();
        foreach ($steps as $key => [, $exists]) {
            $found->selectSub($exists, $key);
        }
        $done = $found->firstOrFail();

        return array_map(static fn (string $key, array $step): array => ['label' => $step[0], 'done' => $done->{$key} !== null, 'route' => $step[2]],
            array_keys($steps), $steps);
    }

    /** Open tasks due before tonight; the sidebar badge shows the same number. */
    public function dueCount(?int $memberId): int
    {
        return WorkScheduleClock::current()->dueByTonight($this->records->tenantId(), $memberId)->count();
    }

    private function schedule(?int $memberId): Builder
    {
        return WorkScheduleClock::current()->active(DB::table('lead_tasks as task')
            ->join('leads as lead', fn (JoinClause $join) => $join->on('lead.id', '=', 'task.lead_id')->on('lead.tenant_id', '=', 'task.tenant_id'))
            ->where('task.tenant_id', $this->records->tenantId())->whereNull('lead.archived_at')
            ->when($memberId !== null, fn (Builder $mine) => $mine->where('task.assignee_id', $memberId)));
    }
}
