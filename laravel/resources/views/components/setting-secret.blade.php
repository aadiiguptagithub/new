@props(['name', 'label', 'configured'])

<div class="field">
    <label for="setting-{{ $name }}">{{ $label }}</label>
    <input name="{{ $name }}" id="setting-{{ $name }}" type="password" autocomplete="new-password" maxlength="512" @error($name) aria-invalid="true" aria-describedby="setting-{{ $name }}-error" @enderror placeholder="{{ in_array($name, $configured, true) ? 'Saved · leave blank to keep' : 'Enter a secret' }}">
    @error($name)<p class="field-error" id="setting-{{ $name }}-error">{{ $message }}</p>@enderror
</div>
