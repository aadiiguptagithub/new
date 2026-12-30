<?php

namespace App\Domain\Billing;

use App\Domain\Entitlements\PlanConflict;
use App\Infrastructure\Billing\RazorpayAccount;
use App\Infrastructure\Billing\RazorpayGateway;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class SettleBillingCapture
{
    public function __construct(private RazorpayGateway $gateway, private ApplyBillingPeriod $periods, private UpgradeSubscriptionPlan $upgrades, private SaasInvoiceLedger $ledger) {}

    public function handle(RazorpayAccount $account, BillingOrder $order, string $payment): BillingOrder
    {
        if ($order->provider_order_id === null || ! $account->ownsFingerprint($order->provider_account) || $order->provider_mode !== $account->mode) {
            throw new PlanConflict('The payment does not match this checkout account and order.');
        }

        if ($order->status !== 'settled' && ! $this->gateway->isCaptured($account, $order, $payment)) {
            throw new PlanConflict('Razorpay has not verified a matching captured payment.');
        }

        try {
            return DB::transaction(function () use ($order, $payment): BillingOrder {
                DB::table('tenants')->where('id', $order->tenant_id)->where('status', 'active')->lockForUpdate()->firstOrFail();
                $locked = BillingOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
                $capture = DB::table('billing_captures')->where('tenant_id', $locked->tenant_id)->where('billing_order_id', $locked->id)->first();
                if ($capture !== null) {
                    if ($capture->provider_payment_id !== $payment) {
                        throw new PlanConflict('A different payment already settled this order.');
                    }

                    return $locked;
                }

                $subscription = DB::table('tenant_subscriptions')->where('tenant_id', $locked->tenant_id)->lockForUpdate()->first();
                if ($subscription === null) {
                    throw new PlanConflict('This order cannot be applied to the current subscription.');
                }
                if ($locked->upgrade_from_subscription_id !== null) {
                    $subscription = $this->upgrades->apply($locked, $subscription);
                }
                if ((int) $subscription->plan_version_id !== $locked->plan_version_id || $subscription->cycle !== $locked->cycle) {
                    throw new PlanConflict('This order cannot be applied to the current subscription.');
                }

                $reference = 'razorpay:'.$locked->provider_mode.':'.$locked->provider_account.':'.$payment;
                $this->periods->handle($subscription, $reference, SaleTax::price($locked), $locked->currency);
                $captureId = DB::table('billing_captures')->insertGetId([
                    'tenant_id' => $locked->tenant_id, 'billing_order_id' => $locked->id,
                    'provider_account' => $locked->provider_account, 'provider_payment_id' => $payment,
                ]);
                $this->ledger->record('checkout', $captureId);
                $locked->forceFill(['status' => 'settled'])->save();

                return $locked;
            }, 3);
        } catch (UniqueConstraintViolationException $error) {
            throw new PlanConflict('The verified payment has already been applied.', previous: $error);
        }
    }
}
