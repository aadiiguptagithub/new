<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Crm\SiteVisitWorkflow;
use App\Domain\Crm\TeamClients;
use App\Domain\Dashboard\DashboardDetails;
use App\Domain\Dashboard\DashboardNumbers;
use App\Domain\Dashboard\DashboardPage;
use App\Domain\Dashboard\DashboardTeam;
use App\Http\Controllers\Controller;
use App\Http\Requests\Workspace\DashboardRequest;
use App\Support\DashboardAlert;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** The popups of the dashboard: the first rows behind a card or a table line, loaded on the click. */
class DashboardDetailController extends Controller
{
    public function __construct(private DashboardDetails $details, private DashboardTeam $team, private SiteVisitWorkflow $visits) {}

    /** What waits behind one of the alert cards. */
    public function alert(DashboardRequest $request, DashboardNumbers $numbers, string $alert): View
    {
        $page = $this->page($request);
        $alert = DashboardAlert::named($alert);
        abort_if($alert === null || ! $alert->visibleTo($page->access), 404);
        $scope = $alert->key === 'review' && $alert->rows === 'visits' ? $page->access->reports($page->scope) : $page->scope;
        $found = match ($alert->rows) {
            'leads' => ['total' => $numbers->leadAlerts($scope, [$alert->key])[$alert->key], 'rows' => $this->details->leads($scope, $alert->key)],
            'visits' => ['total' => $numbers->visitAlerts($scope)[$alert->key], 'rows' => $this->details->visits($scope, $alert->key)],
            default => $this->details->boqs($scope, $alert->key),
        };

        return view('workspace.dashboard.popup.alert', $found + ['access' => $page->access, 'alert' => $alert,
            'callLeads' => $alert->rows === 'visits' ? app(TeamClients::class)->among($request->attributes->get('membership'), $found['rows']->pluck('lead_id')->filter()->map(intval(...))->unique()->values()->all()) : [],
            'link' => $alert->page($page->access, $page->query())]);
    }

    /** What a co-worker did in the period. */
    public function member(DashboardRequest $request, string $member): View
    {
        $page = $this->page($request);
        abort_unless($page->access->seesTeam($page->view), 404);
        $person = $this->team->member($member) ?? abort(404);

        return view('workspace.dashboard.popup.member', $this->details->activity($page->access, $page->access->scope($page->view, $page->period, $person), $person->id)
            + ['access' => $page->access, 'period' => $page->period, 'member' => $person]);
    }

    /** The site visits of the team, by date, visitor and status. */
    public function siteVisits(DashboardRequest $request): View
    {
        $page = $this->page($request);
        abort_unless($page->access->seesAllVisits(), 404);
        $choice = $request->validate([
            'visitor' => ['nullable', 'regex:/\A(?:'.DashboardDetails::NOBODY.'|[0-9a-hjkmnp-tv-z]{26})\z/i'],
            'dates' => ['nullable', Rule::in(array_keys(DashboardDetails::DATES))],
            'state' => ['nullable', Rule::in(array_keys(DashboardDetails::STATES))],
        ]);
        $visitor = $choice['visitor'] ?? null;
        $dates = $choice['dates'] ?? $page->period->key;
        $state = $choice['state'] ?? 'all';

        return view('workspace.dashboard.popup.site-visits', $this->details->panel($page->scope, $visitor, $dates, $state) + [
            'access' => $page->access,
            'query' => $page->query(),
            'visitor' => $visitor,
            'dates' => $dates,
            'state' => $state,
            'visitors' => $this->details->visitors($page->scope),
        ]);
    }

    private function page(DashboardRequest $request): DashboardPage
    {
        $page = $request->page($this->visits, $this->team);
        abort_if($page->view === null, 404);

        return $page;
    }
}
