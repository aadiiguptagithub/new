{{-- BOQ module · a lead's "Hand-over" section: how the client said yes and what the lead's handler wrote
     when turning BOQ on, so the BOQ is built on what was actually agreed. Needs $boqRequest. --}}
@use('App\Domain\Crm\BoqRequests')
@use('App\Support\DisplayTime')
<x-card title="Hand-over from the lead" description="What the lead's handler recorded when asking for this BOQ." class="boq-handover" data-boq-hand-over>
    @if($boqRequest !== null)
        <dl class="lead-boq-request-facts">
            <div><dt class="lead-boq-request-term">Requested by</dt><dd class="lead-boq-request-value">{{ $boqRequest->requested_by_name ?? 'A former team member' }}</dd></div>
            <div><dt class="lead-boq-request-term">Requested on</dt><dd class="lead-boq-request-value">{{ DisplayTime::format($boqRequest->created_at, 'd M Y, g:i a', true) }}</dd></div>
            <div><dt class="lead-boq-request-term">Client confirmed</dt><dd class="lead-boq-request-value">{{ BoqRequests::VIA_LABELS[$boqRequest->confirmed_via] ?? $boqRequest->confirmed_via }}</dd></div>
            <div class="lead-boq-request-wide"><dt class="lead-boq-request-term">Remark</dt><dd class="lead-boq-request-value">{{ $boqRequest->remark ?: 'No remark added.' }}</dd></div>
        </dl>
    @else
        <p class="muted">This enquiry was added to the BOQ Builder list without a BOQ request.</p>
    @endif
</x-card>
