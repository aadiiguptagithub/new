{{-- Whoever handles leads. A salesperson sees their own, the Owner and the Manager the whole calling team. --}}
<x-kpi-cards aria-label="Totals">
    @include('workspace.dashboard.kpi-leads')
    <x-kpi-card label="Calls Made" :value="$calls['made']" :note="$calls['leads'].' '.Str::plural('lead', $calls['leads']).' called'"
        :href="route('workspace.worked-leads.index', array_filter(['rep' => $picked?->public_id]))" />
    <x-kpi-card label="Site Visits" :value="$visits['scheduled']" :note="$visits['done'].' done · '.$visits['approved'].' '.Str::plural('report', $visits['approved']).' approved'"
        :href="route('workspace.leads.index', array_filter(['view' => 'visit_scheduled', 'assignee' => $picked?->public_id]))" />
    @include('workspace.dashboard.kpi-wins')
</x-kpi-cards>

<section class="wd-alerts" aria-label="Needs attention now">
    @foreach(($access->team ? ['unassigned' => 'unassigned'] : ['visits-booked' => 'visit_scheduled']) + ['untouched' => 'untouched', 'overdue' => 'overdue', 'due-today' => 'today', 'boq-ready' => 'boq_ready'] as $alert => $key)
        <x-dashboard.alert :$alert :count="$leadAlerts[$key]" :$access :$query />
    @endforeach
</section>

<div class="wd-row wd-row-half">
    @includeWhen($callers !== null, 'workspace.dashboard.callers')
    @includeWhen($callers === null, 'workspace.dashboard.progress')
    @include('workspace.dashboard.trend')
</div>

<div class="wd-row wd-row-wide">
    @include('workspace.dashboard.recent')
    @include('workspace.dashboard.tasks')
</div>

@include('workspace.dashboard.sources')
