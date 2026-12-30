{{-- Home: product video that widens while scrolling. --}}
<section id="product-video" class="product-video-section" aria-labelledby="product-video-heading">
    <div class="product-video-intro">
        <h2 id="product-video-heading">See {{ $brand }} in action.</h2>
    </div>
    <div class="product-video-stage">
        <div class="product-video-frame"><video muted loop playsinline autoplay preload="auto" aria-label="{{ $brand }} demo"><source src="{{ asset('site/videos/crm-demo.mp4') }}" type="video/mp4">Your browser does not support this video. </video></div>
    </div>
</section>
