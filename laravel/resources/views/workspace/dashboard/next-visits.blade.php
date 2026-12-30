@use('App\Domain\Crm\SiteVisitBadges')
@use('App\Support\DisplayTime')
<section class="wd-card">
    <header class="wd-card-head">
        <div><h2>Next Visits</h2><p>Overdue visits stay on top until they are started or rescheduled.</p></div>
        @if($access->visits)<a class="wd-link" href="{{ route('workspace.site-visits.index') }}">View all <x-icon name="forward" class="icon-inline" /></a>@endif
    </header>
    @if($nextVisits->isEmpty())
        <p class="wd-none">No visit is waiting to be started.</p>
    @else
        <div class="table-scroll" role="region" aria-label="Next visits" tabindex="0">
            <table class="wd-table">
                <thead><tr><th scope="col">Client</th>@if($visitors !== null)<th scope="col">Visitor</th>@endif<th scope="col">When</th><th scope="col">Status</th></tr></thead>
                <tbody>
                    @foreach($nextVisits as $visit)
                        @php($step = SiteVisitBadges::step($visit))
                        <tr>
                            <th scope="row">
                                <a href="{{ $access->visits ? route('workspace.site-visits.show', [$visit->lead_reference ?? $visit->lead_public_id, $visit->public_id]) : route('workspace.leads.show', $visit->lead_reference ?? $visit->lead_public_id) }}">{{ $visit->lead }}</a>
                                @if($visit->location)<small>{{ Str::limit($visit->location, 40) }}</small>@endif
                            </th>
                            @if($visitors !== null)<td>{{ $visit->visitor ?? '—' }}</td>@endif
                            <td class="wd-when">{{ DisplayTime::format($visit->starts_at, 'd M, g:i a') }}</td>
                            <td><x-badge :tone="$step['tone']">{{ $step['label'] }}</x-badge></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
