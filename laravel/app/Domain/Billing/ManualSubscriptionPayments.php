<?php

namespace App\Domain\Billing;

use App\Domain\Entitlements\BillingCycle;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\PlanPrice;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Platform\Actions\SaasEmails;
use App\Domain\Support\SupportTickets;
use App\Domain\Tenancy\TenantContext;
use App\Support\DisplayTime;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class ManualSubscriptionPayments
{
    public function __construct(private ApplyBillingPeriod $periods, private TenantContext $tenantContext, private RecordPlatformAudit $audit, private SaasInvoiceLedger $ledger, private UpgradeSubscriptionPlan $upgrades, private SupportTickets $tickets, private SaasEmails $emails, private SaleTax $tax) {}

    public function record(PlatformUser $actor, string $id, string $company, string $method, string $requestKey, ?string $transaction, ?string $path, ?string $digest): void
    {
        try {
            DB::transaction(function () use ($actor, $id, $company, $method, $requestKey, $transaction, $path, $digest): void {
                $tenant = DB::table('tenants')->where('public_id', $company)->where('status', 'active')->lockForUpdate()->firstOrFail();
                $subscription = DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->lockForUpdate()->firstOrFail();
                $version = DB::table('plan_versions')->where('id', $subscription->plan_version_id)->firstOrFail();
                $price = BillingCycle::amountFromVersion($version, (string) $subscription->cycle);
                if ($price <= 0 || $subscription->status === 'suspended') {
                    throw new PlanConflict('This subscription is unavailable for manual payment.');
                }
                if (DB::table('manual_subscription_payments')->where('tenant_id', $tenant->id)
                    ->where('subscription_id', $subscription->id)->where('state', 'pending')->exists()) {
                    throw new PlanConflict('A manual payment for this subscription is already awaiting review.');
                }

                DB::table('manual_subscription_payments')->insert([
                    'public_id' => $id, 'tenant_id' => $tenant->id, 'subscription_id' => $subscription->id, 'plan_version_id' => $version->id,
                    'subscription_revision' => $subscription->revision, 'method' => $method, 'cycle' => $subscription->cycle, 'currency' => $version->currency,
                    'transaction_reference' => $transaction === null ? null : Crypt::encryptString($transaction),
                    'transaction_digest' => $transaction === null ? null : hash('sha256', strtoupper($transaction)),
                    'proof_path' => $path, 'proof_digest' => $digest, 'recorded_by' => $actor->id,
                    'request_key_hash' => hash('sha256', strtolower($requestKey)), 'created_at' => now(), 'updated_at' => now(),
                ] + $this->tax->charge($price));
                $this->audit->handle($actor->id, 'billing.manual.recorded', $id, $tenant->id, ['method' => $method, 'state' => 'pending']);
            }, 3);
        } catch (UniqueConstraintViolationException $error) {
            throw new PlanConflict('This payment reference or submission was already recorded.', previous: $error);
        }
    }

    /** True when no other active admin can review finance entries, so this one has to close their own. */
    public static function soleReviewer(PlatformUser $actor): bool
    {
        return ! PlatformUser::query()->where('status', 'active')->whereKeyNot($actor->id)->get(['id', 'role'])
            ->contains(fn (PlatformUser $other): bool => Permission::ManageFinance->allowed(Panel::Platform, (string) $other->role));
    }

    /**
     * What approving this payment does to the days the company already paid for on another plan, in words.
     * Null when nothing paid is running or the payment is for the plan the company is on.
     */
    public static function planChange(object $payment): ?string
    {
        if ($payment->state !== 'pending' || $payment->submitted_by === null || $payment->cycle === null) {
            return null;
        }
        $subscription = DB::table('tenant_subscriptions')->where('tenant_id', $payment->tenant_id)->where('id', $payment->subscription_id)->first();
        $target = PlanVersion::query()->find($payment->plan_version_id);
        if ($subscription === null || $target === null || ((int) $subscription->plan_version_id === (int) $target->id && $subscription->cycle === $payment->cycle)) {
            return null;
        }
        $paid = PaidTimeLeft::of($subscription);

        return $paid === null ? null : 'Plan change from '.$paid->plan.'. Its '.number_format($paid->days()).' paid days left become '
            .number_format($paid->daysOn($target, (string) $payment->cycle)).' days of '.$target->name.' ('.BillingCycle::label((string) $payment->cycle)
            .'), worth the same money. If you approve today, the plan runs until '.DisplayTime::format($paid->untilWithPeriod($target, (string) $payment->cycle), 'd M Y').'.';
    }

    public function review(PlatformUser $actor, string $id, bool $approve, ?string $note = null): void
    {
        DB::transaction(function () use ($actor, $id, $approve, $note): void {
            $known = DB::table('manual_subscription_payments')->where('public_id', $id)->firstOrFail();
            $tenant = DB::table('tenants')->where('id', $known->tenant_id)->lockForUpdate()->firstOrFail();
            $payment = DB::table('manual_subscription_payments')->where('id', $known->id)->lockForUpdate()->firstOrFail();
            // Two people are required to approve whenever a second finance reviewer exists. Anyone may
            // withdraw their own entry, otherwise a mistyped payment blocks the subscription for good.
            // A payment the customer sent has no maker on our side, so any finance reviewer may close it.
            $fromCustomer = $payment->submitted_by !== null;
            $ownEntry = (int) $payment->recorded_by === $actor->id;
            if ($ownEntry && $approve && ! self::soleReviewer($actor)) {
                throw new PlanConflict('A different finance user must approve this payment. You can still reject your own entry.');
            }
            $state = $approve ? 'approved' : 'rejected';
            if ($payment->state === $state) {
                return;
            }
            if ($payment->state !== 'pending') {
                throw new PlanConflict('This payment has already been reviewed.');
            }
            $change = $approve ? self::planChange($payment) : null;
            if ($approve) {
                $subscription = DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->where('id', $payment->subscription_id)->lockForUpdate()->firstOrFail();
                if ($tenant->status !== 'active' || $subscription->status === 'suspended') {
                    throw new PlanConflict('This company or its subscription is suspended. Reactivate it, then approve the payment.');
                }
                // The revision also moves when a trial lapses or a period rolls over while the
                // payment waits for review. Only a different plan, cycle or price makes it stale.
                if ($fromCustomer) {
                    // The customer picked the plan and has paid for it: move the company to that plan first.
                    $subscription = $this->upgrades->switchTo($subscription, PlanVersion::query()->findOrFail($payment->plan_version_id), (string) $payment->cycle);
                }
                $version = DB::table('plan_versions')->where('id', $subscription->plan_version_id)->firstOrFail();
                if ((int) $subscription->plan_version_id !== (int) $payment->plan_version_id
                    || ($payment->cycle !== null && (string) $subscription->cycle !== (string) $payment->cycle)
                    || BillingCycle::amountFromVersion($version, (string) $subscription->cycle) !== SaleTax::price($payment)
                    || (string) $version->currency !== (string) $payment->currency) {
                    throw new PlanConflict('The plan, billing cycle or price changed after this payment was recorded. Reject it, then record the payment again for the current plan.');
                }
                $this->tenantContext->set((int) $tenant->id);
                try {
                    $this->periods->handle($subscription, 'manual:'.$id, SaleTax::price($payment), $payment->currency);
                } finally {
                    $this->tenantContext->clear();
                }
            }

            $note = $note === null || trim($note) === '' ? null : trim($note);
            DB::table('manual_subscription_payments')->where('id', $payment->id)->update([
                'state' => $state, 'reviewed_by' => $actor->id, 'review_note' => $note, 'reviewed_at' => now(), 'updated_at' => now(),
            ] + ($approve || $payment->transaction_digest === null ? [] : [
                // A rejected entry releases its transaction ID so the payment can be recorded again.
                'transaction_digest' => hash('sha256', 'rejected:'.$payment->public_id.':'.$payment->transaction_digest),
            ]));
            if ($approve) {
                $this->ledger->record('manual', (int) $payment->id);
            }
            if ($fromCustomer && $payment->support_ticket_id !== null) {
                $this->tickets->postPaymentDecision((int) $tenant->id, (int) $payment->support_ticket_id, $actor->id, $id, $this->decisionMessage($payment, $approve, $note));
            }
            if ($fromCustomer && ! $approve) {
                $this->emails->enqueue((int) $tenant->id, 'payment-rejected', $id, [
                    'plan' => (string) DB::table('plan_versions')->where('id', $payment->plan_version_id)->value('name'),
                    'amount' => '₹'.PlanPrice::format((int) $payment->amount_minor), 'reason' => $note ?? 'We did not find this payment in our account.',
                ]);
            }
            $this->audit->handle($actor->id, 'billing.manual.'.$state, $id, $tenant->id, ['state' => $state]
                + ($fromCustomer ? ['submitted_by' => 'customer'] : []) + ($change === null ? [] : ['plan_change' => $change]) + ($ownEntry ? ['self_reviewed' => true] : []));
        }, 3);
    }

    /** What the customer reads in the support chat after the check. */
    private function decisionMessage(object $payment, bool $approve, ?string $note): string
    {
        $plan = DB::table('plan_versions')->where('id', $payment->plan_version_id)->value('name').' ('.BillingCycle::label((string) $payment->cycle).')';
        $amount = '₹'.PlanPrice::format((int) $payment->amount_minor);
        if (! $approve) {
            return 'We could not verify your payment of '.$amount.' for '.$plan.'.'
                .($note === null ? '' : "\nReason: ".$note)
                ."\nPlease check the transaction ID and send the payment details again from Plan & Billing, or reply here.";
        }
        $endsAt = DB::table('tenant_subscriptions')->where('id', $payment->subscription_id)->value('ends_at');

        return 'Payment verified. We received '.$amount.' for '.$plan.'. Your plan is active until '.DisplayTime::format($endsAt, 'd M Y').'.'
            .($note === null ? '' : "\nNote: ".$note);
    }
}
