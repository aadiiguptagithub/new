{{-- Lead page · "Site visit" tab: what the BOQ needs from the visit, for reading only, once the visit is approved.
     The visit itself is worked on in the Site Visit module; nothing can be changed from here. --}}
@use('App\Support\DisplayTime')
@php
    $visits = $visitReport['visits'];
    $decision = $visitReport['notRequired'];
    $visitNotRequired = $visitStatus === 'No visit required';
    $leadRef = $lead->url_reference ?? $lead->public_id;
@endphp
<section class="lead-detail-section lead-visit-tab" aria-label="Site visit">
    {{-- "Schedule site visit" on a lead that cannot take a visit right now lands here, with the reason. --}}
    @error('visit')<p class="field-error" role="alert" data-visit-booking-refused>{{ $message }}</p>@enderror
    @if($visitNotRequired)
        <div class="card lead-visit-notice" role="status">
            <span class="lead-visit-notice-icon" aria-hidden="true"><x-icon name="location" class="lead-visit-notice-glyph" /></span>
            <h2 class="lead-visit-notice-title">Site visit not required</h2>
            <p class="lead-visit-notice-text">This lead was marked &ldquo;No visit required&rdquo;, so there is no site visit data to show.</p>
            @if($decision)
                <p class="lead-visit-notice-text muted">Marked @if($decision->decided_by)by {{ $decision->decided_by }} @endif on {{ DisplayTime::format($decision->decided_at, 'd M Y, g:i a', true) }}</p>
            @endif
        </div>
    @elseif($visits->isEmpty())
        @php $visitBlocker = app(\App\Domain\Crm\LeadWork::class)->visitBookingBlocker($lead); @endphp
        <div class="card lead-visit-notice">
            <span class="lead-visit-notice-icon" aria-hidden="true"><x-icon name="location" class="lead-visit-notice-glyph" /></span>
            <h2 class="lead-visit-notice-title">No site visit yet</h2>
            <p class="lead-visit-notice-text">Once a visit is done and approved, what the visitor recorded on site shows here: answers, measurements, questionnaires, remarks and photos.</p>
            @if($visitBlocker)
                <p class="lead-visit-notice-text muted">{{ $visitBlocker }}</p>
            @else
                <button type="button" class="button button-primary" data-dialog-open="schedule-site-visit"><x-icon name="add" />Schedule site visit</button>
            @endif
        </div>
    @endif

    @if(! $visitNotRequired && $visits->isNotEmpty())
        @include('workspace.leads.visit-report', [
            'visitUrl' => fn (string $visitId): string => route('workspace.leads.site-visit', [$leadRef, 'visit' => $visitId]),
        ])
    @endif
</section>
