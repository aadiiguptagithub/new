@props(['panel'])
@use('App\Domain\Crm\VisitTrail')
@use('App\Domain\Identity\Permission')
@php
    // The visitor who is on a visit right now sees this on every page: their phone is sharing its location.
    $membership = $panel->value === 'workspace' ? request()->attributes->get('membership') : null;
    $ongoingVisit = $membership !== null && Permission::EditSiteVisits->allowedForMembership($membership)
        ? app(VisitTrail::class)->ongoingFor((int) $membership->membership_id)
        : null;
@endphp
@if($ongoingVisit)
    <div
        class="sv-live-strip"
        data-sv-live-track
        data-url="{{ route('workspace.site-visits.location.store', [$ongoingVisit->lead_public_id, $ongoingVisit->public_id]) }}"
        data-interval="{{ VisitTrail::INTERVAL_SECONDS }}"
        data-last-sent="{{ $ongoingVisit->last_sent_at }}"
    >
        <span class="sv-live-strip-dot" aria-hidden="true"></span>
        <p class="sv-live-strip-text">
            <strong>Live location is on</strong> for your site visit to {{ $ongoingVisit->lead_name }}, until Final Submit. Keep this page open on the screen.
            <span data-sv-live-track-status role="status"></span>
        </p>
        <a class="sv-live-strip-link" href="{{ route('workspace.site-visits.show', [$ongoingVisit->lead_public_id, $ongoingVisit->public_id, 'section' => 'report']) }}">Open visit</a>
    </div>
@endif
