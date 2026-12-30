@php($titleSuffix = ($branding['title_suffix'] ?? '') !== '' ? $branding['title_suffix'] : ($platformBrand ?? 'Atelier BOQ'))
@php($landing = $landing ?? false)
<!doctype html>
<html lang="en" @if($landing) class="light" @endif>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="{{ $description }}">
    <title>{{ $title }}{{ $landing ? ' | '.$brand : ' · '.$titleSuffix }}</title>
    @php($websiteFaviconHref = $landing ? asset('site/images/branding/logo.jpg') : (! empty($branding['favicon_path']) ? route('website.brand.asset', 'favicon').'?v='.($branding['asset_v'] ?? 1) : asset('favicon.png')))
    <link rel="icon" href="{{ $websiteFaviconHref }}">
    @if($landing)
        @unless(app(Illuminate\Foundation\Vite::class)->isRunningHot())
            <link rel="preload" href="{{ Vite::asset('node_modules/@fontsource-variable/outfit/files/outfit-latin-wght-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
        @endunless
        @vite(['resources/css/website.css', 'resources/js/website.js'])
    @else
        <x-assets />
    @endif
</head>
@if($landing)
{{-- The public website: Home, Features, Integrations, Pricing and the software pages. --}}
<body class="min-h-screen w-full overflow-x-clip bg-background font-sans antialiased text-foreground" data-ws-page="{{ $page }}">
    <a class="ws-skip" href="#main">Skip to content</a>
    <div class="min-h-screen w-full overflow-x-clip bg-background text-foreground flex flex-col antialiased relative">
        @include('website.partials.header')
        <main id="main" class="flex-1 w-full pb-16 sm:pb-0">
            {{ $slot }}
        </main>
    </div>

    @if(session('website_contact'))
        <p class="ws-flash" role="status" data-ws-flash>{{ session('website_contact') }}</p>
    @elseif($errors->any())
        <p class="ws-flash is-error" role="alert" data-ws-flash>{{ $errors->first() }}</p>
    @endif

    @include('website.partials.contact-modal')
    @include('website.partials.contact-dock')

    <nav class="mobile-bottom-bar" aria-label="Mobile quick navigation">
        <a class="mobile-bottom-item @if($page === 'home') is-active @endif" href="{{ $site['urls']['home'] }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V20a1 1 0 0 0 1 1h4.5v-6h3V21H18a1 1 0 0 0 1-1V9.5"/></svg><span>Home</span></a>
        <a class="mobile-bottom-item @if($page === 'features') is-active @endif" href="{{ $site['urls']['features'] }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 2 9 4.5-9 4.5L3 6.5 12 2Z"/><path d="m3 12 9 4.5 9-4.5"/><path d="m3 17.5 9 4.5 9-4.5"/></svg><span>Features</span></a>
        <a class="mobile-bottom-item @if($page === 'pricing') is-active @endif" href="{{ $site['urls']['pricing'] }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12.586 2.586A2 2 0 0 0 11.172 2H4a2 2 0 0 0-2 2v7.172a2 2 0 0 0 .586 1.414l8.704 8.704a2.426 2.426 0 0 0 3.42 0l6.58-6.58a2.426 2.426 0 0 0 0-3.42z"/><circle cx="7.5" cy="7.5" r="1" fill="currentColor"/></svg><span>Pricing</span></a>
        <a class="mobile-bottom-item @if($page === 'integrations') is-active @endif" href="{{ $site['urls']['integrations'] }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/></svg><span>Integrations</span></a>
        <a class="mobile-bottom-item @if($page === 'software') is-active @endif" href="{{ $site['urls']['software'] }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/></svg><span>Software</span></a>
        <a class="mobile-bottom-item" href="#contact" data-ws-contact><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><polygon points="10 8.5 16 12 10 15.5 10 8.5" fill="currentColor" stroke="none"/></svg><span>Demo</span></a>
    </nav>
</body>
@else
<body>
    <a class="skip-link" href="#main">Skip to content</a>
    <header class="topbar">
        <a href="{{ route('website.home') }}"><strong>{{ $platformBrand }}</strong></a>
        <nav aria-label="Site navigation" class="row"><a href="{{ app(App\Domain\Platform\Actions\SoftwareCatalog::class)->workspacePricingPage() }}">Plans</a><a href="{{ route('workspace.login') }}">Customer sign in</a></nav>
    </header>
    <main id="main" class="content stack">
        <section class="page-heading"><div><h1>{{ $title }}</h1><p class="muted">{{ $description }}</p></div></section>
        <x-feedback />
        {{ $slot }}
        <x-platform-legal-links :branding="$branding" />
    </main>
</body>
@endif
</html>
