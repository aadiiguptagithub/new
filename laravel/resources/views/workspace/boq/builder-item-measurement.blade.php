@php
    $method = old('measurement.method', $inputs['method'] ?? 'manual');
    $rows = old('measurement.rows', $inputs['rows'] ?? [['Q' => $editorLine['quantity'] ?? '1', 'N' => '1']]);
    $hasWastageOverride = (bool) old('measurement.billable_waste', $inputs['billable_waste'] ?? false);
@endphp
<section class="stack boq-editor-card" data-boq-takeoff>
    <div class="boq-editor-step-head">
        <span class="boq-editor-step-num">2</span>
        <div>
            <h3>Quantity &amp; dimensions</h3>
            <small class="muted">Enter direct quantity (e.g. 85 sqft) or switch to Length × Width measurement.</small>
        </div>
    </div>

    <fieldset class="boq-editor-modes" aria-label="Measurement mode" aria-describedby="boq-mode-help">
        <label><input type="radio" name="boq_measurement_mode" value="manual" @checked($method === 'manual')><span><strong>Direct Quantity</strong><small>Enter total sqft / rft / nos</small></span></label>
        <label><input type="radio" name="boq_measurement_mode" value="advanced" @checked($method !== 'manual')><span><strong>Dimensions (L × W / H)</strong><small>Auto-calculate from feet / metres</small></span></label>
    </fieldset>
    <p class="boq-editor-help" id="boq-mode-help" data-boq-mode-help hidden></p>

    <div class="form-grid" data-boq-advanced @if($method === 'manual') hidden @endif>
        <x-lead-select id="boq-editor-method" name="measurement[method]" label="Calculation formula" required>
            @foreach(['manual' => 'Direct Quantity', 'length' => 'Length (L)', 'area_lw' => 'Area (Length × Width)',
                'area_lh' => 'Wall Area (Length × Height)', 'volume' => 'Volume (L × W × H)', 'formula' => 'Custom formula'] as $value => $label)
                <option value="{{ $value }}" @selected($method === $value) @if($value === 'manual') hidden @endif>{{ $label }}</option>
            @endforeach
        </x-lead-select>
        <x-lead-select id="boq-editor-dimension" name="measurement[dimension_unit]" label="Dimension unit" required>
            @foreach(['ft' => 'Feet (ft)', 'in' => 'Inches (in)', 'm' => 'Metres (m)', 'cm' => 'Centimetres (cm)', 'mm' => 'Millimetres (mm)'] as $dimensionUnit => $dimLabel)
                <option value="{{ $dimensionUnit }}" @selected(old('measurement.dimension_unit', $inputs['dimension_unit'] ?? 'ft') === $dimensionUnit)>{{ $dimLabel }}</option>
            @endforeach
        </x-lead-select>
        <div data-boq-formula-field @if($method !== 'formula') hidden @endif>
            <x-input name="measurement[formula]" id="boq-item-formula" label="Custom formula" placeholder="L * W * N" autocomplete="off" required :disabled="$method !== 'formula'"
                :value="old('measurement.formula', $inputs['formula'] ?? '')" maxlength="160" aria-describedby="boq-formula-help" />
            <small class="muted" id="boq-formula-help">L, W, H are the sizes and N the repeats. Use + - * / and brackets. To take away an opening, write - Q and enter its size in Quantity.</small>
        </div>
        <div data-boq-size-field hidden>
            <x-input name="measurement[custom_unit_to_si]" id="boq-item-unit-factor" label="Size of 1 unit" required disabled
                :value="old('measurement.custom_unit_to_si', $inputs['custom_unit_to_si'] ?? '')" inputmode="decimal" maxlength="30" aria-describedby="boq-size-help" />
            <small class="muted" id="boq-size-help" data-boq-size-help></small>
        </div>
    </div>

    <div class="stack" data-boq-item-rows>
        @foreach($rows as $index => $row)
            @include('workspace.boq.builder-item-measurement-row')
        @endforeach
    </div>
    <template data-boq-item-row-template>
        @include('workspace.boq.builder-item-measurement-row', ['index' => 0, 'row' => []])
    </template>
    <div data-boq-row-tools><x-button type="button" data-boq-item-row-add>+ Add another measurement row</x-button></div>
    <div data-boq-multiplier>
        <x-input name="measurement[multiplier]" id="boq-item-multiplier" label="Multiplier"
            :value="$plain(old('measurement.multiplier', $inputs['multiplier'] ?? '1'))" inputmode="decimal" required />
    </div>

    <dl class="boq-editor-quantities">
        <div data-boq-measured-row @if($method === 'manual') hidden @endif><dt>Measured quantity</dt><dd><output data-boq-measured>—</output></dd></div>
        <div class="boq-editor-billable"><dt>Client billable quantity</dt><dd><output data-boq-billable>—</output></dd></div>
        <div class="boq-purchase-sub"><dt>Material purchase (incl. wastage)</dt><dd><output data-boq-purchase>—</output></dd></div>
    </dl>

    <details class="boq-optional-details" @if($hasWastageOverride) open @endif>
        <summary>Material wastage settings (optional)</summary>
        <div class="stack boq-optional-body">
            <x-input name="measurement[waste_percent]" id="boq-item-waste" label="Material wastage (%)"
                :value="$plain(old('measurement.waste_percent', $inputs['waste_percent'] ?? bcdiv((string) ($editorLine['default_waste_bps'] ?? 0), '100', 2)))" inputmode="decimal" required />
            <input type="hidden" name="measurement[billable_waste]" value="0">
            <label class="row"><input name="measurement[billable_waste]" type="checkbox" value="1" @checked(old('measurement.billable_waste', $inputs['billable_waste'] ?? false))> Include wastage in client billing</label>
        </div>
    </details>
</section>
