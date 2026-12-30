@php
    $noteFields = ($excludeAddress ?? false)
        ? ['internal_notes' => ['Internal notes', 4000]]
        : ['property_address' => ['Property address', 1000], 'internal_notes' => ['Internal notes', 4000]];
@endphp
@foreach($noteFields as $key => [$label, $limit])
    <div class="field">
        <label for="{{ $prefix }}-{{ $key }}">{{ $label }}</label>
        <textarea id="{{ $prefix }}-{{ $key }}" name="intake[{{ $key }}]" rows="2" maxlength="{{ $limit }}"
            @error('intake.'.$key) aria-invalid="true" aria-describedby="{{ $prefix }}-{{ $key }}-error" @enderror>{{ old('intake.'.$key, $intake[$key] ?? '') }}</textarea>
        @error('intake.'.$key)<p class="field-error" id="{{ $prefix }}-{{ $key }}-error">{{ $message }}</p>@enderror
    </div>
@endforeach
<input type="hidden" name="intake[contact_permission]" value="">
<label class="sales-intake-check">
    <input type="checkbox" name="intake[contact_permission]" value="recorded"
        @checked(old('intake.contact_permission', $intake['contact_permission'] ?? '') === 'recorded')>
    Customer permission to contact has been recorded
</label>
@error('intake.contact_permission')<p class="field-error">{{ $message }}</p>@enderror
