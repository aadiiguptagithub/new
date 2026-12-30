{{-- Owner and Manager: the whole studio on one page. --}}
<x-kpi-cards aria-label="Totals">
    @include('workspace.dashboard.kpi-leads')
    @include('workspace.dashboard.kpi-visits')
    @if($boqs !== null)
        @include('workspace.dashboard.kpi-boqs')
    @endif
    @include('workspace.dashboard.kpi-wins')
</x-kpi-cards>

<section class="wd-alerts" aria-label="Needs attention now">
    @foreach(['unassigned' => $leadAlerts['unassigned'], 'untouched' => $leadAlerts['untouched'], 'overdue' => $leadAlerts['overdue'], 'report-due' => $visitAlerts['report_due'], 'report-done' => $visitAlerts['report_done']] as $alert => $count)
        <x-dashboard.alert :$alert :$count :$access :$query />
    @endforeach
</section>

<div class="wd-row wd-row-wide">
    @include('workspace.dashboard.leaderboard')
    @include('workspace.dashboard.visit-status')
</div>

<div class="wd-row wd-row-charts">
    @include('workspace.dashboard.trend')
    @include('workspace.dashboard.distribution')
    @includeWhen($performance !== null, 'workspace.dashboard.performance')
</div>

<div class="wd-row wd-row-trio">
    @include('workspace.dashboard.sources')
    @include('workspace.dashboard.callers')
    @include('workspace.dashboard.field-team')
</div>

<div class="wd-row wd-row-wide">
    @include('workspace.dashboard.recent')
    @include('workspace.dashboard.tasks')
</div>
