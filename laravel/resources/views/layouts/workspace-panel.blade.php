@php($platformTitleSuffix = ($branding['title_suffix'] ?? '') !== '' ? $branding['title_suffix'] : ($platformBrand ?? 'Atelier BOQ'))
@php($titleSuffix = ($panel->value === 'workspace' && ($workspaceBrowserTitle ?? '') !== '') ? $workspaceBrowserTitle : $platformTitleSuffix)
@php($resolvedFaviconHref = ($panel->value === 'workspace' && ! empty($workspaceFaviconUrl)) ? $workspaceFaviconUrl : (! empty($branding['favicon_path']) ? route($panel->value.'.brand.asset', 'favicon').'?v='.($branding['asset_v'] ?? 1) : asset('favicon.png')))
@php($referenceArt = match (true) {
    request()->routeIs('platform.renewals.*') => 'work',
    request()->routeIs('platform.plans.*') => 'plans',
    request()->routeIs('platform.saas-invoices.*', 'platform.saas-refunds.*') => 'invoices',
    request()->routeIs('platform.manual-payments.*') => 'payments',
    request()->routeIs('platform.saas-reports.*') => 'reports',
    request()->routeIs('platform.staff.*') => 'staff',
    request()->routeIs('platform.announcements.*') => 'announcements',
    request()->routeIs('platform.audit.*') => 'logs',
    request()->routeIs('platform.settings.show') && request()->route('section') === 'general' => 'platform',
    default => request()->route('screen') ?? 'dashboard',
})
@php($clientReferenceView = match (true) {
    request()->routeIs('workspace.leads.show', 'workspace.leads.conversations', 'workspace.leads.requirements', 'workspace.leads.site-visit', 'workspace.leads.commercial', 'workspace.leads.client', 'workspace.leads.project', 'workspace.leads.client.edit', 'workspace.leads.project.edit', 'workspace.leads.schedule-visit', 'workspace.leads.call-outcome') => 'lead-detail',
    request()->routeIs('workspace.leads.*') => 'leads',
    request()->routeIs('workspace.site-visits.*') => 'site-visits',
    request()->routeIs('workspace.work.*') => 'work',
    request()->routeIs('workspace.crm.overview') => 'crm-overview',
    request()->routeIs('workspace.catalogue.*') => 'catalogue',
    request()->routeIs('workspace.taxonomy.*') => 'taxonomy',
    request()->routeIs('workspace.boq-templates.*') => 'templates',
    request()->routeIs('workspace.boq.show', 'workspace.boq.trades', 'workspace.boq.version', 'workspace.boq.item.edit', 'workspace.boq.item.copy', 'workspace.boq.mutate', 'workspace.boq.lead') => 'boq-builder',
    request()->routeIs('workspace.calculations.*', 'workspace.boq.calculations.*') => 'estimate',
    request()->routeIs('workspace.cost-reports.*') => 'cost-reports',
    request()->routeIs('workspace.questionnaires.*') => 'qualification-forms',
    request()->routeIs('workspace.lead-forms.*') => request('kind') === 'questionnaire' ? 'qualification-forms' : 'forms',
    request()->routeIs('workspace.widget-studio.*') => 'widget-studio',
    request()->routeIs('workspace.team.*') => 'team',
    request()->routeIs('workspace.profile.*') => 'profile',
    request()->routeIs('workspace.company-access.*') => 'company-access',
    request()->routeIs('workspace.tickets.*') => 'tickets',
    default => request()->route('screen') ?? 'dashboard',
})
@if(request()->header('X-Panel-Fragment') === '1')
    @include('layouts.panel-fragment')
@else
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light"><title>{{ $title }} · {{ $titleSuffix }}</title>@if($resolvedFaviconHref)<link rel="icon" href="{{ $resolvedFaviconHref }}">@endif<x-assets panel="workspace" />@php($customThemeColor = App\Support\ThemeColor::normalise($activeWorkspace->ui_theme_color ?? null))@if($customThemeColor)<link rel="stylesheet" href="{{ route('workspace.appearance.theme-css', substr($customThemeColor, 1)) }}">@endif</head>
@php($officeHours = app(App\Domain\Crm\WorkspaceSettings::class)->officeHours())
<body data-panel="{{ $panel->value }}" data-tenant-id="{{ app(\App\Domain\Tenancy\TenantContext::class)->id() }}" data-user-id="{{ auth()->id() ?? '' }}" data-office-opens="{{ $officeHours->opens }}" data-office-closes="{{ $officeHours->closes }}" data-client-theme="{{ App\Domain\Tenancy\ClientTheme::fromStored($activeWorkspace->ui_theme ?? null)->value }}"><x-icon-sprite /><a class="skip-link" href="#main">Skip to content</a>
@php($navigationRole = $activeWorkspace->role ?? '')
@php($sidebarRoleLabel = ! empty($activeWorkspace->custom_role_name)
    ? (string) $activeWorkspace->custom_role_name
    : match ($navigationRole) {
        'owner' => 'Admin',
        'manager' => 'Manager',
        'estimator' => 'Estimator',
        'sales' => 'Sales',
        'viewer' => 'Viewer',
        default => App\Domain\Tenancy\WorkspaceRoles::BUILTIN_ROLES[$navigationRole]['name'] ?? ($navigationRole !== '' ? ucfirst($navigationRole) : 'Member'),
    })
@php($navigationGroups = app(App\Support\UiCatalogue::class)->groups($panel, $navigationRole))
<div class="shell" data-panel="{{ $panel->value }}">
    <aside class="sidebar"><x-brand :workspace="$panel->value === 'workspace'" :logo-url="$workspaceLogoUrl ?? null" :dark-menu="App\Domain\Tenancy\ClientTheme::fromStored($activeWorkspace->ui_theme ?? null)->hasDarkMenu()" :subtitle="$panel->value === 'platform' ? 'SAAS SUPER ADMIN' : 'Interior cost studio'" /><x-navigation :groups="$navigationGroups" />
        @if($panel->value === 'workspace')<div class="sidebar-note sidebar-user-card" title="Workspace: {{ $activeWorkspace->name ?? $panel->label() }}"><span class="sidebar-user-avatar" aria-hidden="true"><span>{{ mb_strtoupper(mb_substr($account->name, 0, 1)) }}</span><i class="sidebar-user-dot"></i></span><span class="sidebar-user-meta"><strong>{{ $account->name }}</strong><small>{{ $sidebarRoleLabel }}</small></span></div>@endif
        @if($panel->value === 'platform')<div class="sidebar-note platform-control"><span class="platform-control-icon"><x-icon name="shield" /></span><div><strong>Platform control</strong><small>All customer workspaces</small></div></div>@endif
    </aside>
    <div class="main-column"><div class="workspace-header"><header class="topbar">
        <div class="row header-breadcrumb">
            <x-button type="button" class="menu-toggle" data-dialog-open="mobile-navigation" aria-label="Open navigation"><x-icon name="menu" /></x-button>
            <x-header-clock />
            @if($panel->value === 'workspace')
                <span class="mobile-page-title">{{ $title }}</span>
            @endif
        </div>
        @if($panel->value === 'workspace')
            <x-button type="button" class="header-search" data-dialog-open="screen-search" aria-labelledby="workspace-search-label workspace-search-shortcut"><x-icon name="search" /><span id="workspace-search-label">Search leads, clients, projects or pages…</span><small id="workspace-search-shortcut">Ctrl + K</small></x-button>
        @endif
        <div class="row topbar-account">
            <x-ai-assistant :panel="$panel" mode="trigger" :active-workspace="$activeWorkspace" :account="$account" />
            @if($panel->value === 'workspace')
                <a class="button button-icon topbar-help-btn" href="{{ route('workspace.help.support') }}" aria-label="Knowledge Base" title="Knowledge Base"><x-icon name="help" /></a>
            @endif
            <x-notifications-dropdown :panel="$panel" :items="$topbarNotifications ?? []" />
            @if($panel->value === 'workspace')
                <span class="topbar-account-divider" aria-hidden="true"></span>
                <details class="account-menu" data-workspace-account>
                    <summary title="Account menu"><span class="header-identity"><span class="avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($account->name, 0, 1)) }}</span><span><strong>{{ $account->name }}</strong><small>{{ $sidebarRoleLabel }}</small></span></span><x-icon name="chevron" /></summary>
                    <div class="account-menu-popover">@if($workspaceChoices->count() > 1)<x-button type="button" data-dialog-open="switch-company">Switch company</x-button>@endif<a class="button" href="{{ route($panel->value.'.notifications') }}"><x-icon name="bell" />All notifications</a><x-button type="button" data-dialog-open="signout-confirm">Sign out</x-button></div>
                </details>
            @else
                <x-button type="button" data-dialog-open="signout-confirm">Sign out</x-button>
            @endif
        </div>
    </header>@if($panel->value === 'workspace')<x-context-bar :active-workspace="$activeWorkspace" :workspace-choices="$workspaceChoices" :boq-context="$boqContext ?? null" />@else<section class="platform-context-bar" aria-label="Platform context"><strong><x-icon name="shield" />SUPER ADMIN</strong><span>Platform-wide view · Authorized company operations</span><x-badge tone="neutral">{{ ucfirst($account->role) }}</x-badge></section>@endif</div>
    <main id="main" class="content" data-asset-version="{{ \App\Support\AssetVersion::current() }}" @if($panel->value === 'workspace') data-v28-view="{{ $clientReferenceView }}" @endif>
        <div class="panel-page-body" data-panel-body>@isset($pageBeforeHeading){{ $pageBeforeHeading }}@endisset @unless($hidePageHeading ?? false)<section class="page-heading"><div class="page-heading-title {{ isset($pageIdentity) ? 'has-identity' : '' }}">@isset($pageIdentity)<div class="page-heading-identity">{{ $pageIdentity }}</div>@endisset<div class="page-heading-copy"><h1>{{ $title }}@isset($pageStatus) {{ $pageStatus }}@endisset</h1><p class="muted">{{ $description }}</p></div></div>
        @isset($pageActions)<div class="page-heading-actions">{{ $pageActions }}</div>@endisset</section>@endunless<div class="stack"><x-feedback />@if($panel->value === 'workspace')<x-plan-notice :active-workspace="$activeWorkspace ?? null" />@endif<x-visit-live-strip :panel="$panel" />{{ $slot }}</div></div>
        <x-page-loading />
    </main></div>
    <x-bottom-nav :panel="$panel" :groups="$navigationGroups" />
    <x-drawer id="mobile-navigation" title="Navigation" class="mobile-navigation"><x-slot:eyebrow><x-brand :workspace="$panel->value === 'workspace'" :logo-url="$workspaceLogoUrl ?? null" :dark-menu="App\Domain\Tenancy\ClientTheme::fromStored($activeWorkspace->ui_theme ?? null)->hasDarkMenu()" :subtitle="$panel->value === 'platform' ? 'SAAS SUPER ADMIN' : 'Interior cost studio'" /></x-slot:eyebrow><div data-mobile-navigation></div>@if($panel->value === 'workspace')<div class="mobile-account-actions"><a class="button" href="{{ route('workspace.help.support') }}"><x-icon name="help" />Help</a>@if($workspaceChoices->count() > 1)<x-button type="button" data-dialog-open="switch-company">Switch company</x-button>@endif<x-button type="button" data-dialog-open="signout-confirm">Sign out</x-button></div>@endif</x-drawer>
    @if($panel->value === 'workspace')
        <x-company-switcher :active-workspace="$activeWorkspace" :workspace-choices="$workspaceChoices" />
        @if($activeWorkspace && \App\Domain\Crm\ClientScope::canRead())
            <x-drawer id="switch-project" title="Switch lead & BOQ" description="Select an enquiry lead to build or open its BOQ, or jump directly to an active workspace.">
                <div class="stack" data-drawer-fragment="{{ route('workspace.project-context.choices') }}" aria-busy="true">
                    <p class="muted" role="status">Loading leads and BOQ workspaces…</p>
                </div>
            </x-drawer>
        @endif
    @endif
    @if($panel->value === 'workspace')
        <x-panel-search title="Search workspace" prompt="Search leads, clients, projects, BOQs or pages" :url="route('workspace.api.search')" />
    @endif
    <x-ai-assistant :panel="$panel" mode="drawer" :active-workspace="$activeWorkspace" :account="$account" />
    @if($navigationRole === 'owner' && request()->attributes->get('membership') !== null && ($renewalWindow = app(\App\Domain\Billing\ProRenewal::class)->window()))
        <dialog class="confirm-dialog" data-pro-reminder="{{ route('workspace.billing.reminder') }}" aria-labelledby="pro-reminder-title">
            <div class="drawer-heading">
                <h2 id="pro-reminder-title">Renew {{ $renewalWindow->name }}</h2>
                <x-button type="button" class="button-icon" data-dialog-close aria-label="Close"><x-icon name="close" /></x-button>
            </div>
            <div class="drawer-body"><p data-renewal-message></p></div>
            <div class="drawer-footer">
                <x-button type="button" data-dialog-close>Later</x-button>
                <a class="button" data-no-soft-nav href="{{ route('workspace.tickets.support') }}">Renewal support</a>
                <a class="button button-primary" data-no-soft-nav href="{{ route('workspace.account.billing') }}">Plan &amp; Billing</a>
            </div>
        </dialog>
    @endif
    @if($panel->value === 'workspace')<x-over-limit-dialog :active-workspace="$activeWorkspace ?? null" />@endif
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
            <form method="post" action="{{ route($panel->value.'.logout') }}">@csrf<x-button primary>Confirm sign out</x-button></form>
        </div>
    </dialog>
</div></body></html>
@endif
