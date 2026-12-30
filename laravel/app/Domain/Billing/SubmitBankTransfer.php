<?php

namespace App\Domain\Billing;

use App\Domain\Entitlements\BillingCycle;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\PlanPrice;
use App\Domain\Support\SupportTickets;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A company owner paid by bank transfer and sends the transaction ID with a screenshot. It opens a
 * support chat and waits there, and on the Manual payments page, until the SaaS admin checks it.
 */
class SubmitBankTransfer
{
    public function __construct(
        private TenantContext $context,
        private PaymentMethods $methods,
        private UpgradeSubscriptionPlan $upgrades,
        private SupportTickets $tickets,
        private SaleTax $tax,
    ) {}

    /** The support chat of a request that was already accepted, so a double click changes nothing. */
    public function replay(User $actor, string $requestKey): ?string
    {
        return DB::table('manual_subscription_payments as payments')
            ->join('support_tickets', 'support_tickets.id', '=', 'payments.support_ticket_id')
            ->where('payments.tenant_id', $this->context->id())->where('payments.submitted_by', $actor->id)
            ->where('payments.request_key_hash', $this->keyHash($requestKey))->value('support_tickets.public_id');
    }

    /**
     * @param  array{path: string, name: string, mime: string, bytes: int, digest: string}  $proof
     * @return string public ID of the support chat
     */
    public function handle(User $actor, string $id, string $versionId, string $cycle, string $requestKey, string $transaction, array $proof, ?string $note): string
    {
        abort_if($this->methods->bankAccount() === null, 503, 'Bank transfer is switched off right now. Please contact support.');

        try {
            return DB::transaction(function () use ($actor, $id, $versionId, $cycle, $requestKey, $transaction, $proof, $note): string {
                $tenantId = $this->context->id();
                DB::table('tenants')->where('id', $tenantId)->where('status', 'active')->lockForUpdate()->firstOrFail();
                $subscription = DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->lockForUpdate()->first();
                if ($subscription === null || $subscription->status === 'suspended') {
                    throw new PlanConflict('Your subscription is on hold. Please contact support before paying.');
                }
                $version = $this->version($subscription, $versionId, $cycle);
                $price = $version->amountForCycle($cycle);
                if ($price < 100) {
                    throw ValidationException::withMessages(['cycle' => 'Choose a plan cycle priced at ₹1 or more.']);
                }
                if (DB::table('manual_subscription_payments')->where('tenant_id', $tenantId)
                    ->where('subscription_id', $subscription->id)->where('state', 'pending')->exists()) {
                    throw new PlanConflict('A payment for your subscription is already being verified. You can follow it in Support.');
                }
                $this->upgrades->ensureCapacity($tenantId, $version);

                $charge = $this->tax->charge($price);
                $breakup = $this->tax->breakup($price);
                $label = $version->name.' ('.BillingCycle::label($cycle).')';
                $lines = [
                    'Payment sent by bank transfer. Please verify.',
                    'Plan: '.$label,
                    'Amount: ₹'.PlanPrice::format($charge['amount_minor']).($breakup === null ? '' : ' ('.$breakup.')'),
                    'Transaction ID / UTR: '.$transaction,
                ];
                if ($note !== null && trim($note) !== '') {
                    $lines[] = 'Note: '.trim($note);
                }
                $ticket = $this->tickets->create($actor->id, strtolower($requestKey), Str::limit('Bank transfer payment - '.$label, 157), implode("\n", $lines), $proof);

                DB::table('manual_subscription_payments')->insert([
                    'public_id' => $id, 'tenant_id' => $tenantId, 'subscription_id' => $subscription->id, 'plan_version_id' => $version->id,
                    'subscription_revision' => $subscription->revision, 'method' => 'bank_transfer', 'cycle' => $cycle, 'currency' => $version->currency,
                    'transaction_reference' => Crypt::encryptString($transaction),
                    'transaction_digest' => hash('sha256', strtoupper($transaction)),
                    'proof_path' => $proof['path'], 'proof_digest' => $proof['digest'],
                    'submitted_by' => $actor->id,
                    'support_ticket_id' => DB::table('support_tickets')->where('tenant_id', $tenantId)->where('public_id', $ticket)->value('id'),
                    'request_key_hash' => $this->keyHash($requestKey), 'created_at' => now(), 'updated_at' => now(),
                ] + $charge);

                return $ticket;
            }, 3);
        } catch (UniqueConstraintViolationException $error) {
            throw ValidationException::withMessages(['transaction_id' => 'This transaction ID was already sent. Check it, or follow the earlier payment in Support.']);
        }
    }

    /** The plan on sale the customer picked, or the plan and price the company is already on. */
    private function version(object $subscription, string $versionId, string $cycle): PlanVersion
    {
        $version = PlanVersion::query()->where('public_id', $versionId)->first();
        if ($version === null) {
            throw ValidationException::withMessages(['plan_version' => 'Choose a published paid plan.']);
        }
        if ((int) $version->id === (int) $subscription->plan_version_id) {
            if ($cycle === $subscription->cycle && ! $this->upgrades->payable($subscription)) {
                throw new PlanConflict('Your current plan is already paid. You can renew it when the period is about to end.');
            }

            return $version;
        }
        if (! Plan::query()->onSale()->whereKey($version->plan_id)->where('published_version_id', $version->id)->exists()) {
            throw ValidationException::withMessages(['plan_version' => 'This plan is not on sale any more. Choose another plan.']);
        }

        return $version;
    }

    private function keyHash(string $requestKey): string
    {
        return hash('sha256', strtolower($requestKey));
    }
}
