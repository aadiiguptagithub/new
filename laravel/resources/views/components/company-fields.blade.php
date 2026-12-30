@props(['company' => [], 'onboarding' => false])

<div class="form-grid">
    <x-input name="name" label="Company name *" :value="$company['name'] ?? ''" required maxlength="160" />
    <label class="field">Business type<select name="business_type"><option value="">Select business type</option>
        @foreach(['interior-design' => 'Interior design studio', 'architect' => 'Architect', 'contractor' => 'Contractor', 'construction' => 'Construction company', 'other' => 'Other'] as $value => $label)
            <option value="{{ $value }}" @selected(old('business_type', $company['business_type'] ?? null) === $value)>{{ $label }}</option>
        @endforeach
    </select>@error('business_type')<span class="field-error">{{ $message }}</span>@enderror</label>
    <x-input name="contact_name" label="Owner or primary contact *" :value="$company['contact_name'] ?? ''" required maxlength="100" />
    <x-input name="contact_email" label="Owner email / login ID *" type="email" :value="$company['contact_email'] ?? ''" required maxlength="254" />
    <x-input name="phone" label="Phone" type="tel" :value="$company['phone'] ?? ''" maxlength="32" />
    <x-input name="city" label="City" :value="$company['city'] ?? ''" maxlength="100" />
</div>
<label class="field">Business address<textarea name="business_address" rows="2" maxlength="500">{{ old('business_address', $company['business_address'] ?? '') }}</textarea>@error('business_address')<span class="field-error">{{ $message }}</span>@enderror</label>
@if(! $onboarding)
    <div class="form-grid">@include('platform.companies.business-fields')</div>
@endif
