@component('layouts.website', ['title' => $title, 'description' => $description, 'landing' => true, 'page' => $page, 'site' => $site, 'brand' => $brand])
    <div class="min-h-screen overflow-hidden bg-background text-foreground transition-colors duration-300">
        @include('website.features.hero')
        @include('website.features.grid')
        @include('website.partials.integration-marquee')
        @include('website.features.industries')
        @include('website.features.workflow')
        @include('website.features.control')
        @include('website.partials.footer')
    </div>
@endcomponent
