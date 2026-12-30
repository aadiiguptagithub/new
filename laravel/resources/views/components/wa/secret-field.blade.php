{{-- The input has no name on purpose, so no form can submit it by accident. data-wa-name matches the API field. --}}
@props(['id', 'label', 'hint' => null, 'error' => null, 'disabled' => false, 'rule' => null])
@php($describedBy = trim(($error ? $id.'-error ' : '').($hint ? $id.'-hint' : '')))
<div class="wa-field" data-wa-field>
    <label for="{{ $id }}">{{ $label }}</label>
    <div class="wa-joined"><input id="{{ $id }}" type="password" autocomplete="new-password" spellcheck="false" autocapitalize="off" maxlength="512" data-wa-secret @if($rule) data-wa-rule="{{ $rule }}" @endif @if($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif @if($error) aria-invalid="true" @endif @disabled($disabled) {{ $attributes }}><x-wa.button size="icon" icon="eye" data-wa-reveal="{{ $id }}" aria-label="Show {{ $label }}" aria-pressed="false" :disabled="$disabled" /></div>
    @if($error)<p class="wa-error" id="{{ $id }}-error">{{ $error }}</p>@endif
    @if($hint)<p class="wa-hint" id="{{ $id }}-hint">{{ $hint }}</p>@endif
</div>
