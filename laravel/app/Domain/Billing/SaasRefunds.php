<?php

namespace App\Domain\Billing;

use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Platform\Actions\SaasEmails;
use App\Infrastructure\Billing\RazorpayGateway;
use App\Support\Money;
use App\Support\ReadableId;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SaasRefunds
{
    public function __construct(private RazorpayGateway $gateway, private RecordPlatformAudit $audit, private SaasEmails $emails) {}

    public function record(PlatformUser $actor, object $invoice, string $reference, ?int $manualAmount, string $requestKey): void
    {
        $keyHash = hash('sha256', strtolower($requestKey));
        $referenceHash = hash('sha256', ($invoice->channel === 'razorpay' ? 'razorpay:' : 'manual:').strtoupper($reference));
        $prior = $this->submission($actor, $keyHash);
        if ($prior !== null) {
            $this->assertSameSubmission($prior, $invoice, $referenceHash, $manualAmount);

            return;
        }
        $amount = $invoice->channel === 'razorpay' ? $this->verifiedProviderAmount($invoice, $reference) : $manualAmount;
        if ($amount === null || $amount < 1) {
            throw new PlanConflict('A positive refund amount is required.');
        }

        try {
            DB::transaction(function () use ($actor, $invoice, $reference, $amount, $manualAmount, $keyHash, $referenceHash): void {
                $locked = DB::table('saas_invoices')->where('id', $invoice->id)->lockForUpdate()->firstOrFail();
                if ($locked->cancelled_at !== null) {
                    throw new PlanConflict('Cancelled or voided invoices cannot be refunded.');
                }
                $prior = $this->submission($actor, $keyHash);
                if ($prior !== null) {
                    $this->assertSameSubmission($prior, $locked, $referenceHash, $manualAmount);

                    return;
                }
                $reserved = DB::table('saas_refunds')->where('invoice_id', $locked->id)->whereIn('state', ['pending', 'approved'])->sum('amount_minor');
                if ($amount > (int) $locked->amount_minor - (int) $reserved) {
                    throw new PlanConflict('The refund exceeds the remaining paid amount.');
                }
                $publicId = (string) Str::ulid();
                DB::table('saas_refunds')->insert([
                    'public_id' => $publicId, 'tenant_id' => $locked->tenant_id, 'invoice_id' => $locked->id,
                    'reference' => Crypt::encryptString($reference), 'reference_hash' => $referenceHash, 'amount_minor' => $amount,
                    'recorded_by' => $actor->id, 'request_key_hash' => $keyHash, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $this->audit->handle($actor->id, 'billing.refund.recorded', $publicId, KeptInvoices::tenantId($locked),
                    ['invoice' => $locked->number, 'amount_minor' => $amount, 'currency' => $locked->currency]);
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            $prior = $this->submission($actor, $keyHash);
            if ($prior !== null) {
                $this->assertSameSubmission($prior, $invoice, $referenceHash, $manualAmount);

                return;
            }
            throw new PlanConflict('This refund reference was already recorded.', previous: $exception);
        }
    }

    public function review(PlatformUser $actor, object $invoice, string $publicId, string $decision): void
    {
        $refunds = static fn () => DB::table('saas_refunds')->where('invoice_id', $invoice->id)->where('tenant_id', $invoice->tenant_id);
        $known = $refunds()->where('public_id', $publicId)->firstOrFail();
        $state = $decision === 'approve' ? 'approved' : 'rejected';
        if (! $this->needsReview($actor, $known, $state)) {
            return;
        }
        if ($state === 'approved' && $invoice->channel === 'razorpay'
            && $this->verifiedProviderAmount($invoice, Crypt::decryptString($known->reference)) !== (int) $known->amount_minor) {
            throw new PlanConflict('The verified refund amount changed. Reconcile the payment before approving.');
        }

        DB::transaction(function () use ($actor, $invoice, $refunds, $known, $state): void {
            $locked = DB::table('saas_invoices')->where('id', $invoice->id)->lockForUpdate()->firstOrFail();
            if ($locked->cancelled_at !== null && $state === 'approved') {
                throw new PlanConflict('Cancelled or voided invoices cannot have refunds approved.');
            }
            $refund = $refunds()->where('id', $known->id)->lockForUpdate()->firstOrFail();
            if (! $this->needsReview($actor, $refund, $state)) {
                return;
            }
            if ($state === 'approved' && (int) $refund->amount_minor > (int) $locked->amount_minor
                - (int) $refunds()->where('state', 'approved')->sum('amount_minor')) {
                throw new PlanConflict('The refund exceeds the remaining paid amount.');
            }
            $this->saveReview($refunds()->where('id', $refund->id), $state, $actor);
            $this->audit->handle($actor->id, 'billing.refund.'.$state, $refund->public_id, KeptInvoices::tenantId($locked),
                ['invoice' => $locked->number, 'amount_minor' => (int) $refund->amount_minor, 'currency' => $locked->currency]
                + ((int) $refund->recorded_by === $actor->id ? ['self_reviewed' => true] : []));
            // A deleted company has nobody left to write to.
            if ($state === 'approved' && ! KeptInvoices::isKept($locked)) {
                $this->emails->enqueue((int) $locked->tenant_id, 'refund-approved', (string) $refund->public_id, [
                    'amount' => Money::format((int) $refund->amount_minor, (string) $locked->currency),
                    'invoice_no' => ReadableId::invoice($locked->number, $locked->issued_at, (int) $locked->id),
                ]);
            }
        }, 3);
    }

    private function submission(PlatformUser $actor, string $keyHash): ?object
    {
        return DB::table('saas_refunds')->where('recorded_by', $actor->id)->where('request_key_hash', $keyHash)->first();
    }

    private function assertSameSubmission(object $prior, object $invoice, string $referenceHash, ?int $manualAmount): void
    {
        if ((int) $prior->invoice_id !== (int) $invoice->id || ! hash_equals($prior->reference_hash, $referenceHash)
            || ($manualAmount !== null && (int) $prior->amount_minor !== $manualAmount)) {
            throw new PlanConflict('This refund request key is already in use.');
        }
    }

    private function saveReview(Builder $refund, string $state, PlatformUser $actor): void
    {
        try {
            $refund->update(['state' => $state, 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'updated_at' => now()]);
        } catch (QueryException $exception) {
            // A database without the update of 30 December 2026 still insists on a second person.
            if (str_contains($exception->getMessage(), 'saas_refunds_review_check')) {
                throw new PlanConflict('Run the latest database update first, or let another finance user review this refund.');
            }
            throw $exception;
        }
    }

    private function needsReview(PlatformUser $actor, object $refund, string $state): bool
    {
        // Two people whenever a second finance reviewer exists. Anyone may withdraw their own entry.
        if ((int) $refund->recorded_by === $actor->id && $state === 'approved' && ! ManualSubscriptionPayments::soleReviewer($actor)) {
            throw new PlanConflict('A different finance user must approve this refund. You can still reject your own entry.');
        }
        if ($refund->state !== 'pending' && $refund->state !== $state) {
            throw new PlanConflict('This refund has already been reviewed.');
        }

        return $refund->state === 'pending';
    }

    private function verifiedProviderAmount(object $invoice, string $reference): int
    {
        $account = $this->gateway->account();
        if ($account === null || ! $account->ownsFingerprint((string) $invoice->provider_account)) {
            throw new PlanConflict('The original Razorpay merchant and mode must be configured.');
        }
        $refund = $this->gateway->fetchRefund($account, $reference);
        $amount = $refund['amount'] ?? null;
        if (($refund['status'] ?? null) !== 'processed' || ($refund['payment_id'] ?? null) !== $invoice->provider_payment_id
            || ($refund['currency'] ?? null) !== $invoice->currency || ! is_int($amount) || $amount < 1) {
            throw new PlanConflict('Razorpay has not verified a processed refund for this invoice.');
        }

        return $amount;
    }
}
