@props(['plan' => null, 'revision' => null, 'form'])
@csrf
<input type="hidden" name="request_key" value="{{ old('form') === $form ? old('request_key') : (string) Illuminate\Support\Str::uuid() }}">
<input type="hidden" name="form" value="{{ $form }}">
@if($revision !== null || $plan)<input type="hidden" name="revision" value="{{ $revision ?? $plan->revision }}">@endif
