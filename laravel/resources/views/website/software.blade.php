@component('layouts.website', ['title' => $title, 'description' => $description, 'landing' => true, 'page' => $page, 'site' => $site, 'brand' => $brand])
    <section class="sw-section sw-page-top" aria-labelledby="software-heading">
        <div class="sw-inner">
            <div class="sw-head">
                <span class="pricing-badge"><x-icon name="layers" /><span>Our software</span></span>
                <h1 id="software-heading">Choose the software <span>your business needs.</span></h1>
                <p>{{ collect($software)->contains('soon', true) ? 'Start today with the one that is ready, or leave your number for the ones coming soon.' : 'Open any software to see its features and prices, start a trial or book a free demo.' }}</p>
            </div>
            @if($software !== [])
                @include('website.software.cards')
            @else
                <div class="sw-empty">
                    <p>Our software list is being updated. Talk to our team and we will help you right away.</p>
                    <button type="button" class="sw-btn is-primary" data-ws-contact>Contact Us</button>
                </div>
            @endif
        </div>
    </section>
    @include('website.partials.footer')
@endcomponent
