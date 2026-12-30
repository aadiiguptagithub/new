@if($panel->value === 'workspace')
    @include('layouts.workspace-panel')
@else
@php($titleSuffix = ($branding['title_suffix'] ?? '') !== '' ? $branding['title_suffix'] : ($platformBrand ?? 'Atelier BOQ'))
@php($rawPlatformTheme = (string) ($branding['brand_theme'] ?? 'navy'))
@php($platformClientTheme = \App\Domain\Tenancy\ClientTheme::fromStored($rawPlatformTheme))
@php($platformClientTheme = ($platformClientTheme === \App\Domain\Tenancy\ClientTheme::Custom ? \App\Domain\Tenancy\ClientTheme::Ivory : $platformClientTheme)->value)
@php($platformLogoUrl = empty($branding['logo_path']) ? asset('images/atelier-brand-logo.jpg') : '/brand-asset/logo?v='.($branding['asset_v'] ?? 1).(preg_match('/\.(png|webp)\z/i', (string) $branding['logo_path']) === 1 ? '&transparent=1' : ''))
@if(request()->header('X-Panel-Fragment') === '1')
    @include('layouts.panel-fragment')
@else
@php($platformFaviconHref = ! empty($branding['favicon_path']) ? route('platform.brand.asset', 'favicon').'?v='.($branding['asset_v'] ?? 1) : asset('favicon.png'))
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light"><title>{{ $title }} · {{ $titleSuffix }}</title><link rel="icon" href="{{ $platformFaviconHref }}"><x-assets panel="platform" /></head>
<body data-panel="platform" data-brand-theme="{{ $rawPlatformTheme }}" data-client-theme="{{ $platformClientTheme }}"><x-icon-sprite /><a class="skip-link" href="#main">Skip to content</a>
@php($navigationRole = $account->role)
@php($navigationGroups = app(App\Support\UiCatalogue::class)->groups($panel, $navigationRole))
<div class="shell" data-panel="platform">
    <aside class="sidebar">
        <x-brand :workspace="false" :logo-url="$platformLogoUrl" :dark-menu="App\Domain\Tenancy\ClientTheme::from($platformClientTheme)->hasDarkMenu()" subtitle="SAAS SUPER ADMIN" />
        <x-navigation :groups="$navigationGroups" />
        <div class="sidebar-note platform-control">
            <div>
                <strong>Platform control</strong>
                <small><span class="context-dot" aria-hidden="true"></span>All customer workspaces</small>
            </div>
            <x-icon name="shield" />
        </div>
    </aside>
    <div class="main-column">
        <div class="workspace-header">
            <header class="topbar">
                <div class="row header-breadcrumb">
                    <x-button type="button" class="menu-toggle" data-dialog-open="mobile-navigation" aria-label="Open navigation"><x-icon name="menu" /></x-button>
                    <x-header-clock />
                </div>
                <x-button type="button" class="header-search" data-dialog-open="screen-search" aria-labelledby="platform-search-label platform-search-shortcut">
                    <x-icon name="search" />
                    <span id="platform-search-label">Search companies, plans, invoices or pages…</span>
                    <small id="platform-search-shortcut">Ctrl + K</small>
                </x-button>
                <div class="row topbar-account">
                    <x-ai-assistant :panel="$panel" mode="trigger" :account="$account" />
                    <x-notifications-dropdown :panel="$panel" :items="$topbarNotifications ?? []" />
                    <span class="topbar-account-divider" aria-hidden="true"></span>
                    <details class="account-menu" data-workspace-account>
                        <summary title="Account menu">
                            <span class="header-identity">
                                <span class="avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($account->name, 0, 1)) }}</span>
                                <span><strong>{{ $account->name }}</strong><small>{{ ucfirst($account->role) }}</small></span>
                            </span>
                            <x-icon name="chevron" />
                        </summary>
                        <div class="account-menu-popover">
                            <a class="button" href="{{ route('platform.security') }}"><x-icon name="shield" />Account security</a>
                            <a class="button" href="{{ route('platform.notifications') }}"><x-icon name="bell" />All notifications</a>
                            <x-button type="button" data-dialog-open="signout-confirm">Sign out</x-button>
                        </div>
                    </details>
                </div>
            </header>
        </div>
        <main id="main" class="content" data-asset-version="{{ \App\Support\AssetVersion::current() }}">
            <div class="panel-page-body" data-panel-body>
                @isset($pageBeforeHeading){{ $pageBeforeHeading }}@endisset
                @unless($hidePageHeading ?? false)
                    <section class="page-heading">
                        <div class="page-heading-title">
                            @isset($pageIdentity){{ $pageIdentity }}@endisset
                            <h1>{{ $title }}@isset($pageStatus) {{ $pageStatus }}@endisset</h1>
                            <p class="muted">{{ $description }}</p>
                        </div>
                        @isset($pageActions)<div class="page-heading-actions">{{ $pageActions }}</div>@endisset
                    </section>
                @endunless
                <div class="stack"><x-feedback />{{ $slot }}</div>
            </div>
            <x-page-loading />
        </main>
    </div>
    <x-bottom-nav :panel="$panel" :groups="$navigationGroups" />
    <x-drawer id="mobile-navigation" title="Navigation" class="mobile-navigation">
        <x-slot:eyebrow><x-brand :workspace="false" :logo-url="$platformLogoUrl" :dark-menu="App\Domain\Tenancy\ClientTheme::from($platformClientTheme)->hasDarkMenu()" subtitle="SAAS SUPER ADMIN" /></x-slot:eyebrow>
        <div data-mobile-navigation></div>
        <div class="mobile-account-actions">
            <a class="button" href="{{ route('platform.security') }}"><x-icon name="shield" />Account security</a>
            <x-button type="button" data-dialog-open="signout-confirm">Sign out</x-button>
        </div>
    </x-drawer>
    <x-panel-search title="Search platform" placeholder="Companies, plans, invoices or pages" prompt="Search companies, plans, invoices or pages" :url="route('platform.api.search')" />
    <x-ai-assistant :panel="$panel" mode="drawer" :account="$account" />
    <dialog id="signout-confirm" class="confirm-dialog" aria-labelledby="signout-confirm-title" closedby="any">
        <div class="drawer-heading">
            <h2 id="signout-confirm-title">Sign out?</h2>
            <x-button type="button" class="button-icon" data-dialog-close aria-label="Close"><x-icon name="close" /></x-button>
        </div>
        <div class="drawer-body">
            <p>You will need to sign in again to access {{ $panel->label() }}.</p>
        </div>
        <div class="drawer-footer">
            <x-button type="button" data-dialog-close>Cancel</x-button>
            <form method="post" action="{{ route('platform.logout') }}">@csrf<x-button primary>Confirm sign out</x-button></form>
        </div>
    </dialog>
</div></body></html>
@endif
@endif
