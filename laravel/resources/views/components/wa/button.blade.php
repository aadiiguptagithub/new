@props(['variant' => 'outline', 'size' => 'md', 'href' => null, 'icon' => null, 'type' => 'button'])
@php($classes = ['wa-btn', 'wa-btn-'.$variant, 'wa-btn-'.$size => $size !== 'md'])
@if($href)<a href="{{ $href }}" {{ $attributes->class($classes) }}>@if($icon)<x-icon :name="$icon" />@endif{{ $slot }}</a>@else<button type="{{ $type }}" {{ $attributes->class($classes) }}>@if($icon)<x-icon :name="$icon" />@endif{{ $slot }}</button>@endif
