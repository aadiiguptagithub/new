@props(['primary' => false, 'type' => 'submit'])
{{-- A button with only an icon shows its name on hover. The name is escaped already, like every attribute of a component. --}}
@php($hint = str_contains((string) $attributes->get('class'), 'button-icon') && ! $attributes->has('title') ? $attributes->get('aria-label') : null)
<button type="{{ $type }}" {{ $attributes->class(['button', 'button-primary' => $primary])->merge(array_filter(['title' => $hint]), false) }}>{{ $slot }}</button>
