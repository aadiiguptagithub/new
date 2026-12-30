<ol data-scope-order class="template-order-list">
    @foreach($rows as $row)
        <li class="template-order-row">
            <input type="hidden" name="order[]" value="{{ $row->public_id }}">
            <div class="template-order-item">
                <span class="template-order-index" aria-hidden="true"></span>
                <strong>{{ $row->name }}</strong>
            </div>
            <div class="template-order-controls">
                <x-button type="button" class="template-move-btn" data-scope-move="up" :aria-label="'Move '.$row->name.' up'"><x-icon name="up" class="icon-inline" /> Up</x-button>
                <x-button type="button" class="template-move-btn" data-scope-move="down" :aria-label="'Move '.$row->name.' down'"><x-icon name="down" class="icon-inline" /> Down</x-button>
            </div>
        </li>
    @endforeach
</ol>
