<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Crm\SiteVisitWorkflow;
use App\Domain\Dashboard\DashboardAccess;
use App\Domain\Dashboard\DashboardCharts;
use App\Domain\Dashboard\DashboardLists;
use App\Domain\Dashboard\DashboardNumbers;
use App\Domain\Dashboard\DashboardScope;
use App\Domain\Dashboard\DashboardTeam;
use App\Domain\Identity\Panel;
use App\Http\Controllers\Controller;
use App\Http\Requests\Workspace\DashboardRequest;
use App\Support\DisplayTime;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * The workspace home page. Every role opens the view of its own work: Admin for whoever sees the whole
 * team, Calling for whoever handles leads, Site & Design for site visits and BOQs.
 */
class DashboardController extends Controller
{
    public function __construct(
        private DashboardNumbers $numbers,
        private DashboardTeam $team,
        private DashboardCharts $charts,
        private DashboardLists $lists,
    ) {}

    public function __invoke(DashboardRequest $request, SiteVisitWorkflow $visits): View
    {
        $page = $request->page($visits, $this->team);
        $access = $page->access;
        $data = match ($page->view) {
            'admin' => $this->admin($access, $page->scope, $page->members),
            'calling' => $this->calling($access, $page->scope),
            'site' => $this->site($access, $page->scope),
            default => [],
        };
        if ($access->leads) {
            // The sidebar badge shows this same number, so it does not have to count again.
            $request->attributes->set('workspace_due_tasks_count', $this->lists->dueCount($access->team ? null : $access->memberId));
        }

        return view('workspace.dashboard', $data + [
            'panel' => Panel::Workspace,
            'account' => $request->user(),
            'access' => $access,
            'views' => $page->views,
            'view' => $page->view,
            'period' => $page->period,
            'choices' => $page->choices,
            'picked' => $page->picked,
            'query' => $page->query(),
            'greeting' => $this->greeting((string) $request->user()->name),
        ]);
    }

    /** @return array<string, mixed> */
    private function admin(DashboardAccess $access, DashboardScope $scope, Collection $members): array
    {
        $enquiries = $this->team->enquiries($scope);

        return [
            'leads' => $this->numbers->leads($scope),
            'visits' => $this->numbers->visits($scope),
            'boqs' => $access->boq ? $this->numbers->boqs($scope) : null,
            'wins' => $this->numbers->wins($scope),
            'leadAlerts' => $this->numbers->leadAlerts($scope, ['unassigned', 'untouched', 'overdue']),
            'visitAlerts' => $this->numbers->visitAlerts($scope),
            'leaderboard' => $this->team->leaderboard($scope, $members),
            'visitors' => $this->team->visitors($scope),
            'trend' => $this->charts->trend($scope),
            'distribution' => $this->charts->distribution($scope),
            'performance' => $access->boq ? $this->charts->performance($scope) : null,
            'sources' => $this->team->sources($enquiries),
            'callers' => $this->team->callers($enquiries),
        ] + $this->leadLists($access, $scope);
    }

    /** @return array<string, mixed> */
    private function calling(DashboardAccess $access, DashboardScope $scope): array
    {
        $enquiries = $this->team->enquiries($scope);

        return [
            'leads' => $this->numbers->leads($scope),
            'calls' => $this->numbers->calls($scope),
            'visits' => $this->numbers->visits($scope),
            'wins' => $this->numbers->wins($scope),
            'leadAlerts' => $this->numbers->leadAlerts($scope, [$access->team ? 'unassigned' : 'visit_scheduled', 'untouched', 'overdue', 'today', 'boq_ready']),
            'trend' => $this->charts->trend($scope),
            'sources' => $this->team->sources($enquiries),
            'callers' => $access->team ? $this->team->callers($enquiries) : null,
            'progress' => DashboardTeam::sums($enquiries),
        ] + $this->leadLists($access, $scope);
    }

    /** @return array<string, mixed> */
    private function site(DashboardAccess $access, DashboardScope $scope): array
    {
        $data = ['visits' => null, 'boqs' => null];
        if ($access->visits || $access->team) {
            $reviewed = $access->reports($scope);
            $alerts = $this->numbers->visitAlerts($scope);
            $data = [
                'visits' => $this->numbers->visits($scope),
                'visitAlerts' => $reviewed === $scope ? $alerts : ['review' => $this->numbers->visitAlerts($reviewed)['review']] + $alerts,
                'visitors' => $access->seesAllVisits() ? $this->team->visitors($scope) : null,
                'nextVisits' => $this->lists->nextVisits($scope),
                'reports' => $this->lists->reports($reviewed),
            ] + $data;
        }
        if ($access->boq) {
            $board = $this->lists->board($scope);
            $data = [
                'boqs' => $this->numbers->boqs($scope),
                'wins' => $this->numbers->wins($scope),
                'board' => $board,
                'deskLeads' => $this->lists->desk($scope),
                'performance' => $this->charts->performance($scope),
                'steps' => $access->leads ? [] : $this->lists->firstSteps($access),
            ] + $data;
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function leadLists(DashboardAccess $access, DashboardScope $scope): array
    {
        $tasks = $this->lists->tasks($scope);

        return [
            'recent' => $this->lists->recent($scope, $access->boq),
            'tasks' => $tasks,
            'due' => $tasks->isEmpty() ? 0 : $this->lists->dueCount($scope->leads),
            'steps' => $tasks->isEmpty() ? $this->lists->firstSteps($access) : [],
        ];
    }

    private function greeting(string $name): string
    {
        $hour = DisplayTime::now()->hour;
        $first = strtok(trim($name), ' ') ?: 'Welcome';

        return 'Good '.($hour < 12 ? 'morning' : ($hour < 17 ? 'afternoon' : 'evening')).', '.$first;
    }
}
