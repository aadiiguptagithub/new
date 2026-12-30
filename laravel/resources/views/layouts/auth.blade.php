@php($titleSuffix = ($branding['title_suffix'] ?? '') !== '' ? $branding['title_suffix'] : ($platformBrand ?? 'Atelier BOQ'))
@php($authFaviconHref = ! empty($branding['favicon_path']) ? route($panel->value.'.brand.asset', 'favicon').'?v='.($branding['asset_v'] ?? 1) : asset('favicon.png'))
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light"><title>{{ $title }} · {{ $titleSuffix }}</title>
    <link rel="icon" href="{{ $authFaviconHref }}">
    <x-assets />
</head><body><x-icon-sprite /><a class="skip-link" href="#main">Skip to content</a>@php($platformAccess = $panel === App\Domain\Identity\Panel::Platform)
<div class="auth-page studio-access">
    <aside class="studio-scene" aria-label="{{ $platformBrand }}">
        <img src="{{ asset('images/atelier-studio.jpg') }}" alt="" fetchpriority="high">
        <div class="studio-caption">
            <p>{{ $platformBrand }} · {{ $platformAccess ? 'Operations' : 'Interior costing' }}</p>
            <h2>{{ $platformAccess ? 'Every studio, one clear view.' : 'From floor plan to final quote.' }}</h2>
            <p>{{ $platformAccess ? 'Manage studio subscriptions, review billing and resolve support requests.' : 'Build room-by-room estimates, check your margins and share quotations with clients.' }}</p>
        </div>
    </aside>
    <main class="auth-content" id="main">
        <div class="auth-box">
            <div class="studio-brand">
                @if(!empty($branding['logo_path']))
                    <img class="studio-wordmark" src="{{ route($panel->value.'.brand.asset', 'logo') }}?v={{ $branding['asset_v'] ?? 1 }}" alt="{{ $platformBrand ?? 'Atelier BOQ' }}">
                @else
                    <img src="{{ asset('images/atelier-favicon.png') }}" alt="">
                    <strong>{{ $platformBrand ?? 'Atelier BOQ' }}</strong>
                @endif
                <a class="studio-home" href="{{ route('website.home') }}">
                    <svg width="22" height="16" viewBox="0 0 22 16" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M21 8H1.5m4-4-4 4 4 4"/>
                    </svg>
                    Back to website
                </a>
            </div>
            <header class="studio-title">
                <span class="eyebrow">{{ $panel->label() }}</span>
                <h1>{{ $title }}</h1>
                <p class="muted">{{ $description }}</p>
            </header>
            <x-feedback />
            {{ $slot }}
            @if($platformAccess)<p class="auth-footer">Platform access is by invitation only.</p>@endif
            <x-platform-legal-links :branding="$branding" />
        </div>
    </main>
</div>
</body></html>
