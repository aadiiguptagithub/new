@component('layouts.website', ['title' => 'Subscription checkout', 'description' => $order->provider_mode === 'test' ? 'Razorpay test mode' : 'Razorpay secure checkout'])
    <x-card title="Order total">
        <p>{{ $order->currency }} {{ \App\Domain\Entitlements\PlanPrice::format($order->amount_minor) }}{{ ($gst = \App\Domain\Billing\SaleTax::recorded($order)) === null ? '' : ' (with '.$gst['rate'].'% GST of '.\App\Domain\Entitlements\PlanPrice::format((int) $gst['tax']).')' }} · {{ \App\Domain\Entitlements\BillingCycle::label((string) $order->cycle) }}</p>
        @if($order->status === 'settled')
            <p role="status">Payment verified. The subscription has been updated.</p>
            <a class="button" href="{{ route('workspace.billing.index') }}">Open subscription</a>
        @elseif($keyId !== null)
            <x-razorpay-checkout :order="$order" :key-id="$keyId" :action="route('website.checkout.verify', $order->public_id)" />
        @else
            <p role="status">Checkout is unavailable for this order. Open the subscription page to check its status.</p>
            <a class="button" href="{{ route('workspace.billing.index') }}">Open subscription</a>
        @endif
    </x-card>
@endcomponent
