{{-- One question of an enquiry form. In a wizard ("cards") up to eight choices are cards instead of a dropdown. --}}
@props(['field', 'cards' => false, 'value' => '', 'invalid' => false, 'preview' => false])
@php($required = $field['required'] && ! $preview)
@if($cards && $field['type'] === 'select' && count($field['options']) <= 8)
    <fieldset class="pw-field">
        <legend>{{ $field['label'] }}@if($field['required']) *@endif</legend>
        <div class="pw-choices">
            @foreach($field['options'] as $option)
                <label class="pw-choice"><input type="radio" name="answers[{{ $field['key'] }}]" value="{{ $option }}" @checked($value === (string) $option) @required($required)><span>{{ $option }}</span></label>
            @endforeach
        </div>
    </fieldset>
@else
    <label class="pw-field">{{ $field['label'] }}@if($field['required']) *@endif
        @if($field['type'] === 'textarea')
            <textarea class="pw-control" name="answers[{{ $field['key'] }}]" rows="3" maxlength="4000" @required($required) @if($invalid) aria-invalid="true" @endif>{{ $value }}</textarea>
        @elseif($field['type'] === 'select')
            <select class="pw-control" name="answers[{{ $field['key'] }}]" @required($required) @if($invalid) aria-invalid="true" @endif>
                <option value="">Select an option</option>
                @foreach($field['options'] as $option)
                    <option value="{{ $option }}" @selected($value === (string) $option)>{{ $option }}</option>
                @endforeach
            </select>
        @else
            <input class="pw-control" type="{{ in_array($field['type'], ['number', 'date'], true) ? $field['type'] : 'text' }}" name="answers[{{ $field['key'] }}]" maxlength="250" @if($field['type'] === 'number') step="any" min="0" inputmode="decimal" @endif value="{{ $value }}" @required($required) @if($invalid) aria-invalid="true" @endif>
        @endif
    </label>
@endif
