<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadWork;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Http\Controllers\Controller;
use App\Support\PerPage;
use App\Support\WorkScheduleClock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class CrmDashboardController extends Controller
{
    public function __invoke(Request $request, LeadDirectory $leads, LeadWork $work): View
    {
        Gate::authorize(Permission::EditLeads->value);
        $filter = $request->validate([
            'due' => ['nullable', 'in:today,overdue,upcoming,all'], 'scope' => ['nullable', 'in:all,mine'],
            'kind' => ['nullable', 'in:follow_up,site_visit'], 'page' => ['nullable', 'integer', 'between:1,10000'],
        ]);
        $due = $filter['due'] ?? 'today';
        $clock = WorkScheduleClock::current();
        $canViewAll = Gate::allows(Permission::ViewAllLeads->value);
        $memberId = (int) ($request->attributes->get('membership')->membership_id ?? 0);
        if (! $canViewAll) {
            $filter['scope'] = 'mine';
        }
        $tasks = $clock->active($work->listing())
            ->when(($filter['scope'] ?? null) === 'mine', fn ($rows) => $rows->where('task.assignee_id', $memberId))
            ->when($filter['kind'] ?? null, fn ($rows, $kind) => $rows->where('task.kind', $kind));
        match ($due) {
            'today' => $tasks->where('task.starts_at', '>=', $clock->today)->where('task.starts_at', '<', $clock->tomorrow),
            'overdue' => $tasks->where('task.starts_at', '<', $clock->today),
            'upcoming' => $tasks->where('task.starts_at', '>=', $clock->tomorrow),
            default => $tasks,
        };
        $recentQuery = $leads->list([])->reorder('lead.id', 'desc');
        if (! $canViewAll) {
            $recentQuery->where('lead.assignee_id', $memberId);
        }

        return view('workspace.leads.dashboard', ['panel' => Panel::Workspace, 'account' => $request->user(), 'totals' => $leads->dashboardTotals($canViewAll ? null : $memberId, ! $canViewAll),
            'tasks' => $tasks->orderBy('task.starts_at')->orderBy('task.id')->paginate(PerPage::resolve(20, $request))->withQueryString(),
            'filter' => $filter + ['due' => $due], 'recent' => $recentQuery->limit(8)->get(),
            'assignees' => $work->members()->orderBy('user.name')->limit(200)->get()]);
    }
}
