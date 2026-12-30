<x-card title="BOQ summary" class="boq-summary-card">
    <div class="boq-summary-stack">
        <dl class="boq-summary-pills">
            <div><dt>Included items</dt><dd>{{ $included->count() }}</dd></div>
            <div><dt>Rooms</dt><dd>{{ $rooms->count() }}</dd></div>
        </dl>

        <div class="boq-grand boq-grand-highlight">
            <div class="boq-grand-row">
                <span>BOQ subtotal</span>
                <strong data-boq-aggregate="subtotal_minor">{{ $money($totals['subtotal_minor']) }}</strong>
            </div>
            <small>Before quotation adjustments</small>
        </div>

        <details class="boq-summary-breakdown" open>
            <summary>Cost and tax breakdown</summary>
            <dl class="boq-summary-ledger">
                <div><dt>Direct execution cost</dt><dd data-boq-aggregate="cost_minor">{{ $money($totals['cost_minor']) }}</dd></div>
                <div><dt>Discount</dt><dd data-boq-aggregate="discount_minor">{{ $money($totals['discount_minor']) }}</dd></div>
                <div><dt>{{ $boq['charge_label'] ?: 'Additional work' }}</dt><dd data-boq-aggregate="additional_charge_minor">{{ $money($totals['additional_charge_minor']) }}</dd></div>
                <div><dt>Taxable amount</dt><dd data-boq-aggregate="combined_taxable">{{ $money($totals['taxable_minor'] + $totals['additional_charge_minor']) }}</dd></div>
                <div><dt>GST</dt><dd data-boq-aggregate="combined_tax">{{ $money($totals['tax_minor'] + $totals['charge_tax_minor']) }}</dd></div>
                <div class="boq-summary-ledger-total">
                    <dt>Grand total <small>(incl. GST)</small></dt>
                    <dd data-boq-aggregate="grand_total_minor">{{ $money($totals['grand_total_minor']) }}</dd>
                </div>
            </dl>
        </details>

        <div class="boq-summary-action">
            @if($canEdit)
                @if($currentQuotationUrl)
                    <a class="button button-primary" href="{{ $currentQuotationUrl }}" data-boq-current-quote-link><x-icon name="file" />Open Quotation V{{ $currentQuotation->edition }}</a>
                @endif
                @if($projectCreated)
                    @if(! $currentQuotationUrl && $activeLiveQuotationUrl)
                        <a class="button button-primary" href="{{ $activeLiveQuotationUrl }}"><x-icon name="file" />Open Quotation V{{ $activeLiveQuotation->edition }}</a>
                    @endif
                    <p class="muted" data-boq-quotation-closed>The project is created, so no new quotation is prepared from this BOQ.</p>
                @else
                    <form action="{{ route('workspace.boq.mutate', [$boq['scope'], 'prepare-quotation']) }}" method="post" data-submit-once data-boq-prepare @if($currentQuotationUrl) hidden @endif>
                        @include('workspace.boq.template-controls')
                        <x-button primary :disabled="! $boq['ready']"><x-icon name="file" />{{ $convertQuotationLabel }}</x-button>
                    </form>
                @endif
            @elseif($quotation)
                <a class="button button-primary" href="{{ route('workspace.quotations.show', $quotation) }}">Preview quotation</a>
            @elseif($currentSaved)
                <a class="button button-primary" href="{{ $scopeUrl }}?version={{ $latest->public_id }}#saved-boq">Preview saved BOQ</a>
            @endif
        </div>
    </div>
</x-card>
