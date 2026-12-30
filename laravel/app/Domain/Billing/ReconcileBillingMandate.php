<?php

namespace App\Domain\Billing;

use App\Domain\Entitlements\Actions\ManageSubscriptions;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Tenancy\TenantContext;
use App\Infrastructure\Billing\RazorpayAccount;
use App\Infrastructure\Billing\RazorpayGateway;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class ReconcileBillingMandate
{
    public function __construct(
        private RazorpayGateway $gateway,
        private ManageSubscriptions $subscriptions,
        private TenantContext $context,
        private SaasInvoiceLedger $ledger,
        private SaleTax $tax,
    ) {}

    public function link(RazorpayAccount $account, string $subscriptionId, string $providerId): void
    {
        $local = DB::table('tenant_subscriptions')->where('public_id', $subscriptionId)->first();
        $remote = $this->gateway->fetchSubscription($account, $providerId);
        $planId = $remote['plan_id'] ?? null;
        if ($local === null || $remote === null || data_get($remote, 'notes.atelier_subscription') !== $subscriptionId
            || ($remote['quantity'] ?? null) !== 1 || ! is_string($planId)
            || ! in_array($remote['status'] ?? null, ['authenticated', 'active'], true)) {
            throw new PlanConflict('A customer-authorized test mandate for this subscription is required.');
        }

        $plan = $this->gateway->fetchSubscriptionPlan($account, $planId);
        try {
            DB::transaction(function () use ($local, $remote, $planId, $plan, $account, $providerId): void {
                DB::table('tenants')->where('id', $local->tenant_id)->where('status', 'active')->lockForUpdate()->firstOrFail();
                $subscription = DB::table('tenant_subscriptions')->where('id', $local->id)->lockForUpdate()->firstOrFail();
                $version = PlanVersion::query()->findOrFail($subscription->plan_version_id);
                $price = $version->amountForCycle($subscription->cycle);
                $charge = $this->tax->charge($price);
                if ($price < 100 || $subscription->status === 'suspended' || ($plan['interval'] ?? null) !== 1
                    || ($plan['period'] ?? null) !== ($subscription->cycle === 'annual' ? 'yearly' : 'monthly')
                    || data_get($plan, 'item.amount') !== $charge['amount_minor'] || data_get($plan, 'item.currency') !== $version->currency) {
                    throw new PlanConflict('The test mandate must match the current paid plan, price and cycle.');
                }

                $existing = DB::table('billing_mandates')->where('tenant_id', $subscription->tenant_id)->first();
                if ($existing !== null) {
                    if ($account->ownsFingerprint($existing->provider_account) && $existing->provider_subscription_id === $providerId
                        && $existing->provider_plan_id === $planId && (int) $existing->plan_version_id === $version->id && $existing->cycle === $subscription->cycle) {
                        return;
                    }
                    throw new PlanConflict('This workspace already has a different test mandate.');
                }
                DB::table('billing_mandates')->insert([
                    'tenant_id' => $subscription->tenant_id, 'subscription_id' => $subscription->id,
                    'plan_version_id' => $version->id, 'cycle' => $subscription->cycle, 'currency' => $version->currency,
                    'provider_account' => $account->fingerprint(), 'provider_subscription_id' => $providerId, 'provider_plan_id' => $planId,
                    'state' => $remote['status'], 'created_at' => now(), 'updated_at' => now(),
                ] + $charge);
            }, 3);
        } catch (UniqueConstraintViolationException $error) {
            throw new PlanConflict('This test mandate is already assigned.', previous: $error);
        }
    }

    public function handle(RazorpayAccount $account, object $event): void
    {
        $mandate = DB::table('billing_mandates')->whereIn('provider_account', $account->fingerprints())
            ->where('provider_subscription_id', $event->provider_subscription_id)->first();
        if ($mandate === null) {
            throw new PlanConflict('The test mandate has not been linked.');
        }
        $remote = $this->gateway->fetchSubscription($account, $mandate->provider_subscription_id);
        $state = $remote['status'] ?? null;
        if (($remote['plan_id'] ?? null) !== $mandate->provider_plan_id || ($remote['quantity'] ?? null) !== 1
            || ! in_array($state, ['authenticated', 'active', 'pending', 'halted', 'paused', 'cancelled', 'completed', 'expired'], true)) {
            throw new PlanConflict('Provider mandate state could not be reconciled.');
        }

        $invoice = $event->event_type === 'subscription.charged' ? $this->verifiedInvoice($account, $mandate, $event->provider_payment_id) : null;
        try {
            DB::transaction(function () use ($mandate, $event, $state, $invoice, $account): void {
                DB::table('tenants')->where('id', $mandate->tenant_id)->where('status', 'active')->lockForUpdate()->firstOrFail();
                $locked = DB::table('billing_mandates')->where('id', $mandate->id)->lockForUpdate()->firstOrFail();
                if ((int) $event->provider_event_at > (int) $locked->last_event_at) {
                    DB::table('billing_mandates')->where('id', $locked->id)->update([
                        'state' => $state, 'last_event_at' => $event->provider_event_at, 'updated_at' => now(),
                    ]);
                }
                if ($invoice !== null) {
                    $this->recordCharge($locked, $invoice, $account->fingerprints());
                }
            }, 3);
        } catch (UniqueConstraintViolationException $error) {
            throw new PlanConflict('The test payment or period was already recorded.', previous: $error);
        }
    }

    private function verifiedInvoice(RazorpayAccount $account, object $mandate, string $paymentId): array
    {
        $payment = $this->gateway->fetchPayment($account, $paymentId);
        $invoiceId = $payment['invoice_id'] ?? null;
        $amount = (int) $mandate->amount_minor;
        if (! is_string($invoiceId) || ($payment['status'] ?? null) !== 'captured' || ($payment['captured'] ?? null) !== true
            || ($payment['amount_refunded'] ?? null) !== 0 || ($payment['amount'] ?? null) !== $amount
            || ($payment['currency'] ?? null) !== $mandate->currency || ! is_string($payment['order_id'] ?? null)) {
            throw new PlanConflict('The recurring payment has not been captured for the expected amount.');
        }

        $invoice = $this->gateway->fetchSubscriptionInvoice($account, $invoiceId);
        $start = $invoice['billing_start'] ?? null;
        $end = $invoice['billing_end'] ?? null;
        if ($invoice === null || ($invoice['subscription_id'] ?? null) !== $mandate->provider_subscription_id
            || ($invoice['payment_id'] ?? null) !== $paymentId || ($invoice['order_id'] ?? null) !== $payment['order_id']
            || ($invoice['status'] ?? null) !== 'paid' || ($invoice['amount_paid'] ?? null) !== $amount || ($invoice['amount'] ?? null) !== $amount
            || ($invoice['currency'] ?? null) !== $mandate->currency || ($invoice['amount_due'] ?? null) !== 0
            || ! is_int($start) || ! is_int($end) || $start < 1 || $end > 4102444800
            || ($end - $start) < ($mandate->cycle === 'annual' ? 364 : 27) * 86400) {
            throw new PlanConflict('The provider invoice does not match the mandate and captured payment.');
        }

        return ['payment' => $paymentId, 'invoice' => $invoiceId, 'order' => $payment['order_id'],
            'start' => CarbonImmutable::createFromTimestampUTC($start), 'end' => CarbonImmutable::createFromTimestampUTC($end)];
    }

    private function recordCharge(object $mandate, array $invoice, array $accounts): void
    {
        $existing = DB::table('billing_mandate_charges')->whereIn('provider_account', $accounts)
            ->where('provider_payment_id', $invoice['payment'])->first();
        if ($existing !== null) {
            if ((int) $existing->mandate_id !== (int) $mandate->id || $existing->provider_invoice_id !== $invoice['invoice']) {
                throw new PlanConflict('This recurring payment belongs to a different mandate.');
            }

            return;
        }
        $subscription = DB::table('tenant_subscriptions')->where('tenant_id', $mandate->tenant_id)->where('id', $mandate->subscription_id)
            ->lockForUpdate()->firstOrFail();
        if ((int) $subscription->plan_version_id !== (int) $mandate->plan_version_id || $subscription->cycle !== $mandate->cycle
            || DB::table('billing_orders')->whereIn('provider_account', $accounts)
                ->where('provider_order_id', $invoice['order'])->exists()) {
            throw new PlanConflict('This charge does not match the current recurring subscription.');
        }

        $charge = DB::table('billing_mandate_charges')->insertGetId([
            'tenant_id' => $mandate->tenant_id, 'mandate_id' => $mandate->id, 'provider_account' => $mandate->provider_account,
            'provider_payment_id' => $invoice['payment'], 'provider_invoice_id' => $invoice['invoice'],
            'period_start' => $invoice['start'], 'period_end' => $invoice['end'],
        ]);
        $this->ledger->record('mandate', $charge);

        if ($invoice['end']->isPast()) {
            return;
        }
        $this->context->set((int) $mandate->tenant_id);
        $grace = CarbonImmutable::parse($subscription->ends_at, 'UTC')->diffInDays(CarbonImmutable::parse($subscription->grace_ends_at, 'UTC'));
        $this->subscriptions->activateVerifiedPeriod(new VerifiedBillingPeriod(
            'razorpay:test:'.$mandate->provider_account.':'.$invoice['payment'],
            (int) $mandate->tenant_id, (int) $mandate->plan_version_id, $mandate->cycle, $mandate->currency,
            SaleTax::price($mandate), $invoice['start'], (int) $grace, $invoice['end'],
        ));
    }
}
