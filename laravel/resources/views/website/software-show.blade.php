@php
    $signIn = $product->signInUrl();
    $signUp = $product->signUpUrl();
    $cycleLabels = ['monthly' => 'Monthly', 'quarterly' => 'Quarterly', 'half_yearly' => 'Half-yearly', 'annual' => 'Yearly'];
    // A software can have its own sections (pictures, steps) in website/software/pages, named after its address.
    $story = 'website.software.pages.'.$product->slug;
    $hasStory = view()->exists($story);
    $hasCycles = collect($plans)->contains(fn (array $plan): bool => $plan['cycles'] !== null && ! $plan['free']);
@endphp
@component('layouts.website', ['title' => $title, 'description' => $description, 'landing' => true, 'page' => $page, 'site' => $site, 'brand' => $brand])
    {{-- Written in SaaS Admin > Website software, except the software's own sections. --}}
    <section class="sw-hero {{ $hasStory ? 'is-wide' : '' }}" aria-labelledby="software-title">
        <div class="sw-inner sw-hero-grid">
            <div class="sw-hero-copy">
                <a class="sw-back" href="{{ $site['urls']['software'] }}">← All software</a>
                <p class="sw-kicker"><x-icon :name="$product->icon" /><span>{{ $product->name }}</span></p>
                <h1 id="software-title">{{ $product->hero_title }}@if($product->hero_accent) <span>{{ $product->hero_accent }}</span>@endif</h1>
                <p class="sw-hero-text">{{ $product->hero_text }}</p>
                <div class="sw-actions">
                    @if($signUp)
                        <a class="sw-btn is-primary" href="{{ $signUp }}">Start Free Trial<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg></a>
                    @endif
                    <button type="button" class="sw-btn {{ $signUp ? '' : 'is-primary' }}" data-ws-contact data-ws-interest="{{ $product->name }}" data-ws-title="See {{ $product->name }} live" data-ws-text="Get a 15-minute walkthrough with our team and ask anything about your own work.">Book a Demo</button>
                    @if($plans !== [])<a class="sw-btn is-plain" href="#pricing">See prices</a>@endif
                </div>
                @if($signIn)
                    <p class="sw-hero-login">Already a customer? <a href="{{ $signIn }}">Sign in to {{ $product->name }}</a></p>
                @endif
            </div>
            @if($product->imageUrl())
                <div class="sw-hero-image"><img src="{{ $product->imageUrl() }}" alt="{{ $product->name }} screen" @if($hasStory) width="2000" height="1250" @endif decoding="async" fetchpriority="high"></div>
            @endif
        </div>
        @if($product->highlights !== [])
            <div class="sw-inner">
                <dl class="sw-stats sw-stats-{{ count($product->highlights) }}">
                    @foreach($product->highlights as $stat)
                        <div><dd>{{ $stat['value'] }}</dd><dt>{{ $stat['label'] }}</dt></div>
                    @endforeach
                </dl>
            </div>
        @endif
    </section>

    @includeIf($story)

    @if($product->features !== [])
        <section class="sw-section is-tint" id="features" aria-labelledby="software-features">
            <div class="sw-inner">
                <div class="sw-head">
                    <span class="pricing-badge"><x-icon name="bolt" /><span>Features</span></span>
                    <h2 id="software-features">{{ $hasStory ? 'Also included in' : 'What you get with' }} <span>{{ $product->name }}</span></h2>
                </div>
                <div class="sw-features">
                    @foreach($product->features as $feature)
                        <article class="sw-feature">
                            <span class="sw-icon"><x-icon :name="$feature['icon'] ?? 'check'" /></span>
                            <h3>{{ $feature['title'] }}</h3>
                            @if(($feature['text'] ?? '') !== '')<p>{{ $feature['text'] }}</p>@endif
                            @if(($feature['points'] ?? []) !== [])
                                <ul>
                                    @foreach($feature['points'] as $point)
                                        <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>{{ $point }}</li>
                                    @endforeach
                                </ul>
                            @endif
                        </article>
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    <section class="sw-section" id="pricing" aria-labelledby="software-pricing">
        <div class="sw-inner">
            <div class="sw-head">
                <span class="pricing-badge"><x-icon name="card" /><span>Pricing</span></span>
                <h2 id="software-pricing">Choose the plan <span>that fits your team.</span></h2>
                @if($product->pricing_note)<div class="pricing-annual-meta">{{ $product->pricing_note }}</div>@endif
                @if($hasCycles)
                    <div class="pricing-tier-pills ws-cycle-switch" role="group" aria-label="Billing cycle">
                        @foreach($cycleLabels as $cycle => $label)
                            <button type="button" class="pricing-tier-pill {{ $loop->first ? 'is-selected' : '' }}" aria-pressed="{{ $loop->first ? 'true' : 'false' }}" data-ws-cycle="{{ $cycle }}">{{ $label }}</button>
                        @endforeach
                    </div>
                @endif
            </div>
            @include('website.partials.plan-cards', ['plans' => $plans, 'interest' => $product->name])
        </div>
    </section>

    @if($signIn)
        <section class="sw-section is-tint" id="sign-in" aria-labelledby="software-sign-in">
            <div class="sw-inner">
                <div class="sw-account">
                    <div>
                        <span class="sw-icon"><x-icon name="user" /></span>
                        <h2 id="software-sign-in">Sign in</h2>
                        <p>Already using {{ $product->name }}? Open your workspace with your email or phone number.</p>
                        <a class="sw-btn is-primary" href="{{ $signIn }}">Sign In</a>
                    </div>
                    @if($signUp)
                        <div>
                            <span class="sw-icon"><x-icon name="sparkle" /></span>
                            <h2>New here?</h2>
                            <p>Create your account in a few minutes. No credit card is needed to start.</p>
                            <a class="sw-btn" href="{{ $signUp }}">Create an account</a>
                        </div>
                    @endif
                </div>
            </div>
        </section>
    @endif

    @if($product->faqs !== [])
        <section class="sw-section sw-faq"><div class="sw-inner">@include('website.pricing.faq', ['faqs' => $product->faqs])</div></section>
    @endif

    @if($others !== [])
        <section class="sw-section is-tint" aria-labelledby="software-others">
            <div class="sw-inner">
                <div class="sw-head"><h2 id="software-others">Our other <span>software</span></h2></div>
                @include('website.software.cards', ['software' => $others])
            </div>
        </section>
    @endif
    @include('website.partials.footer')
@endcomponent
