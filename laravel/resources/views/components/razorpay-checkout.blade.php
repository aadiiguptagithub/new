@props(['order', 'keyId', 'action'])
<form method="post" action="{{ $action }}" data-razorpay-checkout data-key="{{ $keyId }}" data-order="{{ $order->provider_order_id }}" data-amount="{{ $order->amount_minor }}" data-currency="{{ $order->currency }}" data-mode="{{ $order->provider_mode }}">
    @csrf
    <input type="hidden" name="razorpay_order_id">
    <input type="hidden" name="razorpay_payment_id">
    <input type="hidden" name="razorpay_signature">
    <x-button type="button" data-razorpay-open>{{ $order->provider_mode === 'test' ? 'Open Razorpay test checkout' : 'Open Razorpay checkout' }}</x-button>
    <p role="status" data-razorpay-status></p>
</form>
