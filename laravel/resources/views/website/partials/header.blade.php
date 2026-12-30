{{-- Site header: logo, page links, sign in and free trial. --}}
<div class="fixed inset-x-0 z-50 transition-all duration-500 ease-out flex justify-center top-0 px-0 pointer-events-auto" data-ws-header>
    <header class="w-full transition-all duration-500 ease-out flex items-center justify-between pointer-events-auto w-full rounded-none bg-white/80 dark:bg-[#0A0A0F]/80 backdrop-blur-md border-b border-slate-200/40 dark:border-white/5 py-3 sm:py-4 px-4 sm:px-8">
        <a class="flex items-center gap-2.5 sm:gap-3 group shrink-0 transition-all duration-500 ease-out lg:ml-[9%]" href="{{ $site['urls']['home'] }}">
            <div class="relative w-8 h-8 sm:w-9 sm:h-9 rounded-xl overflow-hidden border border-cyan-400/40 shadow-md shadow-cyan-500/20 group-hover:scale-105 transition-transform shrink-0"><img src="{{ $site['logo_url'] }}" alt="" class="w-full h-full object-cover ws-logo-img" fetchpriority="high" decoding="async"></div>
            <span class="font-heading font-extrabold text-sm sm:text-base md:text-lg tracking-tight text-slate-900 dark:text-white">{{ $brand }}<span class="text-primary dark:text-cyan-400 font-normal"></span></span>
        </a>
        <nav class="hidden lg:flex absolute left-1/2 -translate-x-1/2 items-center gap-5 xl:gap-6 whitespace-nowrap text-[13px] font-semibold text-slate-600 dark:text-[#A0A0B8]" aria-label="Main">
            <a class="hover:text-slate-900 dark:hover:text-white transition-colors py-1" href="{{ $site['urls']['features'] }}">Features</a>
            <a class="hover:text-slate-900 dark:hover:text-white transition-colors py-1" href="{{ $site['urls']['integrations'] }}">Integrations</a>
            <a class="hover:text-slate-900 dark:hover:text-white transition-colors py-1" href="{{ $site['urls']['pricing'] }}">Pricing</a>
            <a class="hover:text-slate-900 dark:hover:text-white transition-colors py-1" href="{{ $site['urls']['software'] }}">Software</a>
        </nav>
        <div class="flex items-center gap-1.5 sm:gap-2 shrink-0">
            <a class="hidden sm:inline-block" href="{{ $site['urls']['sign-in'] }}"><button class="inline-flex items-center justify-center gap-2 whitespace-nowrap focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:pointer-events-none disabled:opacity-50 [&amp;_svg]:pointer-events-none [&amp;_svg]:size-4 [&amp;_svg]:shrink-0 h-8.5 sm:h-9 px-3 sm:px-3.5 text-xs sm:text-sm font-medium text-slate-700 dark:text-white/80 hover:text-slate-900 dark:hover:text-white hover:bg-slate-100 dark:hover:bg-white/10 transition-all rounded-full" type="button" tabindex="-1">Sign In</button></a>
            <a href="{{ $site['urls']['start'] }}"><button class="inline-flex items-center justify-center whitespace-nowrap focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:pointer-events-none disabled:opacity-50 [&amp;_svg]:pointer-events-none [&amp;_svg]:size-4 [&amp;_svg]:shrink-0 h-8 sm:h-9 px-3 sm:px-4 text-xs sm:text-sm font-bold bg-primary text-primary-foreground hover:bg-primary/90 rounded-full shadow-md shadow-primary/25 transition-all gap-1.5 sm:gap-2 font-heading" type="button" tabindex="-1">
                    <span>Start Free Trial</span>
                    <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-arrow-right h-3 w-3 sm:h-3.5 sm:w-3.5" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
                </button></a>
            <button type="button" aria-label="Open mobile menu" class="lg:hidden w-8 h-8 sm:w-9 sm:h-9 rounded-lg flex items-center justify-center border bg-slate-100/90 dark:bg-white/10 border-slate-200 dark:border-white/15 text-slate-800 dark:text-white transition-colors" data-ws-menu-toggle aria-expanded="false" aria-controls="ws-mobile-drawer">
                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-menu h-4 w-4" aria-hidden="true"><path d="M4 5h16"/><path d="M4 12h16"/><path d="M4 19h16"/></svg>
            </button>
        </div>
    </header>
    <template id="ws-mobile-drawer-template">
@include('website.partials.mobile-drawer')
    </template>
</div>
