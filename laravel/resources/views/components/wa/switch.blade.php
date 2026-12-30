@props(['id', 'label', 'hint' => null, 'checked' => false])
<label class="wa-switch" for="{{ $id }}"><span><strong>{{ $label }}</strong>@if($hint)<span class="wa-hint">{{ $hint }}</span>@endif</span><input type="checkbox" role="switch" id="{{ $id }}" @checked($checked) {{ $attributes }}></label>
