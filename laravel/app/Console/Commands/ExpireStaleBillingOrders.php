<?php

namespace App\Console\Commands;

use App\Domain\Billing\BillingOrder;
use App\Domain\Billing\PrepareBillingOrder;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Throwable;

class ExpireStaleBillingOrders extends Command
{
    /** A checkout nobody finished within this many days is closed. */
    public const STALE_AFTER_DAYS = 7;

    protected $signature = 'billing:expire-orders';

    protected $description = 'Close checkout orders that were started but never paid';

    public function handle(PrepareBillingOrder $orders, TenantContext $context): int
    {
        $closed = 0;
        $failed = 0;
        $stale = DB::table('billing_orders')->whereIn('status', ['creating', 'reconciling', 'ready'])
            ->where('created_at', '<', now()->subDays(self::STALE_AFTER_DAYS))->select(['id', 'tenant_id', 'public_id']);

        // Every stale order gets its turn in each run, so one that cannot be closed never holds up the rest.
        foreach ($stale->lazyById(50) as $row) {
            try {
                $context->set((int) $row->tenant_id);
                // cancel() asks the payment provider first and refuses when a payment exists or the
                // provider cannot be reached, so an order someone did pay is never closed here. A
                // payment that arrives after closing is still applied by the webhook settlement.
                $orders->cancel(BillingOrder::query()->findOrFail($row->id));
                $closed++;
            } catch (PlanConflict|ModelNotFoundException) {
                // Paid, unverifiable right now, or the company is not active: leave it for the next run.
            } catch (Throwable $error) {
                // Anything else is reported with the order it happened on, and the run moves on.
                report($error);
                $this->warn("Order {$row->public_id} could not be closed (".class_basename($error).') and was skipped.');
                $failed++;
            } finally {
                $context->clear();
            }
        }

        $this->info("Closed {$closed} unpaid checkout order(s).");
        if ($failed > 0) {
            $this->warn("{$failed} order(s) could not be closed; the errors are in the application log.");
        }

        return self::SUCCESS;
    }
}
