@props(['name' => 'grid'])
<svg {{ $attributes->class('icon') }} viewBox="0 0 24 24" aria-hidden="true" focusable="false">@if($__env->shared('atelierIconSprite') === true)<use href="#i-{{ \App\Support\Icons::known((string) $name) }}"/>@else{!! \App\Support\Icons::svgBody((string) $name) !!}@endif</svg>
