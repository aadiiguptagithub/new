@props(['id', 'name', 'label', 'error' => null])
<div {{ $attributes->only(['class', 'hidden', 'data-call-template'])->class('field') }}>
    <label for="{{ $id }}">{{ $label }}</label>
    <select id="{{ $id }}" name="{{ $name }}" {{ $attributes->except(['class', 'hidden', 'data-call-template']) }}
        @if($error) aria-invalid="true" aria-describedby="{{ $id }}-error" @endif>
        {{ $slot }}
    </select>
    @if($error)<p class="field-error" id="{{ $id }}-error">{{ $error }}</p>@endif
</div>