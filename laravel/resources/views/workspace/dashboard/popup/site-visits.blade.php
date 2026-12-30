@use('App\Domain\Crm\SiteVisitBadges')
@use('App\Domain\Crm\SiteVisitWorkflow')
@use('App\Domain\Dashboard\DashboardDetails')
@use('App\Support\DisplayTime')
@php
    $tiles = ['all' => ['Total Visits', 'scheduled'], 'on_way' => ['On The Way', 'way'], 'on_site' => ['Reached / On Site', 'done'], 'reported' => ['Reports Submitted', 'reported'], 'report_due' => ['Pending Reports', 'due']];
    $steps = ['checkin' => 'Check-in', 'reached' => 'Reached', 'checkout' => 'Check-out'];
    $filters = array_filter(['visitor' => $visitor === DashboardDetails::NOBODY ? null : $visitor]);
    // The page of the section where the visits of the chosen status are listed.
    $page = ! $access->visits ? null : match (true) {
        in_array($state, ['on_way', 'on_site', 'report_due'], true) => route('workspace.site-visits.active', $filters),
        in_array($state, ['done', 'reported'], true) => route('workspace.site-visits.completed', $filters),
        default => route('workspace.site-visits.index', $filters + array_filter(['state' => $visitor === DashboardDetails::NOBODY ? 'unassigned' : null])),
    };
@endphp
<form class="wd-popup-filters" method="get" action="{{ route('workspace.dashboard.site-visits') }}" data-drawer-filter>
    @foreach($query as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
    <select name="dates" aria-label="Dates">@foreach(DashboardDetails::DATES as $key => $name)<option value="{{ $key }}" @selected($key === $dates)>{{ $name }}</option>@endforeach</select>
    <select name="visitor" aria-label="Site visitor">
        <option value="">All Team</option>
        @foreach($visitors as $person)<option value="{{ $person->public_id }}" @selected($person->public_id === $visitor)>{{ $person->name }}</option>@endforeach
        <option value="{{ DashboardDetails::NOBODY }}" @selected($visitor === DashboardDetails::NOBODY)>Not assigned yet</option>
    </select>
    <select name="state" aria-label="Status">@foreach(DashboardDetails::STATES as $key => $name)<option value="{{ $key }}" @selected($key === $state)>{{ $name }}</option>@endforeach</select>
</form>
<ul class="wd-boxes wd-popup-boxes">
    @foreach($tiles as $key => [$label, $tone])<li class="wd-box-{{ $tone }}"><span>{{ $label }}</span><strong>{{ $counts[$key] }}</strong></li>@endforeach
</ul>
<div class="wd-popup-body">
    @if($rows->isEmpty())
        <x-empty-state title="No site visit found">Choose other dates, another visitor or another status.</x-empty-state>
    @else
        <div class="wd-popup-table">
            <table class="wd-table wd-visits">
                <thead><tr><th scope="col">Client / Site</th><th scope="col">Executive</th><th scope="col">Status</th>@foreach($steps as $label)<th scope="col">{{ $label }}</th>@endforeach<th scope="col">Report</th><th scope="col">Action</th></tr></thead>
                <tbody>
                    @foreach($rows as $row)
                        @php
                            $step = SiteVisitBadges::step($row);
                            $lead = $row->lead_reference ?? $row->lead_public_id;
                            $started = $row->visit_started_at !== null || $row->state === 'complete';
                        @endphp
                        <tr>
                            <th scope="row">{{ $row->lead }}<small>{{ DisplayTime::moment($row->starts_at) }}</small>@if($row->location)<small>{{ Str::limit($row->location, 46) }}</small>@endif</th>
                            <td>{{ $row->visitor ?? 'Not assigned' }}</td>
                            <td><x-badge :tone="$step['tone']">{{ $step['label'] }}</x-badge></td>
                            @foreach(array_keys($steps) as $key)
                                @php
                                    $point = json_decode((string) $row->{$key.'_point'}, true);
                                    $distance = $key === 'reached' && isset($point['site_distance_m']) ? (int) $point['site_distance_m'] : null;
                                @endphp
                                <td class="wd-when">
                                    @if(isset($point['lat'], $point['lng']))
                                        {{ DisplayTime::format($point['captured_at'] ?? null, 'g:i a') }}
                                        <a class="wd-point" href="https://www.google.com/maps?q={{ rawurlencode($point['lat'].','.$point['lng']) }}" target="_blank" rel="noopener noreferrer"><x-icon name="pin" />{{ $distance === null ? 'See on map' : SiteVisitWorkflow::distanceLabel($distance).' from site' }}</a>
                                    @else
                                        –
                                    @endif
                                </td>
                            @endforeach
                            <td>@if($row->visit_submitted_at !== null)<x-badge>Submitted</x-badge>@elseif($started)<x-badge tone="warning">Pending</x-badge>@else–@endif</td>
                            <td><a class="button button-small" href="{{ $access->visits ? route('workspace.site-visits.show', [$lead, $row->public_id]) : route('workspace.leads.show', $lead) }}" aria-label="Open {{ $row->lead }}">Open</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
<x-dashboard.popup-foot :shown="$rows->count()" :total="$counts[$state]" of="site visit">
    @if($page)<a class="button button-primary" href="{{ $page }}">Open Full Site Visits Page</a>@endif
</x-dashboard.popup-foot>
