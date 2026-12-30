@php
    $isTestMode = $order->provider_mode === 'test';
    $canCancelOrder = in_array($order->status, ['creating', 'reconciling', 'ready'], true);
@endphp
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Subscription order', 'description' => $isTestMode ? 'Razorpay test mode' : 'Razorpay secure checkout'])
    <x-card :title="$isTestMode ? 'Test order' : 'Subscription order'">
        <p>{{ $order->currency }} {{ \App\Domain\Entitlements\PlanPrice::format($order->amount_minor) }}{{ ($gst = \App\Domain\Billing\SaleTax::recorded($order)) === null ? '' : ' (with '.$gst['rate'].'% GST of '.\App\Domain\Entitlements\PlanPrice::format((int) $gst['tax']).')' }} · {{ ucfirst($order->cycle) }}</p>
        @if($order->status === 'cancelled')
            <p role="status">This checkout order was cancelled. Return to subscription plans to start a new upgrade.</p>
        @elseif($order->provider_order_id === null)
            <p role="status">Awaiting confirmation from Razorpay. Checking this order reuses its existing reference.</p>
            <form method="post" class="stack" action="{{ route('workspace.billing.orders.reconcile', ['order' => $order->public_id]) }}">
                @csrf
                <x-admin-password-confirm id="reconcile-order-password" compact />
                <div><x-button>Check order status</x-button></div>
            </form>
        @elseif($order->status === 'settled')
            <p role="status">{{ $isTestMode ? 'Captured test payment verified.' : 'Payment verified.' }} Subscription period recorded.</p>
        @elseif($keyId !== null)
            <x-razorpay-checkout :order="$order" :key-id="$keyId" :action="route('workspace.billing.orders.verify', $order->public_id)" />
        @elseif(! $razorpayEnabled)
            <p role="status">Online payment is switched off right now. Go back to Plan &amp; Billing to pay by bank transfer.</p>
        @else
            <p role="status">{{ $isTestMode ? 'Test order created.' : 'Order created.' }} Its payment account or webhook recovery is unavailable.</p>
        @endif
        @if($canCancelOrder)
            <form method="post" class="stack" action="{{ route('workspace.billing.orders.cancel', ['order' => $order->public_id]) }}" data-submit-once data-confirm="Cancel this pending checkout order so you can choose a different plan or billing cycle?">
                @csrf
                <x-admin-password-confirm id="cancel-order-password" compact />
                <div><x-button type="submit">Cancel order</x-button></div>
            </form>
        @endif
        <a href="{{ route('workspace.billing.index') }}">Back to subscription plans</a>
    </x-card>
@endcomponent
