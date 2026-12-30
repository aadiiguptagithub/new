<x-card title="Quotation versions" description="Every time you convert or update this BOQ into a quotation, a new immutable quotation version (V1, V2, V3…) is saved for the client." class="client-directory boq-history">
    @if($canEdit && $currentQuotationUrl)
        <x-slot:actions>
            <a class="button" href="{{ $currentQuotationUrl }}" data-boq-current-quote-link>Open Quotation V{{ $currentQuotation->edition }}</a>
        </x-slot:actions>
    @endif
    <div class="boq-version-summary">
        <x-icon name="history" />
        @php($latestQuotationRow = $boqQuotations->first())
        <span>Latest quotation:
            @if($latestQuotationRow)<strong>V{{ $latestQuotationRow->edition }} ({{ $latestQuotationRow->number }})</strong> · {{ $money($latestQuotationRow->grand_total_minor ?? 0) }}@else None yet @endif
        </span>
        <span>Current working BOQ: <strong data-boq-aggregate="grand_total_minor">{{ $money($totals['grand_total_minor']) }}</strong></span>
    </div>
    <div class="table-scroll" role="region" aria-label="Quotation versions" tabindex="0">
        <table>
            <thead><tr><th>Version</th><th>Quotation #</th><th>Created on</th><th>Status</th><th>Quotation total</th><th>Actions</th></tr></thead>
            <tbody>
                @forelse($boqQuotations as $qRow)
                    @php($friendlyQ = \App\Support\FriendlyUrl::quote($qRow->public_id, $qRow->number))
                    <tr>
                        <th scope="row"><span class="boq-version-number">V{{ $qRow->edition }}</span>@if($loop->first)<small>Latest</small>@endif</th>
                        <td><a href="{{ route('workspace.quotations.show', $friendlyQ) }}"><strong>{{ $qRow->number }}</strong></a></td>
                        <td>{{ $versionDate($qRow->created_at) }}</td>
                        <td><x-badge :tone="$qRow->status === 'accepted' ? 'success' : ($qRow->status === 'rejected' || $qRow->status === 'superseded' ? 'warning' : 'neutral')">{{ ucfirst(str_replace('_', ' ', $qRow->status)) }}</x-badge></td>
                        <td><strong>{{ $qRow->grand_total_minor === null ? '—' : $money($qRow->grand_total_minor) }}</strong></td>
                        <td>
                            <div class="row boq-history-actions">
                                <a class="button" href="{{ route('workspace.quotations.show', $friendlyQ) }}"><x-icon name="eye" />Open / PDF</a>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6"><x-empty-state title="No quotations created yet">Add &amp; calculate your BOQ items above, then click {{ $convertQuotationLabel }}.</x-empty-state></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-card>
