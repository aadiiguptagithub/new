@php
    // One picture for each software: the real screen when it is ready, a "Coming soon" picture until then.
    $slides = array_values(array_filter($software, fn (array $item): bool => $item['image'] !== null));
    $count = count($slides);
    $ready = array_column(array_filter($slides, fn (array $item): bool => ! $item['soon']), 'name');
    $tour = array_map(fn (array $item): array => [
        'title' => $item['name'],
        'description' => $item['category'] ?? '',
        'src' => $item['image'],
        'alt' => $item['name'].($item['soon'] ? ' – coming soon' : ' screen'),
    ], $slides);
@endphp
{{-- Home: product tour on the laptop frame, one tab for each software in SaaS Admin > Website software. --}}
@if($count > 0)
<section id="product-showcase" class="product-showcase" aria-labelledby="showcase-heading" data-showcase-slides="{{ json_encode($tour) }}">
    <div class="showcase-intro">
        <div class="showcase-eyebrow"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="18" height="14" rx="2"/><path d="M8 21h8m-4-4v4"/></svg>Product tour</div>
        <h2 id="showcase-heading">Explore our <span>software in action</span></h2>
        <p>{{ count($ready) === 1 && $count > 1 ? $ready[0].' is ready to use today. The others are on the way.' : 'Pick a software and see what it looks like.' }}</p>
    </div>
    <div class="showcase-stage">
        <div class="showcase-laptop">
            <div class="showcase-bezel">
                <div class="showcase-screen" aria-roledescription="carousel" aria-label="{{ $brand }} software">
                    <div class="showcase-screen-track">
                        @foreach($tour as $slide)
                            <div class="showcase-slide" id="showcase-panel-{{ $loop->index }}" @if($count > 1) role="tabpanel" aria-labelledby="showcase-tab-{{ $loop->index }}" aria-hidden="{{ $loop->first ? 'false' : 'true' }}" tabindex="{{ $loop->first ? '0' : '-1' }}" @endif><img src="{{ $slide['src'] }}" alt="{{ $slide['alt'] }}" loading="lazy" decoding="async" width="1600" height="1000"></div>
                        @endforeach
                    </div>
                </div>
            </div>
            <div class="showcase-laptop-base" aria-hidden="true"></div>
        </div>
        @if($count > 1)
            @foreach(['previous' => $count - 1, 'next' => 1] as $side => $index)
                <button type="button" class="showcase-preview showcase-preview-{{ $side }}" data-showcase-preview="{{ $index }}" aria-label="View {{ $tour[$index]['title'] }}">
                    <span class="showcase-preview-heading">
                        <span class="showcase-preview-icon"><x-icon :name="$slides[$index]['icon']" /></span>
                        <strong class="showcase-preview-title">{{ $tour[$index]['title'] }}</strong>
                    </span>
                    <span class="showcase-preview-description">{{ $tour[$index]['description'] }}</span>
                    <img src="{{ $tour[$index]['src'] }}" alt="{{ $tour[$index]['alt'] }}" loading="lazy" decoding="async" class="showcase-preview-image">
                </button>
            @endforeach
            <button type="button" class="showcase-stage-arrow showcase-stage-previous" data-showcase-direction="-1" aria-label="Previous software"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 5-7 7 7 7"/></svg></button>
            <button type="button" class="showcase-stage-arrow showcase-stage-next" data-showcase-direction="1" aria-label="Next software"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></button>
        @endif
    </div>
    @if($count > 1)
        <div class="showcase-controls">
            <button type="button" class="showcase-control-arrow" data-showcase-direction="-1" aria-label="Previous product tour screen"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 5-7 7 7 7"/></svg></button>
            <div class="showcase-tabs" role="tablist" aria-label="Product tour">
                @foreach($slides as $item)
                    <button type="button" role="tab" id="showcase-tab-{{ $loop->index }}" data-showcase-tab="{{ $loop->index }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}" aria-controls="showcase-panel-{{ $loop->index }}" tabindex="{{ $loop->first ? '0' : '-1' }}"><x-icon :name="$item['icon']" /><span>{{ $item['name'] }}</span></button>
                @endforeach
            </div>
            <button type="button" class="showcase-control-arrow" data-showcase-direction="1" aria-label="Next product tour screen"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></button>
        </div>
        <div class="showcase-pagination">
            @foreach($tour as $slide)
                <button type="button" class="showcase-dot" data-showcase-dot="{{ $loop->index }}" aria-label="Show {{ $slide['title'] }}" aria-pressed="{{ $loop->first ? 'true' : 'false' }}"></button>
            @endforeach
            <button type="button" class="showcase-autoplay" aria-label="Pause automatic screen rotation" aria-pressed="false" title="Pause automatic screen rotation"><svg class="showcase-icon-pause" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 5v14M16 5v14"/></svg><svg class="showcase-icon-play" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m8 4 12 8-12 8z"/></svg></button>
        </div>
        <p class="showcase-status" role="status" aria-live="polite">1 of {{ $count }}: {{ $tour[0]['title'] }}</p>
    @endif
</section>
@endif
