@props(['panel' => null])
{{-- Both shared and panel styles are render blocking. --}}
@unless(app(Illuminate\Foundation\Vite::class)->isRunningHot())
    <link rel="preload" href="{{ Vite::asset('node_modules/@fontsource-variable/outfit/files/outfit-latin-wght-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
@endunless
@php($styles = match ($panel) {
    'workspace' => ['resources/css/workspace-panel.css'],
    'platform' => ['resources/css/platform-reference.css'],
    default => [],
})
@vite(['resources/css/app.css', ...$styles, 'resources/js/app.js'])
