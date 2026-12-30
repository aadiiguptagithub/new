{{-- Integrations: filterable directory. The list lives in resources/data/website-integrations.php. --}}
<section id="integration-directory" class="mx-auto max-w-7xl px-4 py-10 sm:px-6 sm:py-14 lg:px-8">
    <div class="mb-6 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <p class="text-xs font-bold uppercase tracking-[0.18em] text-blue-600 dark:text-blue-300">Integration directory</p>
            <h2 class="mt-2 font-heading text-2xl font-extrabold tracking-tight sm:text-3xl">Find your tools</h2>
            <p class="mt-2 max-w-2xl text-sm leading-6 text-muted-foreground">Filter by category or search for a connector to see how it fits into your workflow.</p>
        </div>
        <p class="shrink-0 text-sm font-medium text-muted-foreground"><span class="text-foreground" data-ws-integration-count>{{ count($integrations) }}</span> of {{ count($integrations) }} integrations</p>
    </div>
    <div class="mb-8 flex flex-wrap items-center gap-2.5">
@foreach($filters as $filter)
<button type="button" aria-pressed="{{ $loop->first ? 'true' : 'false' }}" class="{{ $loop->first ? 'inline-flex shrink-0 items-center justify-center rounded-full border px-4 py-2.5 text-sm font-semibold leading-5 transition-all duration-200 border-blue-500 bg-gradient-to-r from-blue-600 to-indigo-600 text-white shadow-[0_6px_22px_rgba(59,130,246,0.22)]' : 'inline-flex shrink-0 items-center justify-center rounded-full border px-4 py-2.5 text-sm font-semibold leading-5 transition-all duration-200 border-slate-200/80 bg-white/70 text-muted-foreground hover:border-blue-400/50 hover:bg-blue-500/[0.06] hover:text-foreground dark:border-[#202b40] dark:bg-[#0d1320]/80 dark:hover:border-blue-400/40 dark:hover:bg-blue-500/[0.08]' }}">{{ $filter }}</button>
@endforeach
</div>
    <div class="integration-card-grid grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
@foreach($integrations as $item)

        <article class="integration-card group relative isolate flex min-h-[280px] flex-col overflow-hidden rounded-[28px] border border-slate-300/80 bg-white p-5 shadow-sm transition-all duration-300 hover:-translate-y-1 hover:border-blue-400/60 hover:shadow-xl hover:shadow-blue-500/10 dark:border-[#344563] dark:bg-gradient-to-br dark:from-[#192438] dark:to-[#111a2b] sm:p-5" id="integration-{{ $item['slug'] }}" data-category="{{ $item['category'] }}">
            <div class="integration-card-content relative flex items-start justify-between gap-3">
                <div class="integration-card-heading relative flex items-start gap-4 pt-6">
                    <div class="integration-card-logo flex h-20 w-[68px] shrink-0 items-center justify-center border-r border-slate-200 pr-3 dark:border-[#344563]">
                        <img src="{{ $item['icon'] ? asset('site/'.$item['icon']) : $site['logo_url'] }}" alt="{{ $item['name'] }} logo" class="h-14 w-14 rounded-full object-contain" loading="lazy" decoding="async">
                    </div>
                    <div class="integration-card-copy min-w-0 flex-1">
                        <h3 class="integration-card-title break-words text-lg font-bold leading-snug tracking-tight text-slate-900 dark:text-white">{{ $item['name'] }}</h3>
                        <p class="integration-card-description mt-3 break-words text-sm leading-6 text-slate-600 dark:text-slate-300">{{ $item['description'] }}</p>
                    </div>
                </div>
            </div>
            <div class="integration-card-footer relative mt-auto grid grid-cols-[1fr_auto] items-center gap-3 border-t border-slate-200 pt-5 dark:border-[#344563]">
                <div class="integration-card-category flex min-w-0 items-center gap-3 text-sm text-slate-700 dark:text-slate-200">
                    <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-database h-7 w-7 shrink-0 text-blue-500" aria-hidden="true"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5V19A9 3 0 0 0 21 19V5"/><path d="M3 12A9 3 0 0 0 21 12"/></svg>
                    <span>{{ $item['category'] }}</span>
                </div>
                <button type="button" class="integration-info-button" aria-label="About {{ $item['name'] }} integration" aria-expanded="false" aria-controls="integration-info-panel"><span aria-hidden="true">i</span></button>
            </div><template>
@foreach($item['points'] as $point)
<li>{{ $point }}</li>
@endforeach
</template></article>
@endforeach
</div>
</section>
