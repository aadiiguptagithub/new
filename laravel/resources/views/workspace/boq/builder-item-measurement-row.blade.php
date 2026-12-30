<fieldset class="boq-editor-measurement-row">
    <legend>Measurement {{ $index + 1 }}</legend>
    <div class="form-grid">
        @foreach(['L' => 'Length', 'W' => 'Width', 'H' => 'Height', 'Q' => 'Quantity', 'N' => 'Repeats'] as $field => $label)
            @php($size = $plain($row[$field] ?? ($field === 'N' ? '1' : '')))
            <label class="field" data-boq-measurement-cell="{{ $field }}"><span data-boq-size-label="{{ $label }}">{{ $label }}</span>
                <input name="measurement[rows][{{ $index }}][{{ $field }}]" value="{{ $field !== 'N' && $size === '0' ? '' : $size }}"
                    data-boq-measurement-field="{{ $field }}" inputmode="decimal" autocomplete="off" maxlength="30" required>
            </label>
        @endforeach
    </div>
    <x-button type="button" data-boq-item-row-remove>Remove row</x-button>
</fieldset>
