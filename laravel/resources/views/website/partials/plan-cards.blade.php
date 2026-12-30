{{-- Price cards. $plans: cards from SoftwareCatalog, $interest: what the enquiry is about when a card has no sign-up link. --}}
<div class="pricing-plans-grid ws-plans-{{ min(4, max(1, count($plans))) }}">
    @forelse($plans as $plan)
        <div class="pricing-plan-card {{ $plan['popular'] ? 'is-popular' : '' }}" data-ws-plan @if($plan['cycles']) data-ws-cycles="{{ json_encode($plan['cycles']) }}" @endif>
            @if($plan['popular'] && count($plans) > 1)
                <div class="pricing-popular-badge"><x-icon name="star" /> Most Popular</div>
            @endif
            <div>
                <div class="pricing-plan-head">
                    <h3>{{ $plan['name'] }}</h3>
                    @if($plan['users'] !== '')<span class="pricing-plan-users">{{ $plan['users'] }}</span>@endif
                </div>
                <div class="pricing-plan-price-row">
                    <span class="pricing-plan-amount {{ mb_strlen($plan['price']) > 10 ? 'is-text' : '' }}" data-ws-plan-amount>{{ $plan['price'] }}</span>
                    <span class="pricing-plan-gst" data-ws-plan-gst>{{ $plan['gst'] }}</span>
                </div>
                <div class="pricing-plan-period" data-ws-plan-period>{{ $plan['period'] }}</div>
                <div class="pricing-plan-divider"></div>
                <div class="pricing-plan-features">
                    @foreach($plan['features'] as $feature)
                        <div class="pricing-plan-feat">
                            <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-check h-4 w-4 shrink-0" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>
                            <span>{{ $feature }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
            <div class="pricing-plan-cta-wrap">
                @if($plan['href'])
                    <a class="block w-full" href="{{ $plan['href'] }}" data-ws-plan-link><button type="button" tabindex="-1" class="pricing-plan-cta-btn {{ $plan['popular'] ? 'is-popular' : '' }}">{{ $plan['free'] ? 'Start Free' : 'Get Started' }}</button></a>
                @else
                    <button type="button" class="pricing-plan-cta-btn {{ $plan['popular'] ? 'is-popular' : '' }}" data-ws-contact data-ws-interest="{{ $interest === $plan['name'] ? $interest : $interest.' – '.$plan['name'] }}">{{ str_starts_with($plan['price'], '₹') ? 'Get Started' : 'Get a Quote' }}</button>
                @endif
            </div>
        </div>
    @empty
        <div class="pricing-plan-card">
            <div>
                <div class="pricing-plan-head"><h3>Plans coming soon</h3></div>
                <div class="pricing-plan-period">Talk to our team and we will share the right plan for you.</div>
            </div>
            <div class="pricing-plan-cta-wrap"><button type="button" class="pricing-plan-cta-btn" data-ws-contact data-ws-interest="{{ $interest }}">Contact Sales</button></div>
        </div>
    @endforelse
</div>
