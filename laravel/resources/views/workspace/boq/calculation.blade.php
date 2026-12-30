@use('App\Domain\Boq\MeasurementEngine')
@use('App\Domain\Entitlements\PlanPrice')
@php($friendlyCalcScope = \App\Support\FriendlyUrl::ref($scope->url_reference ?? null, $scope->public_id, $scope->name))
@php($friendlyCalcLine = \App\Support\FriendlyUrl::id($item->public_id, $rate->name))
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Measurement & costing', 'description' => $rate->name.' · Rate version '.$rate->version.' · '.$rate->code])
    @slot('pageActions')<a class="button" href="{{ $scope->kind === 'scope' ? route('workspace.boq.show', $friendlyCalcScope) : route('workspace.boq-templates.show', $friendlyCalcScope) }}">Back to scope</a>@endslot
    <x-card title="Pinned catalogue rates" description="These rates come from the item's saved catalogue version.">
        <dl class="company-profile-grid"><div><dt>Material / unit</dt><dd>INR {{ PlanPrice::formatIndian((int) $rate->material_rate_minor) }}</dd></div><div><dt>Labour / unit</dt><dd>INR {{ PlanPrice::formatIndian((int) $rate->labour_rate_minor) }}</dd></div><div><dt>Unit</dt><dd>{{ $rate->unit_name }} ({{ $rate->measurement_type }})</dd></div></dl>
    </x-card>
    @if($canEdit)
    @php($defaults = $current['inputs'] ?? array_intersect_key($workspaceDefaults, array_flip(['markup_percent', 'discount_percent', 'tax_percent'])))
    @php($rows = old('rows', $defaults['rows'] ?? [['L' => '0', 'W' => '0', 'H' => '0', 'Q' => $item->quantity, 'N' => '1']]))
    {{-- Only the calculations that suit the unit, and the one this item was saved with. --}}
    @php($methods = ['manual', $defaults['method'] ?? 'manual', ...(MeasurementEngine::METHODS_BY_TYPE[$rate->measurement_type] ?? MeasurementEngine::METHODS)])
    @php($asksUnitSize = count($methods) > 2 && MeasurementEngine::knownSize($rate->measurement_type, $rate->code) === null)
    <x-card title="Calculate and save" description="Save creates a new immutable calculation version. Previously saved versions remain available below.">
        <form method="post" action="{{ $scope->kind === 'scope' ? route('workspace.boq.calculations.save', [$friendlyCalcScope, $friendlyCalcLine]) : route('workspace.calculations.save', [$friendlyCalcScope, $friendlyCalcLine]) }}" class="stack sales-form-drawer" data-measurement-form>
            @include('workspace.boq.template-controls', ['document' => $scope])
            @if($errors->any())
                <div role="alert"><p>Correct these calculation inputs before saving:</p><ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
            @endif
            <div class="grid">
                <x-lead-select id="costing-method" name="method" label="Measurement method" required>@foreach(['manual' => 'Manual quantity', 'length' => 'Length', 'area_lw' => 'Length × Width', 'area_lh' => 'Length × Height', 'volume' => 'Length × Width × Height', 'formula' => 'Custom formula'] as $value => $label)@continue(! in_array($value, $methods, true))<option value="{{ $value }}" @selected(old('method', $defaults['method'] ?? 'manual') === $value)>{{ $label }}</option>@endforeach</x-lead-select>
                <x-lead-select id="costing-unit" name="dimension_unit" label="Dimension input unit" required>@foreach(['ft','in','m','cm','mm'] as $unit)<option value="{{ $unit }}" @selected(old('dimension_unit', $defaults['dimension_unit'] ?? 'ft') === $unit)>{{ $unit }}</option>@endforeach</x-lead-select>
                <x-input name="formula" label="Custom formula (formula method only)" :value="$defaults['formula'] ?? ''" placeholder="(L * W - Q) * N" maxlength="160" />
                @if($asksUnitSize)<x-input name="custom_unit_to_si" :label="'Size of 1 '.$rate->code.' in '.['length' => 'metres (m)', 'area' => 'square metres (m²)', 'volume' => 'cubic metres (m³)'][$rate->measurement_type]" :value="$defaults['custom_unit_to_si'] ?? ''" inputmode="decimal" maxlength="30" />@endif
            </div>
            <p class="muted">L = length, W = width, H = height in the input unit. Q = manual quantity or deduction in the catalogue unit. N = repeat count. Formula operations: + − × ÷ and parentheses. Added or subtracted values must have matching dimensions.</p>
            <div class="table-scroll" role="region" aria-label="Measurement rows" tabindex="0"><table><thead><tr><th>Length (L)</th><th>Width (W)</th><th>Height (H)</th><th>Manual (Q)</th><th>Repeats (N)</th><th>Action</th></tr></thead><tbody data-measurement-rows>
                @foreach($rows as $index => $row)<tr>@foreach(['L','W','H','Q','N'] as $field)<td><label><span class="muted">{{ $field }}</span><input name="rows[{{ $index }}][{{ $field }}]" value="{{ $row[$field] ?? ($field === 'N' ? '1' : '0') }}" data-measurement-field="{{ $field }}" inputmode="decimal" maxlength="30" required aria-label="Row {{ $index + 1 }} {{ $field }}"></label></td>@endforeach<td><x-button type="button" data-measurement-remove>Remove row</x-button></td></tr>@endforeach
            </tbody></table></div>
            <x-button type="button" data-measurement-add>Add measurement row</x-button>
            <template data-measurement-row-template><tr>@foreach(['L','W','H','Q','N'] as $field)<td><label><span class="muted">{{ $field }}</span><input data-measurement-field="{{ $field }}" value="{{ $field === 'N' ? '1' : '0' }}" inputmode="decimal" maxlength="30" required></label></td>@endforeach<td><x-button type="button" data-measurement-remove>Remove row</x-button></td></tr></template>
            <div class="grid">
                @foreach(['multiplier' => ['Multiplier', '1'], 'waste_percent' => ['Waste % (maximum 50)', bcdiv((string) $rate->default_waste_bps, '100', 2)], 'markup_percent' => ['Markup % (maximum 1000)', '0'], 'discount_percent' => ['Discount % (maximum 100)', '0'], 'tax_percent' => ['Tax % (maximum 100)', '0']] as $field => [$label, $default])
                    <x-input :name="$field" :label="$label" :value="$defaults[$field] ?? $default" inputmode="decimal" maxlength="20" required />
                @endforeach
                <label class="field">Bill waste to the customer<select name="billable_waste"><option value="0" @selected(!old('billable_waste', $defaults['billable_waste'] ?? false))>No — material cost only</option><option value="1" @selected(old('billable_waste', $defaults['billable_waste'] ?? false))>Yes — include in billable quantity</option></select></label>
            </div>
            <p class="muted">Waste increases material consumption; labour cost uses measured quantity. Billable quantity uses both rate components. Markup applies first, then discount, then tax. Quantities round half up to four decimals; monetary components round to paise.</p>
            <div class="row"><x-button primary>Calculate & save version</x-button></div>
        </form>
    </x-card>
    @endif
    @if($current)
        @php($result = $current['result'])
        <x-card :title="'Calculation v'.$current['version']" description="Server-calculated amounts from the saved snapshot.">
            <dl class="company-profile-grid">
                @foreach(['Measured quantity' => $result['measured_quantity'], 'Consumption quantity' => $result['consumption_quantity'], 'Billable quantity' => $result['billable_quantity']] as $label => $value)<div><dt>{{ $label }}</dt><dd>{{ $value }} {{ $result['unit_snapshot']['code'] }}</dd></div>@endforeach
                @foreach(['Material cost' => 'material_cost_minor', 'Labour cost' => 'labour_cost_minor', 'Total cost' => 'cost_minor', 'Before discount' => 'subtotal_minor', 'Discount' => 'discount_minor', 'Taxable amount' => 'taxable_minor', 'Tax' => 'tax_minor', 'Total including tax' => 'total_minor', 'Margin before tax' => 'margin_minor'] as $label => $field)<div><dt>{{ $label }}</dt><dd>{{ $result[$field] < 0 ? '−' : '' }}INR {{ PlanPrice::formatIndian(abs($result[$field])) }}</dd></div>@endforeach
            </dl>
        </x-card>
    @else<x-card title="No current calculation"><p>Save a calculation for this item. Editing the scope's default quantity clears its current calculation; prior versions remain in history.</p></x-card>@endif
    <x-card title="Immutable calculation history" description="Each version preserves its measurement input, unit configuration, rates, costing policy and totals.">
        @forelse($history as $version)<details class="card"><summary class="card-heading">Version {{ $version['version'] }} · {{ $version['created_at'] }} · INR {{ PlanPrice::formatIndian($version['result']['total_minor']) }}</summary><div class="card-body"><p>Method: {{ $version['inputs']['method'] }} · Unit: {{ $version['result']['unit_snapshot']['code'] }} · Catalogue version {{ $version['result']['catalogue_version_number'] }}</p><div class="table-scroll" role="region" aria-label="Version {{ $version['version'] }} calculation details" tabindex="0"><pre>{{ json_encode(['inputs' => $version['inputs'], 'result' => $version['result']], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre></div></div></details>@empty<p>No calculation versions saved.</p>@endforelse
        {{ $history->links() }}
    </x-card>
@endcomponent
