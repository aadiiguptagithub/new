<x-card id="saved-boq" title="Saved BOQ · Revision {{ $saved['revision'] }}" :description="$saved['revision_reason'] ?? $saved['name']" class="client-directory">
    <x-slot:actions><a class="button" href="{{ $scopeUrl }}">Return to working BOQ</a></x-slot:actions>
    <div class="table-scroll" role="region" aria-label="Saved BOQ items" tabindex="0">
        <table><thead><tr><th>Room / work</th><th>Item</th><th>Quantity</th><th>Included</th><th title="After discount, including tax. The builder shows the amount before discount and tax.">Line total (after discount, incl. tax)</th></tr></thead><tbody>
            @foreach($saved['lines'] as $item)
                <tr><td>{{ $item['room'] }}</td><th scope="row">{{ $item['name'] }}</th><td>{{ $item['result']['measured_quantity'] ?? $item['quantity'] }}</td><td>{{ $item['included'] ? 'Yes' : 'No' }}</td><td>{{ $item['included'] ? $money($item['result']['total_minor']) : $money(0) }}</td></tr>
            @endforeach
        </tbody></table>
    </div>
    <div class="table-footer"><strong>Grand total {{ $money($saved['totals']['grand_total_minor']) }}</strong></div>
</x-card>
