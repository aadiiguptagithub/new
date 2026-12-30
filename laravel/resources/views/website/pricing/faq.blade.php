{{-- Pricing: common questions. --}}
<div class="max-w-3xl mx-auto space-y-8 pt-8 border-t border-border">
    <div class="text-center space-y-2">
        <div class="flex items-center justify-center gap-2 text-primary font-bold text-xs uppercase tracking-wider">
            <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-circle-question-mark lucide-help-circle lucide-circle-help h-4 w-4" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><path d="M12 17h.01"/></svg>
            <span>Got Questions?</span>
        </div>
        <h2 class="text-2xl sm:text-3xl font-heading font-bold text-foreground">Frequently Asked Questions</h2>
    </div>
    <div class="w-full" data-orientation="vertical">
@foreach($faqs as $faq)

        <div data-state="closed" data-orientation="vertical" class="border-b border-border" data-ws-faq>
            <h3 data-orientation="vertical" data-state="closed" class="flex">
                <button type="button" aria-expanded="false" data-state="closed" data-orientation="vertical" id="ws-faq-q-{{ $loop->index }}" class="flex flex-1 items-center justify-between py-4 transition-all text-left [&amp;[data-state=open]>svg]:rotate-180 text-sm font-semibold text-foreground hover:no-underline" aria-controls="ws-faq-a-{{ $loop->index }}">{{ $faq['q'] }}
                    <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-chevron-down h-4 w-4 shrink-0 text-muted-foreground transition-transform duration-200" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                </button>
            </h3><div data-state="closed" id="ws-faq-a-{{ $loop->index }}" hidden role="region" aria-labelledby="ws-faq-q-{{ $loop->index }}" data-orientation="vertical" class="overflow-hidden text-sm data-[state=closed]:animate-accordion-up data-[state=open]:animate-accordion-down">
                <div class="pb-4 pt-0 text-muted-foreground leading-relaxed">{{ $faq['a'] }}</div>
            </div></div>
@endforeach
</div>
</div>
