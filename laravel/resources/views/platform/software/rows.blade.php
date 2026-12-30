{{-- One list of the form: its saved rows, an "Add" button and the empty row the button copies. --}}
@php($rows = old('form') === 'software' ? \App\Http\Requests\SaveSoftwareRequest::filledRows($key, old($key)) : ($product->{$key} ?? []))
<div class="repeat" data-repeat data-repeat-max="{{ \App\Http\Requests\SaveSoftwareRequest::MAX_ROWS[$key] }}">
    <div class="repeat-list" data-repeat-list>
        @foreach($rows as $i => $row)
            @include($partial, ['i' => $i, 'row' => is_array($row) ? $row : []])
        @endforeach
    </div>
    @error($key)<p class="field-error" role="alert">{{ $message }}</p>@enderror
    <button type="button" class="button" data-repeat-add><x-icon name="add" />{{ $add }}</button>
    <template data-repeat-template>@include($partial, ['i' => '__ROW__', 'row' => []])</template>
</div>
