<?php

namespace App\Domain\Billing;

use App\Domain\Platform\Actions\SaasEmails;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

class SaasInvoiceLedger
{
    private const COLUMNS = ['number', 'tenant_id', 'plan_version_id', 'company_name', 'plan_name', 'source', 'source_id',
        'channel', 'cycle', 'amount_minor', 'currency', 'provider_account', 'provider_payment_id', 'issued_at'];

    public function record(string $source, int $id): void
    {
        if (DB::table('saas_invoices')->insertUsing(self::COLUMNS, $this->payments($source)->where('payment.id', $id)) !== 1) {
            throw new LogicException('A settled SaaS payment was required to issue one invoice.');
        }
        $invoice = DB::table('saas_invoices')->where('source', $source)->where('source_id', $id)->firstOrFail(['id', 'tenant_id', 'number', 'source', 'source_id']);
        app(SaleTax::class)->onNewInvoice($invoice);
        app(SaasEmails::class)->enqueue((int) $invoice->tenant_id, 'subscription-invoice', $invoice->number, ['invoice_no' => $invoice->number]);
    }

    public function backfill(): void
    {
        DB::transaction(function () {
            foreach (['checkout', 'manual', 'mandate'] as $source) {
                DB::table('saas_invoices')->insertUsing(self::COLUMNS, $this->payments($source));
            }
        }, 3);
    }

    private function payments(string $source): Builder
    {
        $payments = match ($source) {
            'checkout' => DB::table('billing_captures as payment')->join('billing_orders as billing', function ($join) {
                $join->on('billing.id', '=', 'payment.billing_order_id')->on('billing.tenant_id', '=', 'payment.tenant_id');
            })->selectRaw("CONCAT('ABQ-RZ-', billing.public_id), payment.tenant_id, billing.plan_version_id, tenant.name, version.name, 'checkout', payment.id, 'razorpay', billing.cycle, billing.amount_minor, billing.currency, payment.provider_account, payment.provider_payment_id, payment.created_at"),
            'mandate' => DB::table('billing_mandate_charges as payment')->join('billing_mandates as billing', function ($join) {
                $join->on('billing.id', '=', 'payment.mandate_id')->on('billing.tenant_id', '=', 'payment.tenant_id');
            })->selectRaw("CONCAT('ABQ-RC-', payment.id), payment.tenant_id, billing.plan_version_id, tenant.name, version.name, 'mandate', payment.id, 'razorpay', billing.cycle, billing.amount_minor, billing.currency, payment.provider_account, payment.provider_payment_id, payment.created_at"),
            'manual' => DB::table('manual_subscription_payments as payment')->where('payment.state', 'approved')
                ->selectRaw("CONCAT('ABQ-MN-', payment.public_id), payment.tenant_id, payment.plan_version_id, tenant.name, version.name, 'manual', payment.id, payment.method, COALESCE(payment.cycle, CASE WHEN version.monthly_amount_minor = version.annual_amount_minor THEN NULL WHEN payment.amount_minor = version.monthly_amount_minor THEN 'monthly' WHEN payment.amount_minor = version.annual_amount_minor THEN 'annual' END), payment.amount_minor, payment.currency, NULL, NULL, payment.reviewed_at"),
            default => throw new LogicException('Unknown SaaS payment source.'),
        };

        return $payments->join('tenants as tenant', 'tenant.id', '=', 'payment.tenant_id')
            ->join('plan_versions as version', 'version.id', '=', ($source === 'manual' ? 'payment' : 'billing').'.plan_version_id');
    }
}
