<?php

namespace App\Domain\Dashboard;

use App\Domain\Boq\BoqQuotations;
use App\Domain\Crm\LeadDirectory;
use App\Support\ListPage;
use App\Support\WorkScheduleClock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** The figures on the cards of the dashboard: totals of the period, and what needs attention right now. */
final class DashboardNumbers
{
    /**
     * The lists on the Leads page behind the lead alerts. An alert counts exactly the list it opens.
     */
    public const LEAD_ALERTS = [
        'unassigned' => ['view' => 'unassigned'],
        'untouched' => ['calls' => 'late'],
        'overdue' => ['view' => 'overdue'],
        'today' => ['follow_up' => 'today'],
        'visit_scheduled' => ['view' => 'visit_scheduled'],
        'boq_ready' => ['view' => 'active', 'visit_state' => 'approved', 'boq_state' => 'off'],
    ];

    public function __construct(private DashboardRecords $records, private LeadDirectory $directory) {}

    /** @return array{received: int, total: int, open: int} */
    public function leads(DashboardScope $scope): array
    {
        $closed = implode(',', $this->directory->statusIds('closed')) ?: '0';
        $row = $this->records->leads($scope)
            ->selectRaw("COUNT(*) as total, COALESCE(SUM(lead.status_id NOT IN ($closed)), 0) as open_count, COALESCE(SUM(lead.created_at >= ? AND lead.created_at < ?), 0) as received",
                [$scope->period->from->utc(), $scope->period->until->utc()])->firstOrFail();

        return ['received' => (int) $row->received, 'total' => (int) $row->total, 'open' => (int) $row->open_count];
    }

    /** @return array{made: int, leads: int} */
    public function calls(DashboardScope $scope): array
    {
        $row = $scope->period->limit($this->records->calls($scope), 'act.created_at')
            ->selectRaw('COUNT(*) as made, COUNT(DISTINCT act.lead_id) as leads')->firstOrFail();

        return ['made' => (int) $row->made, 'leads' => (int) $row->leads];
    }

    /** @return array{scheduled: int, confirmed: int, due: int, done: int, reported: int, approved: int, follow_up: int} */
    public function visits(DashboardScope $scope): array
    {
        $row = $scope->period->limit($this->records->visits($scope), 'task.starts_at')->selectRaw('
            COUNT(*) as scheduled,
            COALESCE(SUM('.DashboardRecords::CONFIRMED."), 0) as confirmed,
            COALESCE(SUM(task.state = 'open' AND task.visit_started_at IS NULL AND task.starts_at < ?), 0) as due,
            COALESCE(SUM(".DashboardRecords::DONE.'), 0) as done,
            COALESCE(SUM('.DashboardRecords::REPORTED."), 0) as reported,
            COALESCE(SUM(task.visit_review_state = 'approved'), 0) as approved,
            COALESCE(SUM(task.visit_review_state = 'needs_follow_up'), 0) as follow_up
        ", [WorkScheduleClock::current()->tomorrow])->firstOrFail();

        return array_map(intval(...), (array) $row);
    }

    /** @return array{total: int, draft: int, sent: int, final: int} BOQs made in the period, by where their quotation stands */
    public function boqs(DashboardScope $scope): array
    {
        $quote = fn (): Builder => BoqQuotations::currentFirst(DB::table('boq_quotations as quote')
            ->whereColumn('quote.template_id', 'work.id')->whereColumn('quote.tenant_id', 'work.tenant_id'), 'quote')->limit(1);
        $made = $scope->period->limit($this->records->boqs($scope), 'work.created_at')->select('work.id')->selectSub($quote()->select('quote.status'), 'quotation');
        $row = DB::query()->fromSub($made, 'made')->selectRaw("
            COUNT(*) as total,
            COALESCE(SUM(quotation IS NULL OR quotation = 'draft'), 0) as draft,
            COALESCE(SUM(quotation IN ('send_queued', 'sent')), 0) as sent,
            COALESCE(SUM(quotation = 'accepted'), 0) as final
        ")->firstOrFail();

        return ['total' => (int) $row->total, 'draft' => (int) $row->draft, 'sent' => (int) $row->sent, 'final' => (int) $row->final];
    }

    /** @return array{projects: int, clients: int, amount: int} leads won in the period, and what their final quotations add up to */
    public function wins(DashboardScope $scope): array
    {
        $row = $scope->period->limit($this->records->wins($scope), 'work.created_at')
            ->selectRaw('COUNT(*) as projects, COUNT(DISTINCT work.client_id) as clients, COALESCE(SUM(quote.grand_total_minor), 0) as amount')->firstOrFail();

        return ['projects' => (int) $row->projects, 'clients' => (int) $row->clients, 'amount' => (int) $row->amount];
    }

    /**
     * How many leads each alert's list holds now. Leads nobody holds belong to no member, so that
     * alert counts the whole studio.
     *
     * @param  list<key-of<self::LEAD_ALERTS>>  $alerts
     * @return array<string, int>
     */
    public function leadAlerts(DashboardScope $scope, array $alerts): array
    {
        $counts = DB::query();
        foreach ($alerts as $alert) {
            $counts->selectSub(ListPage::light($this->alertLeads($scope, $alert)->reorder())->select([])->selectRaw('COUNT(*)'), $alert);
        }

        return array_map(intval(...), (array) $counts->firstOrFail());
    }

    /** @param  key-of<self::LEAD_ALERTS>  $alert */
    public function alertLeads(DashboardScope $scope, string $alert): Builder
    {
        return $this->directory->list(self::LEAD_ALERTS[$alert])
            ->when($alert !== 'unassigned' && $scope->leads !== null, fn (Builder $leads) => $leads->where('lead.assignee_id', $scope->leads));
    }

    /** @return array<string, int> how many visits each of DashboardRecords::visitAlerts() holds now */
    public function visitAlerts(DashboardScope $scope): array
    {
        $visits = $this->records->visits($scope);
        foreach (DashboardRecords::visitAlerts() as $alert => [$condition, $bindings]) {
            $visits->selectRaw("COALESCE(SUM($condition), 0) as $alert", $bindings);
        }

        return array_map(intval(...), (array) $visits->firstOrFail());
    }
}
