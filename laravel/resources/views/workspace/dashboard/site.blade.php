@use('App\Domain\Boq\BoqDesk')
@use('App\Support\DashboardAlert')
@use('App\Support\DisplayTime')
{{-- Site visits for whoever goes on them or assigns them, BOQs for whoever builds or reads them. The Owner has both. --}}
<x-kpi-cards aria-label="Totals">
    @if($visits !== null)
        @include('workspace.dashboard.kpi-visits')
        @if($boqs === null)
            <x-kpi-card icon="check" label="Visits Done" :value="$visits['done']" :note="'of '.$visits['scheduled'].' scheduled'" />
            <x-kpi-card icon="send" label="Reports Sent" :value="$visits['reported']" :note="max(0, $visits['done'] - $visits['reported']).' visits without a report'" :href="route('workspace.site-visits.completed')" />
            <x-kpi-card icon="clipboard" label="Reports Approved" :value="$visits['approved']" :note="$visits['follow_up'].' need a follow-up visit'" />
        @else
            <x-kpi-card icon="send" label="Reports Sent" :value="$visits['reported']" :note="$visits['approved'].' approved · '.$visits['follow_up'].' need follow-up'" :href="$access->visits ? route('workspace.site-visits.completed') : null" />
        @endif
    @endif
    @if($boqs !== null)
        @include('workspace.dashboard.kpi-boqs')
        @if($visits === null)
            <x-kpi-card label="Quotations Sent" :value="$boqs['sent']" :note="$boqs['final'].' final · '.$boqs['draft'].' still in draft'" :href="route('workspace.quotations.index', ['status' => 'sent'])" />
            <x-kpi-card label="Quoted Value" :value="'₹'.DisplayTime::formatInr($performance['amount'] / 100)" :note="$performance['note']" :href="route('workspace.quotations.index')" />
        @endif
        @include('workspace.dashboard.kpi-wins')
    @endif
</x-kpi-cards>

@if($visits !== null)
    <section class="wd-alerts" aria-label="Site visits that need attention now">
        @foreach([$visitors !== null ? 'visits-unassigned' : 'visits-upcoming', 'visits-today', 'visits-overdue', 'report-due', $access->reviewsVisits ? 'report-review' : 'report-done'] as $alert)
            <x-dashboard.alert :$alert :count="$visitAlerts[DashboardAlert::named($alert)->key]" :$access :$query />
        @endforeach
    </section>

    @if($visitors !== null)
        <div class="wd-row wd-row-half">
            @include('workspace.dashboard.visit-status')
            @include('workspace.dashboard.field-team')
        </div>
    @endif
    <div class="wd-row wd-row-half">
        @include('workspace.dashboard.next-visits')
        @include('workspace.dashboard.reports')
    </div>
@endif

@if($boqs !== null)
    <section class="wd-alerts" aria-label="BOQs that need attention now">
        @foreach([$access->desk ? 'boq-waiting' : 'boq-building', 'boq-review', 'boq-returned', 'boq-approved', 'boq-final'] as $alert)
            <x-dashboard.alert :$alert :count="BoqDesk::queue($board, DashboardAlert::named($alert)->key)->count()" :$access :$query
                :note="$alert === 'boq-review' ? ($access->desk ? 'Approve or send back' : 'With the BOQ Lead') : null" />
        @endforeach
    </section>

    <div class="wd-row wd-row-wide">
        @include('workspace.dashboard.boq-desk')
        <div class="wd-stack">
            @include('workspace.dashboard.performance')
            @includeWhen($steps !== [] && collect($steps)->contains('done', false), 'workspace.dashboard.first-steps')
        </div>
    </div>
    @includeWhen($access->desk, 'workspace.dashboard.makers')
@endif
