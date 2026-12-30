{{-- The list of software: for sale or coming soon. $software: cards from StorefrontController. --}}
<div class="sw-grid {{ count($software) === 4 ? 'is-four' : '' }}">
    @foreach($software as $item)
        <article class="sw-card {{ $item['soon'] ? 'is-soon' : '' }}">
            <div class="sw-card-top">
                <span class="sw-icon"><x-icon :name="$item['icon']" /></span>
                @if($item['soon'])<span class="sw-soon-tag"><x-icon name="clock" />Coming soon</span>@elseif($item['price'])<span class="sw-price">{{ $item['price'] }}</span>@endif
            </div>
            @if($item['category'])<p class="sw-category">{{ $item['category'] }}</p>@endif
            <h3><a href="{{ $item['url'] }}">{{ $item['name'] }}</a></h3>
            <p class="sw-summary">{{ $item['summary'] }}</p>
            <div class="sw-card-foot">
                <span class="sw-more" aria-hidden="true">{{ $item['soon'] ? 'Tell me when it is ready' : 'View features & pricing' }}<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg></span>
                @if($item['sign_in'])<a class="sw-sign-in" href="{{ $item['sign_in'] }}">Sign In</a>@endif
            </div>
        </article>
    @endforeach
</div>
