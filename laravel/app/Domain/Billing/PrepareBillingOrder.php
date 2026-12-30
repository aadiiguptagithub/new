<?php

namespace App\Domain\Billing;

use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Infrastructure\Billing\RazorpayAccount;
use App\Infrastructure\Billing\RazorpayGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PrepareBillingOrder
{
    /** The largest order the billing_orders table takes, in paise. */
    private const MOST = 999_999_999;

    public function __construct(private TenantContext $context, private RazorpayGateway $gateway, private UpgradeSubscriptionPlan $upgrades, private SaleTax $tax) {}

    public function handle(RazorpayAccount $account, string $versionId, string $cycle, string $key, ?int $subscriptionRevision = null): BillingOrder
    {
        [$order, $created] = DB::transaction(function () use ($account, $versionId, $cycle, $key, $subscriptionRevision): array {
            $tenantId = $this->context->id();
            Tenant::query()->whereKey($tenantId)->where('status', 'active')->lockForUpdate()->firstOrFail();
            $keyHash = hash('sha256', strtolower($key));
            $alias = DB::table('billing_order_requests')->where('tenant_id', $tenantId)->where('request_key_hash', $keyHash)->value('billing_order_id');
            $order = $alias === null
                ? BillingOrder::query()->with('planVersion')->where('request_key_hash', $keyHash)->first()
                : BillingOrder::query()->with('planVersion')->findOrFail($alias);
            if ($order !== null) {
                if ($order->planVersion->public_id !== $versionId || $order->cycle !== $cycle || $order->provider_mode !== $account->mode || ! $account->ownsFingerprint($order->provider_account)) {
                    throw new PlanConflict('This checkout key is already bound to a different request or payment account.');
                }

                return [$order, false];
            }

            $assignment = DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->first();
            if ($assignment === null || $assignment->status === 'suspended') {
                throw new PlanConflict('Your subscription is on hold. Please contact support before paying.');
            }
            $version = PlanVersion::query()->where('public_id', $versionId)->first();
            if ($version === null) {
                throw ValidationException::withMessages(['plan_version' => 'Choose a published paid plan.']);
            }
            if ($subscriptionRevision !== null && $subscriptionRevision !== (int) $assignment->revision) {
                throw new PlanConflict('The subscription changed. Open the current subscription page before starting checkout.');
            }
            $current = (int) $version->id === (int) $assignment->plan_version_id;
            if ($current && $cycle === $assignment->cycle && $version->amountForCycle($cycle) >= 100) {
                // Paying for the plan the company is already on: a paid trial, or a renewal that is due.
                if (! $this->upgrades->payable($assignment)) {
                    throw new PlanConflict($this->upgrades->paidUntil($assignment));
                }
            } elseif (! $this->upgrades->eligible($assignment) && ! $this->upgrades->changeable($assignment)) {
                throw new PlanConflict('Automatic payment is still on for your plan. Ask support to stop it first.');
            } elseif (! $current) {
                // The company keeps the plan version and price it was given, even when a newer one is on sale.
                $published = Plan::query()->onSale()->whereKey($version->plan_id)
                    ->where('published_version_id', $version->id)->lockForUpdate()->first(['id']);
                if ($published === null) {
                    throw ValidationException::withMessages(['plan_version' => 'This subscription plan is unavailable for checkout.']);
                }
            }
            $price = $version->amountForCycle($cycle);
            if ($price < 100) {
                throw ValidationException::withMessages(['cycle' => 'Choose a plan cycle priced at ₹1 or more.']);
            }
            $charge = $this->tax->charge($price);
            if ($charge['amount_minor'] > self::MOST) {
                throw ValidationException::withMessages(['cycle' => 'This amount is too large for online payment. Please pay by bank transfer.']);
            }

            $this->upgrades->ensureCapacity($tenantId, $version);
            if (DB::table('manual_subscription_payments')->where('tenant_id', $tenantId)->where('subscription_id', $assignment->id)->where('state', 'pending')->exists()) {
                throw new PlanConflict('A payment you sent is being verified. Please wait for that before you pay again.');
            }
            $openOrder = BillingOrder::query()->where('upgrade_from_subscription_id', $assignment->id)->where('upgrade_from_version_id', $assignment->plan_version_id)
                ->whereIn('status', ['creating', 'reconciling', 'ready'])->orderBy('id')->first();
            if ($openOrder !== null) {
                if ($openOrder->provider_mode !== $account->mode || ! $account->ownsFingerprint($openOrder->provider_account)) {
                    throw new PlanConflict('The previous order belongs to a different payment account and needs reconciliation.');
                }
                if ($openOrder->plan_version_id !== $version->id || $openOrder->cycle !== $cycle) {
                    throw new PlanConflict('Resolve the existing checkout before starting a different plan upgrade.');
                }
                if ($openOrder->amount_minor !== $charge['amount_minor']) {
                    throw new PlanConflict('The GST changed after your open checkout order was made. Cancel that order, then pay again.');
                }
                DB::table('billing_order_requests')->insert([
                    'tenant_id' => $tenantId, 'billing_order_id' => $openOrder->id, 'request_key_hash' => $keyHash,
                ]);

                return [$openOrder, false];
            }

            $order = new BillingOrder;
            $order->forceFill([
                'public_id' => (string) Str::ulid(), 'plan_version_id' => $version->id, 'cycle' => $cycle,
                'request_key_hash' => $keyHash, 'currency' => $version->currency,
                'provider_account' => $account->fingerprint(), 'provider_mode' => $account->mode, 'status' => 'creating',
                'upgrade_from_subscription_id' => $assignment->id, 'upgrade_from_version_id' => $assignment->plan_version_id,
                'upgrade_from_revision' => $assignment->revision,
            ] + $charge)->save();

            return [$order, true];
        }, 3);

        return $this->resolveProviderOrder($account, $order, $created);
    }

    public function reconcile(RazorpayAccount $account, BillingOrder $order): BillingOrder
    {
        if ($order->provider_mode !== $account->mode || ! $account->ownsFingerprint($order->provider_account)) {
            throw new PlanConflict('This checkout belongs to a different payment account.');
        }

        return $this->resolveProviderOrder($account, $order, false);
    }

    public function cancel(BillingOrder $order): BillingOrder
    {
        $account = $this->gateway->account();
        if ($account !== null && $order->provider_mode === $account->mode && $account->ownsFingerprint($order->provider_account)) {
            // An order still waiting for its Razorpay ID is looked up once more, so a payment made
            // on it is not missed. A found ID is saved together with the "ready" status it belongs to.
            if ($order->status === 'reconciling') {
                $order = $this->resolveProviderOrder($account, $order, false);
            }
            if ($order->provider_order_id !== null) {
                $paidState = $this->gateway->hasPaidOrAuthorizedPayment($account, $order);
                if ($paidState === true) {
                    throw new PlanConflict('Razorpay already has an authorized or captured payment for this order. Wait a moment for confirmation instead of cancelling.');
                }
                if ($paidState === null) {
                    throw new PlanConflict('Could not verify payment status with Razorpay right now. Please try again in a moment.');
                }
            }
        }

        return DB::transaction(function () use ($order): BillingOrder {
            $tenantId = $this->context->id();
            Tenant::query()->whereKey($tenantId)->where('status', 'active')->lockForUpdate()->firstOrFail();
            $locked = BillingOrder::query()->where('tenant_id', $tenantId)->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'cancelled') {
                return $locked;
            }
            if ($locked->status === 'settled' || DB::table('billing_captures')->where('billing_order_id', $locked->id)->exists()) {
                throw new PlanConflict('This order already has a recorded payment and cannot be cancelled.');
            }
            if (! in_array($locked->status, ['creating', 'reconciling', 'ready'], true)) {
                throw new PlanConflict('Only pending checkout orders can be cancelled.');
            }
            $locked->forceFill(['status' => 'cancelled'])->save();

            return $locked->refresh();
        }, 3);
    }

    private function resolveProviderOrder(RazorpayAccount $account, BillingOrder $order, bool $created): BillingOrder
    {
        if ($order->provider_order_id !== null) {
            return $order;
        }

        $providerId = $created ? $this->gateway->createOrder($account, $order) : $this->gateway->reconcile($account, $order);
        DB::transaction(function () use ($order, $providerId): void {
            $locked = BillingOrder::query()->whereKey($order->id)->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }
            if ($providerId !== null) {
                $update = [];
                if ($locked->provider_order_id === null) {
                    $update['provider_order_id'] = $providerId;
                }
                if (in_array($locked->status, ['creating', 'reconciling'], true)) {
                    $update['status'] = 'ready';
                }
                if ($update !== []) {
                    BillingOrder::query()->whereKey($locked->id)->update($update);
                }
            } elseif ($locked->status === 'creating') {
                BillingOrder::query()->whereKey($locked->id)->update(['status' => 'reconciling']);
            }
        }, 3);

        return $order->refresh();
    }
}
