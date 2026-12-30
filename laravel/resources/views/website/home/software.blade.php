{{-- Home: the software for sale. The list comes from SaaS Admin > Website software. --}}
@if($software !== [])
<section class="sw-section ws-enter" id="software" aria-labelledby="software-heading">
    <div class="sw-inner">
        <div class="sw-head">
            <span class="pricing-badge"><x-icon name="layers" /><span>Our software</span></span>
            <h2 id="software-heading">One company. <span>Software for every business.</span></h2>
            <p>{{ collect($software)->contains('soon', true) ? 'Start today with the one that is ready. The others are on the way.' : 'Pick the software you need. Each one has its own page with features, prices and a demo.' }}</p>
        </div>
        @include('website.software.cards')
    </div>
</section>
@endif
