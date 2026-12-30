@component('layouts.website', ['title' => $title, 'description' => $description, 'landing' => true, 'page' => $page, 'site' => $site, 'brand' => $brand])
    <div class="flex flex-col min-h-screen w-full overflow-x-clip bg-slate-50 dark:bg-[#0A0A0F] text-slate-900 dark:text-white transition-colors duration-300">
        @include('website.home.hero')
        @include('website.home.video')
        @include('website.home.software')
        @include('website.home.capabilities')
        @include('website.home.showcase')
        @include('website.home.workflow')
        @include('website.home.comparison')
        @include('website.partials.integration-marquee')
        @include('website.home.cta')
    </div>
@endcomponent
