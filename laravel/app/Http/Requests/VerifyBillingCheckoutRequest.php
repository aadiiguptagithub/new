<?php

namespace App\Http\Requests;

use App\Domain\Billing\BillingOrder;
use App\Infrastructure\Billing\RazorpayAccount;
use Illuminate\Foundation\Http\FormRequest;

class VerifyBillingCheckoutRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'razorpay_order_id' => ['required', 'string', 'regex:/\Aorder_[A-Za-z0-9]{1,40}\z/'],
            'razorpay_payment_id' => ['required', 'string', 'regex:/\Apay_[A-Za-z0-9]{1,40}\z/'],
            'razorpay_signature' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ];
    }

    public function paymentId(BillingOrder $order, RazorpayAccount $account): string
    {
        $data = $this->validated();
        abort_unless($order->provider_order_id !== null && $order->provider_order_id === $data['razorpay_order_id']
            && $account->matchesCheckoutSignature($order->provider_order_id, $data['razorpay_payment_id'], $data['razorpay_signature']), 422, 'Razorpay checkout verification failed.');

        return $data['razorpay_payment_id'];
    }
}
