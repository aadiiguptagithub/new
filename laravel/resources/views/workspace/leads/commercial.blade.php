@php
    $commercialSteps = ['Lead / BOQ', 'Quotation draft', 'Quotation sent', 'Quotation final', 'Client & project'];
    $commercialStage = match (true) {
        $conversion !== null => 5,
        $convertibleQuotation !== null => 4,
        $quotations->contains(fn ($quote) => $quote->sent_at !== null) => 3,
        $quotations->isNotEmpty() => 2,
        default => 1,
    };
    $currentScope = $scopes->firstWhere('status', 'active');
@endphp
<section class="card lead-detail-card ld-pro-card" aria-labelledby="lead-conversion-heading">
    <div class="lead-detail-card-heading">
        <div class="ld-card-title-wrap">
            <h2 id="lead-conversion-heading"><x-icon name="check" />Client &amp; project conversion <x-info-tip text="Converting creates a linked Client record and Confirmed Project using the accepted quotation snapshot." /></h2>
            <p class="ld-card-sub">Step-by-step commercial milestone progress from BOQ to confirmed project.</p>
        </div>
        <span class="ld-count-chip">Step {{ $commercialStage }} of 5</span>
    </div>
    <ol class="lead-commercial-steps" aria-label="Conversion milestones">
        @foreach($commercialSteps as $step)
            <li @if($loop->iteration === $commercialStage) aria-current="step" @endif @class(['is-reached' => $loop->iteration <= $commercialStage])>
                @if($loop->iteration < $commercialStage)<x-icon name="check" class="icon-inline" />@else{{ $loop->iteration }}@endif · {{ $step }}
            </li>
        @endforeach
    </ol>
    <div class="ld-pro-note">
        <x-icon name="shield" />
        <span>
            @if($conversion) Client and project are linked. Open the <strong>Client profile</strong> or <strong>Project &amp; files</strong> tabs above to manage them.
            @elseif($convertibleQuotation) Final approval recorded. Click <strong>Convert to Client &amp; Project</strong> below to finalize onboarding.
            @else Client and project creation unlocks once a quotation is saved, marked sent, and explicitly accepted as final.
            @endif
        </span>
    </div>
    <div class="row">
        @include('workspace.leads.conversion-action', ['label' => 'Convert to Client & Project'])
    </div>
</section>
{{-- One card: the client said yes, BOQ on or off, and the BOQ links and quotations of this lead. --}}
@include('workspace.leads.boq-request-card', ['boqTab' => 'commercial'])
