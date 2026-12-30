<?php

namespace App\Domain\Billing;

use App\Domain\Entitlements\BillingCycle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class SaasFinanceReport
{
    public function __construct(private SaleTax $tax) {}

    public function activity(CarbonImmutable $from, CarbonImmutable $until, ?string $cycle, ?string $kind = null): Builder
    {
        $payments = DB::table('saas_invoices as invoice')->whereNull('invoice.cancelled_at')->selectRaw("
            CONCAT('paid-', invoice.id) AS event_key, 'paid' AS kind, invoice.number AS reference,
            invoice.number AS invoice_number, invoice.id AS invoice_id, invoice.company_name, invoice.plan_name, invoice.cycle,
            invoice.amount_minor, invoice.currency, invoice.issued_at AS occurred_at
        ");
        $refunds = DB::table('saas_refunds as refund')->join('saas_invoices as invoice', function ($join) {
            $join->on('invoice.id', '=', 'refund.invoice_id')->on('invoice.tenant_id', '=', 'refund.tenant_id');
        })->whereNull('invoice.cancelled_at')->where('refund.state', 'approved')->selectRaw("
            CONCAT('refund-', refund.id) AS event_key, 'refunded' AS kind, invoice.number AS reference, invoice.number AS invoice_number, invoice.id AS invoice_id, invoice.company_name,
            invoice.plan_name, invoice.cycle, refund.amount_minor, invoice.currency, refund.reviewed_at AS occurred_at
        ");
        $orders = DB::table('billing_orders as billing')
            ->join('tenant_subscriptions as subscription', function ($join) {
                $join->on('subscription.id', '=', 'billing.upgrade_from_subscription_id')
                    ->on('subscription.tenant_id', '=', 'billing.tenant_id')
                    ->on('subscription.plan_version_id', '=', 'billing.upgrade_from_version_id');
            })
            ->join('tenants as company', 'company.id', '=', 'billing.tenant_id')
            ->join('plan_versions as version', 'version.id', '=', 'billing.plan_version_id')
            ->join('plan_versions as current_version', 'current_version.id', '=', 'subscription.plan_version_id')
            ->where('company.status', 'active')->where('subscription.status', '<>', 'suspended')
            ->whereRaw(BillingCycle::sqlAmountCase('subscription', 'current_version').' = 0')
            ->whereIn('billing.status', ['creating', 'reconciling', 'ready'])->selectRaw("
                CONCAT('checkout-', billing.id) AS event_key, 'unpaid' AS kind, billing.public_id AS reference, NULL AS invoice_number, NULL AS invoice_id, company.name AS company_name, version.name AS plan_name,
                billing.cycle, billing.amount_minor, billing.currency, billing.created_at AS occurred_at
            ");
        $renewals = DB::table('tenant_subscriptions as subscription')
            ->join('tenants as company', 'company.id', '=', 'subscription.tenant_id')
            ->join('plan_versions as version', 'version.id', '=', 'subscription.plan_version_id')
            ->where('company.status', 'active')->whereIn('subscription.status', ['active', 'grace', 'expired'])
            ->where('subscription.ends_at', '<=', now())
            ->whereRaw(BillingCycle::sqlAmountCase('subscription', 'version').' > 0')
            ->whereExists(function (Builder $query): void {
                $query->selectRaw('1')->from('subscription_period_grants as grant')
                    ->whereColumn('grant.tenant_id', 'subscription.tenant_id')->whereColumn('grant.subscription_id', 'subscription.id');
            })->selectRaw("
                CONCAT('renewal-', subscription.id) AS event_key, 'unpaid' AS kind, subscription.public_id AS reference, NULL AS invoice_number, NULL AS invoice_id, company.name AS company_name, version.name AS plan_name,
                subscription.cycle, ".$this->tax->sqlTotal('('.BillingCycle::sqlAmountCase('subscription', 'version').')').' AS amount_minor,
                version.currency, subscription.ends_at AS occurred_at
            ');

        // Collections and refunds of companies that were deleted since.
        $archived = fn (string $archivedKind): Builder => DB::table('saas_revenue_archive as archive')->where('archive.kind', $archivedKind)->selectRaw("
            CONCAT('archived-', archive.id) AS event_key, archive.kind, archive.reference, NULL AS invoice_number, NULL AS invoice_id, archive.company_name,
            archive.plan_name, archive.cycle, archive.amount_minor, archive.currency, archive.occurred_at
        ");

        $branches = [];
        if ($kind === null || $kind === 'paid') {
            $branches[] = $this->within($payments, 'invoice.issued_at', 'invoice.cycle', $from, $until, $cycle);
            $branches[] = $this->within($archived('paid'), 'archive.occurred_at', 'archive.cycle', $from, $until, $cycle);
        }
        if ($kind === null || $kind === 'refunded') {
            $branches[] = $this->within($refunds, 'refund.reviewed_at', 'invoice.cycle', $from, $until, $cycle);
            $branches[] = $this->within($archived('refunded'), 'archive.occurred_at', 'archive.cycle', $from, $until, $cycle);
        }
        if ($kind === null || $kind === 'unpaid') {
            $branches[] = $this->within($orders, 'billing.created_at', 'billing.cycle', $from, $until, $cycle);
            $branches[] = $this->within($renewals, 'subscription.ends_at', 'subscription.cycle', $from, $until, $cycle);
        }

        if ($branches === []) {
            $branches[] = $this->within($payments, 'invoice.issued_at', 'invoice.cycle', $from, $until, $cycle)->whereRaw('1 = 0');
        }

        $union = array_shift($branches);
        foreach ($branches as $branch) {
            $union->unionAll($branch);
        }

        return DB::query()->fromSub($union, 'activity');
    }

    /**
     * Everything still owed today in INR, whatever its date: open upgrade orders and overdue renewals.
     * The dashboard and the finance report both show this figure.
     */
    public function outstanding(): Builder
    {
        $now = CarbonImmutable::now('UTC');

        return $this->activity($now->subYears(50), $now->addDay(), null, 'unpaid')->where('currency', 'INR');
    }

    public function outstandingMinor(): int
    {
        return (int) $this->outstanding()->sum('amount_minor');
    }

    /** Copy what a company paid and was refunded before its invoices are deleted with it. */
    public function archiveCompany(int $tenantId): void
    {
        $columns = ['kind', 'reference', 'company_name', 'plan_name', 'cycle', 'channel', 'amount_minor', 'currency', 'occurred_at', 'archived_at'];
        $archivedAt = now()->toDateTimeString();
        DB::table('saas_revenue_archive')->insertUsing($columns, DB::table('saas_invoices as invoice')
            ->where('invoice.tenant_id', $tenantId)->whereNull('invoice.cancelled_at')
            ->selectRaw("'paid', invoice.number, invoice.company_name, invoice.plan_name, invoice.cycle, invoice.channel, invoice.amount_minor, invoice.currency, invoice.issued_at, ?", [$archivedAt]));
        DB::table('saas_revenue_archive')->insertUsing($columns, DB::table('saas_refunds as refund')
            ->join('saas_invoices as invoice', function ($join) {
                $join->on('invoice.id', '=', 'refund.invoice_id')->on('invoice.tenant_id', '=', 'refund.tenant_id');
            })
            ->where('refund.tenant_id', $tenantId)->whereNull('invoice.cancelled_at')->where('refund.state', 'approved')
            ->selectRaw("'refunded', invoice.number, invoice.company_name, invoice.plan_name, invoice.cycle, invoice.channel, refund.amount_minor, invoice.currency, refund.reviewed_at, ?", [$archivedAt]));
    }

    private function within(Builder $builder, string $date, string $interval, CarbonImmutable $from, CarbonImmutable $until, ?string $cycle): Builder
    {
        return $builder->where($date, '>=', $from)->where($date, '<', $until)
            ->when($cycle, fn (Builder $query, string $value) => $query->where($interval, $value));
    }
}
