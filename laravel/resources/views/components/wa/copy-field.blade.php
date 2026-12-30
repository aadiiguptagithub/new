@props(['id', 'label', 'value', 'hint' => null])
<div class="wa-field">
    <label for="{{ $id }}">{{ $label }}</label>
    <div class="wa-joined"><input id="{{ $id }}" type="text" value="{{ $value }}" readonly @if($hint) aria-describedby="{{ $id }}-hint" @endif><x-wa.button data-copy-text="{{ $value }}" aria-live="polite" :disabled="$value === ''" icon="copy">Copy<span class="sr-only"> {{ $label }}</span></x-wa.button></div>
    @if($hint)<p class="wa-hint" id="{{ $id }}-hint">{{ $hint }}</p>@endif
</div>
