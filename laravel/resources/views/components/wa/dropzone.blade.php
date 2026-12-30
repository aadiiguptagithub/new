{{-- The page script sends the file. data-wa-name on the input matches the API field, so its error lands here. --}}
@props(['id', 'label', 'hint', 'accept', 'maxMb' => 5, 'error' => null, 'disabled' => false, 'field' => null])
<div class="wa-dropzone" data-wa-dropzone data-max-mb="{{ $maxMb }}">
    <input class="sr-only" type="file" @if($field) data-wa-name="{{ $field }}" @endif id="{{ $id }}" accept="{{ $accept }}" aria-describedby="{{ $id }}-hint {{ $id }}-error" @if($error) aria-invalid="true" @endif @disabled($disabled)>
    <label class="wa-drop-target" for="{{ $id }}" data-wa-drop-target>
        <x-icon name="attach" />
        <span><strong>{{ $label }}</strong><span class="wa-hint" id="{{ $id }}-hint" data-wa-drop-hint>{{ $hint }}</span></span>
    </label>
    <div class="wa-drop-file" data-wa-drop-file hidden>
        <img alt="" data-wa-drop-image hidden>
        <x-icon name="file" data-wa-drop-icon />
        <p><strong data-wa-drop-name></strong><span class="wa-hint" data-wa-drop-size></span></p>
        <x-wa.button size="sm" data-wa-drop-remove>Remove</x-wa.button>
    </div>
    <p class="wa-error" id="{{ $id }}-error" role="alert" data-wa-drop-error>{{ $error }}</p>
</div>
