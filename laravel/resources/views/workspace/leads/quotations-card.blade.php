{{-- Lead page · the quotations this client received, for whoever handles the lead.
     Needs $sentQuotations (rows of BoqQuotations::sentToClient). --}}
@use('App\Domain\Boq\BoqQuotations')
@use('App\Domain\Entitlements\PlanPrice')
@use('App\Support\DisplayTime')
@use('App\Support\FriendlyUrl')
@if($sentQuotations->isNotEmpty())
    @php $leadRef = $lead->url_reference ?? $lead->public_id; @endphp
    <section class="card lead-detail-card ld-pro-card lead-quotations-card" id="lead-quotations" aria-labelledby="lead-quotations-heading" data-lead-quotations>
        <div class="lead-detail-card-heading">
            <div class="ld-card-title-wrap">
                <h2 id="lead-quotations-heading"><x-icon name="file" />Quotations sent to the client</h2>
                <p class="ld-card-sub">Open one to read what the client received and to record their answer.</p>
            </div>
            <span class="ld-count-chip">{{ $sentQuotations->count() }}</span>
        </div>
        <div class="ld-card-pane ld-entry-stack">
            @foreach($sentQuotations as $sent)
                @php [$sentLabel, $sentTone] = BoqQuotations::CLIENT_STATUS[$sent->status] ?? [ucfirst($sent->status), 'neutral']; @endphp
                <div class="lead-detail-entry ld-pro-entry lead-quotation-entry" data-lead-quotation-row="{{ $sent->status }}">
                    <div class="row">
                        <strong>{{ $sent->number }}</strong>
                        <span>₹{{ PlanPrice::formatIndian((int) $sent->grand_total_minor) }}</span>
                        <span class="muted">Sent {{ DisplayTime::format($sent->sent_at, 'd M Y', true) }}</span>
                        <x-badge :tone="$sentTone">{{ $sentLabel }}</x-badge>
                    </div>
                    <a class="button" href="{{ route('workspace.leads.quotation', [$leadRef, FriendlyUrl::quote($sent->public_id, $sent->number)]) }}"><x-icon name="file" />{{ $sent->status === 'sent' ? 'Record client\'s answer' : 'View quotation' }}</a>
                </div>
            @endforeach
        </div>
    </section>
@endif
