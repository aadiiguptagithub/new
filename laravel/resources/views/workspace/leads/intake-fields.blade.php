@use('App\Domain\Crm\LeadIntake')
<div class="form-grid">
    @foreach(\Illuminate\Support\Arr::except(LeadIntake::LABELS, $excludedFields ?? []) as $key => $label)
        <x-input :id="$prefix.'-'.$key" :name="'intake['.$key.']'" :label="$label" :error-key="'intake.'.$key"
            :type="match ($key) { 'website_page' => 'url', 'whatsapp' => 'tel', default => 'text' }"
            :inputmode="in_array($key, ['property_area', 'budget'], true) ? 'decimal' : null"
            :value="old('intake.'.$key, $intake[$key] ?? '')" />
    @endforeach
    <x-lead-select :id="$prefix.'-traffic'" name="intake[traffic]" label="Traffic type" :error="$errors->first('intake.traffic')">
        <option value="">Not captured</option>
        @foreach(['paid' => 'Paid', 'organic' => 'Organic', 'unknown' => 'Unknown'] as $key => $label)
            <option value="{{ $key }}" @selected(old('intake.traffic', $intake['traffic'] ?? '') === $key)>{{ $label }}</option>
        @endforeach
    </x-lead-select>
</div>
