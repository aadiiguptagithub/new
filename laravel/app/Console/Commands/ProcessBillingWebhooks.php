<?php

namespace App\Console\Commands;

use App\Domain\Billing\BillingOrder;
use App\Domain\Billing\ReconcileBillingMandate;
use App\Domain\Billing\SettleBillingCapture;
use App\Domain\Billing\UnappliedCaptures;
use App\Domain\Entitlements\EntitlementDenied;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Tenancy\TenantContext;
use App\Infrastructure\Billing\RazorpayAccount;
use App\Infrastructure\Billing\RazorpayGateway;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Support\Facades\DB;

class ProcessBillingWebhooks extends Command
{
    protected $signature = 'billing:process-webhooks';

    protected $description = 'Process a bounded batch from the durable Razorpay webhook inbox';

    public function handle(RazorpayGateway $gateway, SettleBillingCapture $settlement, ReconcileBillingMandate $mandates, TenantContext $context): int
    {
        $account = $gateway->account();
        if ($account === null) {
            return self::SUCCESS;
        }

        $rows = DB::table('billing_webhook_inbox')->whereIn('provider_account', $account->fingerprints())
            ->when($account->mode !== 'test' || ! config('billing.razorpay_test_mandates'), fn ($query) => $query->whereNull('provider_subscription_id'))
            ->where('status', 'pending')->where('available_at', '<=', now())->orderBy('available_at')->orderBy('id')->limit(15)->get();

        foreach ($rows as $row) {
            $attempt = (int) $row->attempts + 1;
            $record = DB::table('billing_webhook_inbox')->where('id', $row->id)->where('status', 'pending');
            $claimed = (clone $record)->where('attempts', $row->attempts)->where('available_at', '<=', now())
                ->update(['attempts' => $attempt, 'available_at' => now()->addMinutes(3)]);
            if ($claimed !== 1) {
                continue;
            }

            try {
                if ($row->provider_subscription_id === null) {
                    $this->settle($account, $row, $context, $settlement);
                } else {
                    $mandates->handle($account, $row);
                }
                $record->where('attempts', $attempt)->update(['status' => 'processed', 'processed_at' => now()]);
            } catch (PlanConflict|EntitlementDenied|ModelNotFoundException|RecordNotFoundException $error) {
                $record->where('attempts', $attempt)->update($attempt >= 8
                    ? ['status' => 'failed', 'processed_at' => now()]
                    : ['available_at' => now()->addMinutes(2 ** $attempt)]);
                // Money may have been captured without reaching the subscription: leave a trail
                // for finance the first time the payment is stuck and when it is given up on.
                if ($row->provider_subscription_id === null && in_array($attempt, [UnappliedCaptures::STUCK_AFTER_ATTEMPTS, 8], true)) {
                    $this->flagUnapplied($account, $row, $attempt, $error->getMessage());
                }
            } finally {
                $context->clear();
            }
        }

        return self::SUCCESS;
    }

    private function flagUnapplied(RazorpayAccount $account, object $row, int $attempt, string $reason): void
    {
        $order = DB::table('billing_orders')->whereIn('provider_account', $account->fingerprints())->where('provider_mode', $account->mode)
            ->where('provider_order_id', $row->provider_order_id)->first(['public_id', 'tenant_id']);
        if ($order === null) {
            return;
        }
        app(RecordPlatformAudit::class)->handle(null, 'billing.capture.unapplied', (string) $order->public_id, (int) $order->tenant_id, [
            'attempt' => $attempt, 'final' => $attempt >= 8, 'reason' => mb_substr($reason, 0, 200),
        ]);
    }

    private function settle(RazorpayAccount $account, object $row, TenantContext $context, SettleBillingCapture $settlement): void
    {
        $order = DB::table('billing_orders')->whereIn('provider_account', $account->fingerprints())->where('provider_mode', $account->mode)
            ->where('provider_order_id', $row->provider_order_id)->first(['id', 'tenant_id']);
        if ($order === null) {
            throw new PlanConflict('Provider order has not been reconciled.');
        }

        $context->set((int) $order->tenant_id);
        $settlement->handle($account, BillingOrder::query()->findOrFail($order->id), $row->provider_payment_id);
    }
}
