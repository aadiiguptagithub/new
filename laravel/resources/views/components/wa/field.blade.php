{{-- Text input, select or textarea with a label. The name matches the API field, so its error lands here. --}}
@props(['id', 'label', 'hint' => null, 'as' => 'input', 'rule' => null, 'value' => '', 'optional' => false])
@php($described = $hint ? $id.'-hint' : null)
<div class="wa-field" data-wa-field>
    <label for="{{ $id }}">{{ $label }}@if($optional)<span> Optional</span>@endif</label>
    @if($as === 'select')<select id="{{ $id }}" @if($rule) data-wa-rule="{{ $rule }}" @endif {{ $attributes->merge(['aria-describedby' => $described]) }}>{{ $slot }}</select>
    @elseif($as === 'textarea')<textarea id="{{ $id }}" @if($rule) data-wa-rule="{{ $rule }}" @endif {{ $attributes->merge(['aria-describedby' => $described, 'rows' => 4]) }}>{{ $value }}</textarea>
    @else<input id="{{ $id }}" value="{{ $value }}" autocomplete="off" @if($rule) data-wa-rule="{{ $rule }}" @endif {{ $attributes->merge(['type' => 'text', 'aria-describedby' => $described]) }}>@endif
    @if($hint)<p class="wa-hint" id="{{ $id }}-hint">{{ $hint }}</p>@endif
</div>
