<x-input name="gstin" label="GSTIN (if applicable)" :value="$company['gstin'] ?? ''" maxlength="15" />
<x-input name="registration_reference" label="Registration reference" :value="$company['registration_reference'] ?? ''" maxlength="100" />
<label class="field field-wide">Onboarding notes<textarea name="onboarding_notes" rows="3" maxlength="2000">{{ old('onboarding_notes', $company['onboarding_notes'] ?? '') }}</textarea>@error('onboarding_notes')<span class="field-error">{{ $message }}</span>@enderror</label>
