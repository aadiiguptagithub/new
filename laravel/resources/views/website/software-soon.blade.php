@component('layouts.website', ['title' => $title, 'description' => $description, 'landing' => true, 'page' => $page, 'site' => $site, 'brand' => $brand])
    {{-- A software that is not for sale yet: no prices, sign-in or sign-up. SaaS Admin opens the full page by setting the status to "On the website". --}}
    <section class="sw-hero sw-soon" aria-labelledby="software-title">
        <div class="sw-inner">
            <a class="sw-back" href="{{ $site['urls']['software'] }}">← All software</a>
            <div class="sw-soon-card">
                <span class="sw-icon"><x-icon :name="$product->icon" /></span>
                <p class="sw-soon-tag"><x-icon name="clock" />Coming soon</p>
                <h1 id="software-title">{{ $product->name }} <span>is coming soon.</span></h1>
                <p class="sw-hero-text">{{ $product->summary }}</p>
                <p class="sw-hero-text">We are still building it. Leave your number and we will call you when it is ready.</p>
                <div class="sw-actions">
                    <button type="button" class="sw-btn is-primary" data-ws-contact data-ws-interest="{{ $product->name }} – coming soon" data-ws-title="Hear first about {{ $product->name }}" data-ws-text="Leave your number. Our team will call you when it is ready." data-ws-submit="Tell Me When It Is Ready" data-ws-short>Tell Me When It Is Ready</button>
                    <a class="sw-btn" href="{{ $site['urls']['software'] }}">See All Software</a>
                </div>
            </div>
        </div>
    </section>

    @if($ready !== [])
        <section class="sw-section" aria-labelledby="software-ready">
            <div class="sw-inner">
                <div class="sw-head"><h2 id="software-ready">Ready to use <span>today</span></h2></div>
                @include('website.software.cards', ['software' => $ready])
            </div>
        </section>
    @endif
    @include('website.partials.footer')
@endcomponent
