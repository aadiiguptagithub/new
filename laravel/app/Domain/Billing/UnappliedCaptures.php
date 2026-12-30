<?php

namespace App\Domain\Billing;

use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Razorpay payments that were captured but could not be applied to the company's subscription,
 * for example because the plan was changed between checkout and settlement. Finance sees them,
 * fixes the subscription and retries, or refunds the customer in Razorpay.
 */
class UnappliedCaptures
{
    /** A capture counts as stuck once this many settlement attempts have failed. */
    public const STUCK_AFTER_ATTEMPTS = 3;

    public function __construct(private RecordPlatformAudit $audit) {}

    public function query(): Builder
    {
        return DB::table('billing_webhook_inbox as inbox')
            ->join('billing_orders as orders', function ($join): void {
                $join->on('orders.provider_order_id', '=', 'inbox.provider_order_id')
                    ->on('orders.provider_account', '=', 'inbox.provider_account');
            })
            ->join('tenants', 'tenants.id', '=', 'orders.tenant_id')
            ->whereNull('inbox.provider_subscription_id')
            ->whereNotNull('inbox.provider_payment_id')
            ->where('orders.status', '<>', 'settled')
            ->where(fn (Builder $stuck) => $stuck->where('inbox.status', 'failed')
                ->orWhere(fn (Builder $retrying) => $retrying->where('inbox.status', 'pending')
                    ->where('inbox.attempts', '>=', self::STUCK_AFTER_ATTEMPTS)))
            ->whereNotExists(fn (Builder $applied) => $applied->selectRaw('1')->from('billing_captures as captures')
                ->whereColumn('captures.billing_order_id', 'orders.id')->whereColumn('captures.tenant_id', 'orders.tenant_id'));
    }

    /** Puts the stuck events of one order back in the settlement queue. */
    public function retry(PlatformUser $actor, string $orderPublicId): int
    {
        return DB::transaction(function () use ($actor, $orderPublicId): int {
            $order = DB::table('billing_orders')->where('public_id', $orderPublicId)->lockForUpdate()->firstOrFail();
            $ids = $this->query()->where('orders.id', $order->id)->pluck('inbox.id');
            if ($ids->isEmpty()) {
                return 0;
            }
            $queued = DB::table('billing_webhook_inbox')->whereIn('id', $ids)
                ->update(['status' => 'pending', 'attempts' => 0, 'available_at' => now(), 'processed_at' => null]);
            $this->audit->handle($actor->id, 'billing.capture.retry', (string) $order->public_id, (int) $order->tenant_id, ['events' => $queued]);

            return $queued;
        }, 3);
    }
}
