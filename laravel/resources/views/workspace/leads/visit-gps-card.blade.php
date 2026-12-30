@php
    $workflowKeys = [$task->lead_public_id, $task->public_id];
    $report = json_decode($task->visit_report ?? '{}', true) ?: [];
    $canWorkVisit = $canWorkVisit ?? (($currentMemberPublicId ?? '') === ($task->assignee_public_id ?? null) || ($canAssignVisit ?? false));
    $submitted = ! empty($task->visit_submitted_at);
    $checkin = is_array($report['checkin_location'] ?? null) && isset($report['checkin_location']['lat'], $report['checkin_location']['lng'])
        ? $report['checkin_location'] : null;
    $reached = is_array($report['reached_location'] ?? null) && isset($report['reached_location']['lat'], $report['reached_location']['lng'])
        ? $report['reached_location'] : null;
    $checkout = is_array($report['checkout_location'] ?? null) && isset($report['checkout_location']['lat'], $report['checkout_location']['lng'])
        ? $report['checkout_location'] : null;
    $coordinatesRemoved = array_filter([$report['checkin_location'] ?? null, $report['reached_location'] ?? null, $report['checkout_location'] ?? null],
        static fn ($point): bool => is_array($point) && isset($point['gps_removed_at'])) !== [];
    $siteHasCoords = isset($task->location_lat, $task->location_lng) && is_numeric($task->location_lat) && is_numeric($task->location_lng);
    $primaryVerifyPoint = $reached ?? $checkin;
    // Reached is the point that is judged against the site pin; before Reached the start point only shows its distance.
    $reachCheck = \App\Domain\Crm\SiteVisitWorkflow::reachCheck($task);
    $startDistanceM = $reachCheck === null && $checkin ? \App\Domain\Crm\SiteVisitWorkflow::distanceFromSite($task, $checkin) : null;
    $trail = app(\App\Domain\Crm\VisitTrail::class);
    $viewerMembership = request()->attributes->get('membership');
    $visitStarted = ! empty($task->visit_started_at);
    $visitFollowed = $trail->isFollowed($task);
    $canWatchTrail = $visitStarted && $trail->canWatch($viewerMembership, $task);
    $sharesLocation = $visitFollowed && $trail->sharesLocation($viewerMembership, $task);
    $lastSeen = $canWatchTrail ? $trail->lastSeen($task) : null;
    $checkinMapsUrl = $checkin
        ? 'https://www.google.com/maps?q='.rawurlencode($checkin['lat'].','.$checkin['lng'])
        : null;
    $reachedMapsUrl = $reached
        ? 'https://www.google.com/maps?q='.rawurlencode($reached['lat'].','.$reached['lng'])
        : null;
    $compareDestination = $siteHasCoords
        ? ($task->location_lat.','.$task->location_lng)
        : trim((string) ($task->location ?? ''));
    $compareMapsUrl = ($primaryVerifyPoint && $compareDestination !== '')
        ? 'https://www.google.com/maps/dir/?api=1&origin='.rawurlencode($primaryVerifyPoint['lat'].','.$primaryVerifyPoint['lng']).'&destination='.rawurlencode($compareDestination)
        : null;
    $checkoutMapsUrl = $checkout
        ? 'https://www.google.com/maps?q='.rawurlencode($checkout['lat'].','.$checkout['lng'])
        : null;
@endphp

<div class="sv-gps-card" data-sv-gps-card>
    <div class="sv-gps-head">
        <div class="sv-gps-title-group">
            <span class="sv-gps-icon" aria-hidden="true">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>
            </span>
            <div>
                <span class="sv-sm-eyebrow">Live GPS verification</span>
                <h3>GPS Location Proof</h3>
                <small>Start Visit, Reached Site aur Final Submit teeno par live GPS capture hota hai · Google Maps par verify karein</small>
            </div>
        </div>
        <div class="sv-gps-badges">
            @if($checkin)
                <span class="sv-gps-badge sv-gps-badge--verified">GPS captured</span>
                @if($reachCheck !== null && $reachCheck['label'] !== null)
                    <span class="sv-gps-badge {{ $reachCheck['far'] ? 'sv-gps-badge--far' : 'sv-gps-badge--near' }}" data-gps-site-check="{{ $reachCheck['far'] ? 'far' : 'near' }}">
                        Reached {{ $reachCheck['label'] }} from site
                    </span>
                @elseif($startDistanceM !== null)
                    <span class="sv-gps-badge sv-gps-badge--pending">Started {{ \App\Domain\Crm\SiteVisitWorkflow::distanceLabel($startDistanceM) }} from site</span>
                @endif
            @elseif($coordinatesRemoved)
                <span class="sv-gps-badge sv-gps-badge--pending">GPS was captured</span>
            @elseif($submitted)
                <span class="sv-gps-badge sv-gps-badge--missing">GPS not captured</span>
            @else
                <span class="sv-gps-badge sv-gps-badge--pending">Not captured yet</span>
            @endif
        </div>
    </div>

    @if($checkin)
        <div class="sv-gps-row">
            <div class="sv-gps-meta">
                <span class="sv-gps-label">1. Start Visit GPS</span>
                <code class="sv-gps-coords">{{ number_format((float) $checkin['lat'], 6) }}, {{ number_format((float) $checkin['lng'], 6) }}</code>
                <span class="sv-gps-sub">
                    @if(isset($checkin['accuracy_m']) && $checkin['accuracy_m'] !== null)±{{ $checkin['accuracy_m'] }}m · @endif
                    @if(! empty($checkin['captured_at'])){{ \Carbon\CarbonImmutable::parse($checkin['captured_at'], 'UTC')->setTimezone('Asia/Kolkata')->format('d M Y, g:i a') }} IST · @endif
                    {{ $checkin['captured_by'] ?? 'Visitor' }}
                </span>
            </div>
            <div class="sv-gps-links">
                <a class="button sv-gps-maps-btn" href="{{ $checkinMapsUrl }}" target="_blank" rel="noopener noreferrer">
                    Verify on Google Maps &#8599;
                </a>
                @if(! $reached && $compareMapsUrl)
                    <a class="button sv-gps-compare-btn" href="{{ $compareMapsUrl }}" target="_blank" rel="noopener noreferrer" title="Compare start point against scheduled site address on Google Maps">
                        Compare vs Site &#8599;
                    </a>
                @endif
            </div>
        </div>
    @endif

    @if($reached)
        <div class="sv-gps-row sv-gps-row--reached">
            <div class="sv-gps-meta">
                <span class="sv-gps-label">2. Reached Site GPS</span>
                <code class="sv-gps-coords">{{ number_format((float) $reached['lat'], 6) }}, {{ number_format((float) $reached['lng'], 6) }}</code>
                <span class="sv-gps-sub">
                    @if(isset($reached['accuracy_m']) && $reached['accuracy_m'] !== null)±{{ $reached['accuracy_m'] }}m · @endif
                    @if(! empty($reached['captured_at'])){{ \Carbon\CarbonImmutable::parse($reached['captured_at'], 'UTC')->setTimezone('Asia/Kolkata')->format('d M Y, g:i a') }} IST · @endif
                    {{ $reached['captured_by'] ?? 'Visitor' }}
                </span>
            </div>
            <div class="sv-gps-links">
                <a class="button sv-gps-maps-btn" href="{{ $reachedMapsUrl }}" target="_blank" rel="noopener noreferrer">
                    Verify on Google Maps &#8599;
                </a>
                @if($compareMapsUrl)
                    <a class="button sv-gps-compare-btn" href="{{ $compareMapsUrl }}" target="_blank" rel="noopener noreferrer" title="Compare reached point against scheduled site address on Google Maps">
                        Compare vs Site &#8599;
                    </a>
                @endif
            </div>
        </div>
    @endif

    @if($reachCheck !== null && ($reachCheck['far'] || $reachCheck['rough'] !== null))
        <div class="sv-reach-flag" role="note" data-gps-reach-flag>
            <span class="sv-reach-flag-icon" aria-hidden="true"><x-icon name="location" /></span>
            <div>
                <strong>{{ $reachCheck['far'] ? 'Reached Site is '.$reachCheck['label'].' away from the site address' : 'The Reached GPS was rough, correct only to within '.$reachCheck['rough'] }}</strong>
                <p class="sv-reach-flag-reason">Visitor's reason: {{ $reachCheck['reason'] ?: 'not given' }}</p>
            </div>
        </div>
    @endif

    @if($checkout)
        <div class="sv-gps-row sv-gps-row--checkout">
            <div class="sv-gps-meta">
                <span class="sv-gps-label">3. Final Submit GPS</span>
                <code class="sv-gps-coords">{{ number_format((float) $checkout['lat'], 6) }}, {{ number_format((float) $checkout['lng'], 6) }}</code>
                <span class="sv-gps-sub">
                    @if(isset($checkout['accuracy_m']) && $checkout['accuracy_m'] !== null)±{{ $checkout['accuracy_m'] }}m · @endif
                    @if(! empty($checkout['captured_at'])){{ \Carbon\CarbonImmutable::parse($checkout['captured_at'], 'UTC')->setTimezone('Asia/Kolkata')->format('d M Y, g:i a') }} IST @endif
                </span>
            </div>
            <div class="sv-gps-links">
                <a class="button sv-gps-compare-btn" href="{{ $checkoutMapsUrl }}" target="_blank" rel="noopener noreferrer">
                    Google Maps &#8599;
                </a>
            </div>
        </div>
    @endif

    @php
        $checkinLabel = $checkin
            ? trim((! empty($checkin['captured_at']) ? \Carbon\CarbonImmutable::parse($checkin['captured_at'], 'UTC')->setTimezone('Asia/Kolkata')->format('d M Y, g:i a').' IST' : '').' · '.($checkin['captured_by'] ?? 'Visitor'), ' ·')
            : '';
        $reachedLabel = $reached
            ? trim((! empty($reached['captured_at']) ? \Carbon\CarbonImmutable::parse($reached['captured_at'], 'UTC')->setTimezone('Asia/Kolkata')->format('d M Y, g:i a').' IST' : '').' · '.($reached['captured_by'] ?? 'Visitor'), ' ·')
            : '';
        $checkoutLabel = $checkout && ! empty($checkout['captured_at'])
            ? \Carbon\CarbonImmutable::parse($checkout['captured_at'], 'UTC')->setTimezone('Asia/Kolkata')->format('d M Y, g:i a').' IST'
            : '';
        $showMap = $checkin !== null || $reached !== null || $checkout !== null || $siteHasCoords || ($task->state === 'open' && ! $submitted && $canWorkVisit);
    @endphp

    @if(! $siteHasCoords && ($canAssignVisit ?? false) && $reachCheck === null && $task->state === 'open')
        <p class="muted sv-gps-no-pin" data-gps-no-pin>This visit has no site pin, so the Reached GPS is not checked against the site. Add coordinates or the client's location link to the site address to turn the check on.</p>
    @elseif($reachCheck !== null && $reachCheck['distance_m'] === null && $canWatchTrail)
        <p class="muted sv-gps-no-pin" data-gps-not-checked>Reached Site was not compared with the site address, because this visit has no site pin.{{ $reached ? ' Look at the point on the map before you approve the visit.' : '' }}</p>
    @endif
    @if($coordinatesRemoved)
        <p class="muted sv-gps-no-pin" data-gps-removed>The exact GPS points of this visit were removed after {{ \App\Domain\Crm\VisitTrail::KEEP_DAYS }} days. The times, the distance from the site and the visitor's reason are kept.</p>
    @endif

    @if($canWatchTrail)
        {{-- Where the visitor was last seen, for whoever assigns or reviews visits. The map below keeps it fresh. --}}
        <p
            class="sv-gps-last-seen"
            data-sv-last-seen
            data-at="{{ $lastSeen['at'] ?? '' }}"
            data-in-progress="{{ $visitFollowed ? '1' : '0' }}"
            data-stale-after="{{ \App\Domain\Crm\VisitTrail::STALE_SECONDS }}"
        >
            @if($lastSeen)
                Last seen {{ \Carbon\CarbonImmutable::parse($lastSeen['at'])->setTimezone('Asia/Kolkata')->format('d M Y, g:i a') }} IST
            @else
                No location received yet
            @endif
        </p>
    @endif

    @if($showMap)
        <div
            class="sv-gps-map-shell"
            data-sv-gps-map
            @if($canWatchTrail) data-track-url="{{ route('workspace.site-visits.track', $workflowKeys) }}" @endif
            @if($checkin)
                data-checkin-lat="{{ $checkin['lat'] }}"
                data-checkin-lng="{{ $checkin['lng'] }}"
                @if(isset($checkin['accuracy_m']) && $checkin['accuracy_m'] !== null) data-checkin-acc="{{ $checkin['accuracy_m'] }}" @endif
                data-checkin-label="{{ $checkinLabel }}"
            @endif
            @if($reached)
                data-reached-lat="{{ $reached['lat'] }}"
                data-reached-lng="{{ $reached['lng'] }}"
                @if(isset($reached['accuracy_m']) && $reached['accuracy_m'] !== null) data-reached-acc="{{ $reached['accuracy_m'] }}" @endif
                data-reached-label="{{ $reachedLabel }}"
            @endif
            @if($checkout)
                data-checkout-lat="{{ $checkout['lat'] }}"
                data-checkout-lng="{{ $checkout['lng'] }}"
                data-checkout-label="{{ $checkoutLabel }}"
            @endif
            @if($siteHasCoords)
                data-site-lat="{{ $task->location_lat }}"
                data-site-lng="{{ $task->location_lng }}"
                data-site-label="{{ $task->location ?: 'Scheduled site' }}"
            @endif
        >
            <div class="sv-gps-map-canvas" data-sv-gps-canvas aria-label="Live GPS location verification map"></div>
            <div class="sv-gps-map-legend">
                <span><i class="sv-legend-dot sv-legend-dot--live"></i>Live GPS</span>
                <span><i class="sv-legend-dot sv-legend-dot--checkin"></i>Start</span>
                <span><i class="sv-legend-dot sv-legend-dot--reached"></i>Reached</span>
                <span><i class="sv-legend-dot sv-legend-dot--checkout"></i>Submit</span>
                @if($canWatchTrail)<span><i class="sv-legend-dot sv-legend-dot--seen"></i>Last seen</span>@endif
                @if($siteHasCoords)<span><i class="sv-legend-dot sv-legend-dot--site"></i>Site</span>@endif
            </div>
        </div>
    @endif

    @if($sharesLocation)
        <p
            class="sv-live-share"
            data-sv-live-track
            data-url="{{ route('workspace.site-visits.location.store', $workflowKeys) }}"
            data-interval="{{ \App\Domain\Crm\VisitTrail::INTERVAL_SECONDS }}"
            data-last-sent="{{ $trail->lastSeen($task)['at'] ?? '' }}"
        >
            <span class="sv-live-strip-dot" aria-hidden="true"></span>
            <span>Your location is shared with the office every 5 minutes until Final Submit, while this page is open on the screen. If you switch the screen off, it goes again when you come back. <span data-sv-live-track-status role="status"></span></span>
        </p>
    @endif

    @if($task->state === 'open' && ! $submitted && $canWorkVisit)
        <div class="sv-gps-actions">
            <button
                type="button"
                class="button {{ $checkin ? '' : 'button-primary' }} sv-gps-capture-btn"
                data-sv-gps-checkin
                data-gps-url="{{ route('workspace.site-visits.workflow', [...$workflowKeys, 'checkin']) }}"
            >
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M12 2v3m0 14v3M2 12h3m14 0h3"/></svg>
                {{ $checkin ? 'Update GPS Check-in' : 'Capture GPS Check-in' }}
            </button>
            <button
                type="button"
                class="button sv-gps-live-btn"
                data-sv-gps-live-toggle
                aria-pressed="false"
            >
                Show Live Location
            </button>
            <span class="sv-gps-status" data-sv-gps-status role="status" aria-live="polite"></span>
        </div>
    @endif
</div>
