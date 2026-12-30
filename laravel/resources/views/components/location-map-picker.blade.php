@props([
    'id' => 'visit-location',
    'name' => 'location',
    'label' => 'Site address',
    'value' => '',
    'placeholder' => 'Enter full site address, area & landmark…',
    'required' => true,
    'disabled' => false,
    'inputAttr' => null,
])
<div class="field">
    <label for="{{ $id }}">{{ $label }}@if($required) <span aria-hidden="true">*</span>@endif</label>
    <input
        id="{{ $id }}"
        name="{{ $name }}"
        type="text"
        value="{{ $value }}"
        maxlength="255"
        placeholder="{{ $placeholder }}"
        autocomplete="street-address"
        @if($inputAttr) {{ $inputAttr }} @endif
        @if($required) required @endif
        @disabled($disabled)
    >
</div>
