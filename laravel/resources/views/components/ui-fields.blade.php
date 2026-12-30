@props(['fields', 'prefix' => 'preview'])
<div class="form-grid">
@foreach($fields as $index => $field)
    @php($id = $prefix.'-'.$index)
    <div class="field {{ in_array($field['type'], ['textarea', 'file']) ? 'field-wide' : '' }}">
        <label for="{{ $id }}">{{ $field['label'] }}</label>
        @if($field['type'] === 'textarea')<textarea id="{{ $id }}" rows="4" placeholder="{{ $field['label'] }}"></textarea>
        @elseif($field['type'] === 'select')<select id="{{ $id }}"><option value="">Choose {{ strtolower($field['label']) }}</option>@foreach($field['options'] as $option)<option>{{ $option }}</option>@endforeach</select>
        @elseif(in_array($field['type'], ['password', 'file']))<input id="{{ $id }}" type="{{ $field['type'] }}" disabled aria-describedby="{{ $id }}-help"><small class="muted" id="{{ $id }}-help">Available when this section’s backend is connected.</small>
        @elseif($field['type'] === 'checkbox')<input id="{{ $id }}" type="checkbox" class="preview-checkbox">
        @else<input id="{{ $id }}" type="{{ $field['type'] }}" @if($field['type'] === 'color') value="#e96508" @else placeholder="{{ $field['label'] }}" @endif>
        @endif
    </div>
@endforeach
</div>
