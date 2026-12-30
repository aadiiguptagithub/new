<form id="rate-add-{{ $item->public_id }}" class="{{ $room ? '' : 'stack' }}" method="post"
    action="{{ route('workspace.boq-templates.mutate', array_filter([$scope->public_id, 'line', 'catalogue' => 1, 'from_rate_catalogue' => request()->routeIs('workspace.catalogue.index') ? 1 : null])) }}" data-submit-once>
    @csrf
    <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
    <input type="hidden" name="revision" value="{{ $scope->revision }}">
    <input type="hidden" name="catalogue_version" value="{{ $rate->public_id }}">
    @if($room)
        <input type="hidden" name="group" value="{{ $room->public_id }}">
        <input type="hidden" name="quantity" value="1">
        <x-button primary><x-icon name="add" />Add</x-button>
    @else
        <x-lead-select :id="'rate-room-'.$item->public_id" name="group" label="Project room" required>
            <option value="">Choose room</option>
            @foreach($rooms as $option)
                <option value="{{ $option->public_id }}">{{ $option->name }}</option>
            @endforeach
        </x-lead-select>
        <x-input :id="'rate-quantity-'.$item->public_id" name="quantity" label="Quantity" value="1" inputmode="decimal" required />
    @endif
</form>
