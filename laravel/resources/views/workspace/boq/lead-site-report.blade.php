{{-- BOQ module · a lead's "Site report" section: what the visitor measured and recorded on site, once the visit
     is approved, so quantities are taken from a checked report. Needs $visitReport and $canAccessSiteVisits. --}}
@use('App\Support\DisplayTime')
@php($decision = $visitReport['notRequired'])
<section class="lead-visit-tab" aria-label="Site visit report">
    @if($visitReport['visits']->isNotEmpty())
        @include('workspace.leads.visit-report', [
            'visitUrl' => fn (string $visitId): string => route('workspace.boq.lead', [$leadRef, 'site-report', 'visit' => $visitId]),
        ])
    @else
        <div class="card lead-visit-notice" role="status">
            <span class="lead-visit-notice-icon" aria-hidden="true"><x-icon name="location" class="lead-visit-notice-glyph" /></span>
            <h2 class="lead-visit-notice-title">{{ $decision ? 'Site visit not required' : 'No site visit for this enquiry' }}</h2>
            <p class="lead-visit-notice-text">{{ $decision ? 'This lead was marked “No visit required”, so there is no site visit data to show.' : 'No visit was booked for this lead, so there is no site visit data to show.' }}</p>
            @if($decision)
                <p class="lead-visit-notice-text muted">Marked @if($decision->decided_by)by {{ $decision->decided_by }} @endif on {{ DisplayTime::format($decision->decided_at, 'd M Y, g:i a', true) }}</p>
            @endif
        </div>
    @endif
</section>
