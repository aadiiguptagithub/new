@php
    $amount = $groupItems->where('included', true)->sum('result.subtotal_minor');
    $count = $groupItems->count();
@endphp
<tr class="boq-group-row {{ $groupDepth === 1 ? 'boq-work-row' : 'boq-subgroup-row' }}"
    data-boq-group="{{ $groupKey }}" data-boq-parent="{{ $groupParent }}" data-boq-depth="{{ $groupDepth }}">
    <td colspan="11">
        <div>
            <button type="button" class="button button-icon boq-collapse" data-boq-collapse="{{ $groupKey }}"
                aria-expanded="true" title="Open or close this group" aria-label="Collapse {{ $heading }}" data-group-label="{{ $heading }}"><x-icon name="chevron" /></button>
            <x-icon :name="$groupDepth === 1 ? 'layers' : 'forward'" />
            <strong>{{ $heading }}</strong>
            <span>{{ $count }} {{ Str::plural('item', $count) }}</span>
            <b data-boq-group-total="{{ $groupKey }}" data-boq-money="{{ $amount }}">{{ $money($amount) }}</b>
        </div>
    </td>
</tr>
