{{-- fresh: this field's form is not the one that came back refused (several forms on a page can share field names), so it shows neither the old input nor the message. --}}
@props(['revealable' => false, 'name', 'label', 'type' => 'text', 'autocomplete' => null, 'id' => null, 'errorKey' => null, 'value' => '', 'fresh' => false])
@php($fieldId = $id ?? $name)
@php($fieldErrorKey = $fresh ? '__fresh__' : ($errorKey ?? $name))
<div class="field">
    <label for="{{ $fieldId }}">{{ $label }}</label>
    @if($revealable && $type === 'password')
        <div class="password-control">
    @endif
    <input id="{{ $fieldId }}" name="{{ $name }}" type="{{ $type }}" autocomplete="{{ $autocomplete }}"
        @if($type !== 'password') value="{{ $fresh ? $value : old($name, $value) }}" @endif
        @error($fieldErrorKey) aria-invalid="true" aria-describedby="{{ $fieldId }}-error" @enderror {{ $attributes }}>
    @if($revealable && $type === 'password')
            <button type="button" class="password-eye" hidden aria-controls="{{ $fieldId }}" title="Show or hide password" aria-label="Show password">
                <x-icon name="eye" />
            </button>
        </div>
    @endif
    @error($fieldErrorKey)<p class="field-error" id="{{ $fieldId }}-error">{{ $message }}</p>@enderror
</div>
