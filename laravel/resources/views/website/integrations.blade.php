@component('layouts.website', ['title' => $title, 'description' => $description, 'landing' => true, 'page' => $page, 'site' => $site, 'brand' => $brand])
    <div class="min-h-screen bg-background text-foreground transition-colors duration-300">
        @include('website.integrations.hero')
        @include('website.integrations.directory')
        @include('website.integrations.onboarding')
        @include('website.partials.footer')
    </div>

    {{-- Filled by the script when an "i" button on a card is used. --}}
    <aside id="integration-info-panel" class="integration-info-panel" aria-label="Integration details" hidden>
        <div class="integration-info-header">
            <img class="integration-info-logo" alt="">
            <div class="integration-info-heading">
                <span class="integration-info-category"></span>
                <h3 class="integration-info-title"></h3>
            </div>
            <button type="button" class="integration-info-close" aria-label="Close integration details">×</button>
        </div>
        <p class="integration-info-label">What you can connect</p>
        <ul class="integration-info-points"></ul>
        <p class="integration-info-note">Capabilities depend on provider access, configuration and your integration setup.</p>
    </aside>
@endcomponent
