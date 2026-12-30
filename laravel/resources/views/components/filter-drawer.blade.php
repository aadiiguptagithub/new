@props(['id', 'title' => 'Filters', 'action', 'groups', 'filters' => [], 'hiddenInputs' => [], 'optionsUrl' => null, 'class' => ''])
<dialog class="{{ trim('drawer filter-drawer '.$class) }}" id="{{ $id }}" aria-labelledby="{{ $id }}-title" closedby="any" data-filter-dialog>
    <form method="get" action="{{ $action }}" data-filter-form @if($optionsUrl) data-filter-options-url="{{ $optionsUrl }}" @endif>
        @foreach($hiddenInputs as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
        <header class="drawer-heading"><div><h2 id="{{ $id }}-title">{{ $title }}</h2><p class="muted">Choose filters, then apply.</p></div><x-button type="button" data-dialog-close aria-label="Close filters"><x-icon name="close" /></x-button></header>
        <div class="drawer-body">
        {{ $slot }}
        @foreach($groups as $group)
        @include('components.filter-chip-group')
        @endforeach
        @if($optionsUrl)<p role="status" data-filter-options-status></p>@endif
        </div>
        <footer class="drawer-footer"><button class="button" type="button" data-filter-clear>Clear filters</button><div class="row"><x-button type="button" data-dialog-close>Cancel</x-button><x-button :primary="true">Apply filters</x-button></div></footer>
    </form>
</dialog>
