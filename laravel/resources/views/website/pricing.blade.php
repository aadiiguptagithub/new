@component('layouts.website', ['title' => $title, 'description' => $description, 'landing' => true, 'page' => $page, 'site' => $site, 'brand' => $brand])
    <div class="py-20 px-6 max-w-7xl mx-auto space-y-20">
        <div class="text-center max-w-2xl mx-auto space-y-3">
            <div class="inline-flex items-center rounded-md border px-2.5 py-0.5 transition-colors focus:outline-none focus:ring-2 focus:ring-ring focus:ring-offset-2 text-xs uppercase tracking-wider font-semibold text-primary">Annual Pricing</div>
            <h1 class="text-3xl sm:text-4xl lg:text-5xl font-heading font-extrabold text-foreground tracking-tight">Choose Your Plan</h1>
            <p class="text-sm text-muted-foreground leading-relaxed">Choose the plan that fits your team</p>
            <div class="pricing-annual-meta">All prices are annually · GST extra · No setup fee · Cancel anytime</div>
        </div>

        {{-- The price cards of the Sales CRM. They are edited in SaaS Admin > Website software. --}}
        @include('website.partials.plan-cards', ['plans' => $plans, 'interest' => 'Sales CRM'])

        <div class="pricing-school-banner">
            <div class="flex items-center gap-2">
                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-sparkles h-4 w-4 text-primary shrink-0" aria-hidden="true"><path d="M11.017 2.814a1 1 0 0 1 1.966 0l1.051 5.558a2 2 0 0 0 1.594 1.594l5.558 1.051a1 1 0 0 1 0 1.966l-5.558 1.051a2 2 0 0 0-1.594 1.594l-1.051 5.558a1 1 0 0 1-1.966 0l-1.051-5.558a2 2 0 0 0-1.594-1.594l-5.558-1.051a1 1 0 0 1 0-1.966l5.558-1.051a2 2 0 0 0 1.594-1.594z"/><path d="M20 2v4"/><path d="M22 4h-4"/><circle cx="4" cy="20" r="2"/></svg>
                <span>School CRM is separate. Please contact us for School CRM pricing.</span>
            </div>
            <a href="#contact" data-ws-contact data-ws-interest="School CRM pricing">Contact Sales <x-icon name="forward" /></a>
        </div>

        @include('website.pricing.faq')

        <div class="-mx-6 -mb-20">
            @include('website.partials.footer')
        </div>
    </div>
@endcomponent
