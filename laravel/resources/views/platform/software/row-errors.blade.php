@foreach($keys as $key)
    @error($key)<p class="field-error" role="alert">{{ $message }}</p>@enderror
@endforeach
