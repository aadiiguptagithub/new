@props(['id', 'label'])
<x-wa.button variant="ghost" size="icon" icon="more" popovertarget="{{ $id }}" aria-label="{{ $label }}" />
<div class="wa-menu" id="{{ $id }}" popover data-wa-menu>{{ $slot }}</div>
