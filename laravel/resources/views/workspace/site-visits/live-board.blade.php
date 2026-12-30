@use('App\Domain\Crm\VisitTrail')
@use('Carbon\CarbonImmutable')
{{-- Every visit that is on right now: one dot per visitor on the map, and when each phone was last seen. --}}
<x-card title="Live visits" description="Visitors on a visit right now. Each phone reports every 5 minutes while the app is open on it." class="sv-live-card">
    <div class="sv-live-board" data-sv-live-board data-feed-url="{{ route('workspace.site-visits.live') }}">
        <p class="sv-live-changed" data-sv-live-changed hidden>
            A visit has started or finished since you opened this page.
            <a href="{{ route('workspace.site-visits.active') }}" data-no-soft-nav>Refresh the list</a>
        </p>
        @if($liveVisits === [])
            <p class="muted sv-live-empty" data-sv-live-empty>No visit is in progress right now.</p>
        @else
            <div class="sv-live-map" data-sv-live-canvas aria-label="Map of visitors on a visit right now"></div>
            <ul class="sv-live-list">
                @foreach($liveVisits as $liveVisit)
                    @php
                        $seenAt = $liveVisit['last_seen'] !== null ? CarbonImmutable::parse($liveVisit['last_seen']['at']) : null;
                        $seenStale = $seenAt === null || $seenAt->lessThan(now()->subSeconds(VisitTrail::STALE_SECONDS));
                    @endphp
                    <li class="sv-live-row" data-live-visit="{{ $liveVisit['task'] }}">
                        <span class="sv-live-row-who">
                            <strong>{{ $liveVisit['visitor'] }}</strong>
                            <small class="sv-live-row-sub">{{ $liveVisit['client'] }}@if($liveVisit['location']) · {{ \Illuminate\Support\Str::limit($liveVisit['location'], 60) }}@endif</small>
                        </span>
                        <span class="sv-gps-badge {{ $liveVisit['reached'] ? 'sv-gps-badge--near' : 'sv-gps-badge--pending' }}">{{ $liveVisit['reached'] ? 'At the site' : 'On the way' }}</span>
                        <span class="sv-live-row-seen {{ $seenStale ? 'is-stale' : '' }}" data-live-seen>
                            @if($seenAt)
                                Last seen {{ $seenAt->setTimezone('Asia/Kolkata')->format('g:i a') }} IST
                            @else
                                No location received yet
                            @endif
                        </span>
                        <a class="button" href="{{ $liveVisit['href'] }}">Open visit</a>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</x-card>
