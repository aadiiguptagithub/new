<?php

namespace App\Infrastructure\Billing;

use App\Domain\Billing\BillingOrder;
use App\Domain\Platform\Actions\PlatformSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;

class RazorpayGateway
{
    public function __construct(private PlatformSettings $settings) {}

    public function account(): ?RazorpayAccount
    {
        $production = app()->isProduction();
        $mode = $production ? 'live' : 'test';
        if (! config('billing.razorpay_'.$mode.'_checkout')) {
            return null;
        }

        $settings = $this->settings->read('gateway');
        $key = $settings['key_id'] ?? null;
        $secret = $settings['gateway_secret'] ?? null;
        if (($settings['gateway_mode'] ?? null) !== $mode || ! is_string($key) || ! preg_match('/\Arzp_'.$mode.'_[A-Za-z0-9]{1,70}\z/', $key)
            || ! is_string($secret) || $secret === '') {
            return null;
        }

        $merchant = $settings['gateway_account_id'] ?? null;
        $merchant = is_string($merchant) && preg_match('/\Aacc_[A-Za-z0-9]{1,40}\z/', $merchant) ? $merchant : null;
        $webhookSecret = $settings['webhook_secret'] ?? null;
        if ($production && ($merchant === null || ! is_string($webhookSecret) || $webhookSecret === '')) {
            return null;
        }

        $aliases = $merchant === null ? [] : DB::table('billing_merchant_key_aliases')
            ->where('merchant_fingerprint', RazorpayAccount::merchantFingerprint($merchant, $mode))->pluck('legacy_key_fingerprint')->all();

        return new RazorpayAccount($key, $secret, $merchant,
            is_string($webhookSecret) && $webhookSecret !== '' ? $webhookSecret : null, $aliases, $mode);
    }

    public function createOrder(RazorpayAccount $account, BillingOrder $order): ?string
    {
        try {
            $response = $account->client()->post('orders', [
                'amount' => $order->amount_minor, 'currency' => $order->currency,
                'receipt' => $order->receipt(), 'partial_payment' => false,
                // Captured by Razorpay itself, also when the account is set to manual capture: only a captured payment starts the plan.
                'payment' => ['capture' => 'automatic', 'capture_options' => ['automatic_expiry_period' => 7200, 'manual_expiry_period' => 7200, 'refund_speed' => 'normal']],
            ]);
        } catch (ConnectionException) {
            return null;
        }

        return $response->successful() ? $this->matchedOrder($response->json(), $order) : null;
    }

    public function reconcile(RazorpayAccount $account, BillingOrder $order): ?string
    {
        try {
            $response = $account->client()->get('orders', ['receipt' => $order->receipt(), 'count' => 2]);
        } catch (ConnectionException) {
            return null;
        }

        $items = $response->successful() ? $response->json('items') : null;
        if (! is_array($items) || count($items) !== 1 || ! array_is_list($items)) {
            return null;
        }

        return $this->matchedOrder($items[0], $order);
    }

    public function isCaptured(RazorpayAccount $account, BillingOrder $order, string $payment): bool
    {
        if (! preg_match('/\Apay_[A-Za-z0-9]{1,40}\z/', $payment)) {
            return false;
        }

        try {
            $response = $account->client()->get('payments/'.$payment);
        } catch (ConnectionException) {
            return false;
        }

        $data = $response->successful() ? $response->json() : null;

        return is_array($data) && ($data['entity'] ?? null) === 'payment' && ($data['id'] ?? null) === $payment
            && ($data['order_id'] ?? null) === $order->provider_order_id && ($data['amount'] ?? null) === $order->amount_minor
            && ($data['currency'] ?? null) === $order->currency && ($data['status'] ?? null) === 'captured'
            && ($data['captured'] ?? null) === true && ($data['amount_refunded'] ?? null) === 0;
    }

    public function hasPaidOrAuthorizedPayment(RazorpayAccount $account, BillingOrder $order): ?bool
    {
        $orderId = $order->provider_order_id;
        if (! is_string($orderId) || ! preg_match('/\Aorder_[A-Za-z0-9]{1,40}\z/', $orderId)) {
            return false;
        }

        try {
            $response = $account->client()->get('orders/'.$orderId.'/payments');
        } catch (ConnectionException) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $items = $response->json('items');
        if (! is_array($items)) {
            return null;
        }

        foreach ($items as $item) {
            if (is_array($item) && in_array($item['status'] ?? null, ['authorized', 'captured'], true)) {
                return true;
            }
        }

        return false;
    }

    public function fetchSubscription(RazorpayAccount $account, string $id): ?array
    {
        return $this->fetchEntity($account, 'subscriptions', 'subscription', 'sub', $id);
    }

    public function fetchSubscriptionPlan(RazorpayAccount $account, string $id): ?array
    {
        return $this->fetchEntity($account, 'plans', 'plan', 'plan', $id);
    }

    public function fetchSubscriptionInvoice(RazorpayAccount $account, string $id): ?array
    {
        return $this->fetchEntity($account, 'invoices', 'invoice', 'inv', $id);
    }

    public function fetchPayment(RazorpayAccount $account, string $id): ?array
    {
        return $this->fetchEntity($account, 'payments', 'payment', 'pay', $id);
    }

    public function fetchRefund(RazorpayAccount $account, string $id): ?array
    {
        return $this->fetchEntity($account, 'refunds', 'refund', 'rfnd', $id);
    }

    private function fetchEntity(RazorpayAccount $account, string $path, string $entity, string $prefix, string $id): ?array
    {
        if (! preg_match('/\A'.$prefix.'_[A-Za-z0-9]{1,40}\z/', $id)) {
            return null;
        }
        try {
            $response = $account->client()->get($path.'/'.$id);
        } catch (ConnectionException) {
            return null;
        }
        $data = $response->successful() ? $response->json() : null;

        return is_array($data) && ($data['entity'] ?? null) === $entity && ($data['id'] ?? null) === $id ? $data : null;
    }

    private function matchedOrder(mixed $data, BillingOrder $order): ?string
    {
        if (! is_array($data) || ($data['entity'] ?? null) !== 'order' || ($data['receipt'] ?? null) !== $order->receipt()
            || ($data['amount'] ?? null) !== $order->amount_minor || ($data['currency'] ?? null) !== $order->currency
            || ! in_array($data['status'] ?? null, ['created', 'attempted', 'paid'], true)
            || ! is_string($data['id'] ?? null) || ! preg_match('/\Aorder_[A-Za-z0-9]{1,40}\z/', $data['id'])) {
            return null;
        }

        return $data['id'];
    }
}
