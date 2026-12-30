<?php

namespace App\Domain\Billing;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** The invoices and refunds of companies that were deleted: accounting records stay when a company goes. */
class KeptInvoices
{
    private const DETAILS = ['public_id', 'contact_name', 'contact_email', 'phone', 'city', 'business_address', 'gstin'];

    /** Without the database update of 30 December 2026 invoices still leave with their company. */
    public function available(): bool
    {
        return DB::getSchemaBuilder()->hasColumn('saas_invoices', 'deleted_company');
    }

    /** Copy on each invoice what it shows of the company and of the payment, before both are deleted. */
    public function keep(int $tenantId): void
    {
        $company = (array) DB::table('tenants')->where('id', $tenantId)->first(self::DETAILS);
        DB::table('saas_invoices')->where('tenant_id', $tenantId)->update(['deleted_company' => $this->encode($company)]);

        DB::table('manual_subscription_payments as payment')->join('saas_invoices as invoice', function ($join): void {
            $join->on('invoice.source_id', '=', 'payment.id')->on('invoice.tenant_id', '=', 'payment.tenant_id')->where('invoice.source', 'manual');
        })->where('payment.tenant_id', $tenantId)->select(['invoice.id', 'payment.public_id', 'payment.transaction_reference'])
            ->chunkById(200, function (Collection $payments) use ($company): void {
                foreach ($payments as $payment) {
                    DB::table('saas_invoices')->where('id', $payment->id)->update(['deleted_company' => $this->encode($company + [
                        'payment' => $payment->public_id, 'transaction' => $payment->transaction_reference,
                    ])]);
                }
            }, 'invoice.id', 'id');
    }

    public static function isKept(object $invoice): bool
    {
        return ($invoice->deleted_company ?? null) !== null;
    }

    /** The company an invoice was issued to, as it is now or as it was when it was deleted. */
    public static function company(object $invoice): ?object
    {
        return self::isKept($invoice)
            ? (object) (array_intersect_key(self::details($invoice), array_flip(self::DETAILS)) + array_fill_keys(self::DETAILS, null))
            : DB::table('tenants')->where('id', $invoice->tenant_id)->first(self::DETAILS);
    }

    /** The id other records may point to, or null once the company is gone. */
    public static function tenantId(object $invoice): ?int
    {
        return self::isKept($invoice) ? null : (int) $invoice->tenant_id;
    }

    /** The recorded manual payment behind an invoice. */
    public static function manualPaymentId(object $invoice): ?string
    {
        $id = self::isKept($invoice)
            ? (self::details($invoice)['payment'] ?? null)
            : DB::table('manual_subscription_payments')->where('tenant_id', $invoice->tenant_id)
                ->where('id', $invoice->source_id)->where('state', 'approved')->value('public_id');

        return is_string($id) ? $id : null;
    }

    /** The bank or UPI transaction ID of a payment whose own record left with the company. */
    public static function transaction(object $invoice): ?string
    {
        $encrypted = self::isKept($invoice) ? (self::details($invoice)['transaction'] ?? null) : null;

        return is_string($encrypted) ? Crypt::decryptString($encrypted) : null;
    }

    /**
     * Which of these invoices belong to a deleted company.
     *
     * @param  Collection<int, mixed>  $invoiceIds
     * @return array<int, true>
     */
    public static function among(Collection $invoiceIds): array
    {
        $ids = $invoiceIds->filter()->unique();

        return $ids->isEmpty() ? [] : array_fill_keys(DB::table('saas_invoices as invoice')->whereIn('invoice.id', $ids)
            ->whereNotExists(fn ($company) => $company->selectRaw('1')->from('tenants')->whereColumn('tenants.id', 'invoice.tenant_id'))
            ->pluck('invoice.id')->map(fn ($id): int => (int) $id)->all(), true);
    }

    /** @return array<string, string|null> */
    private static function details(object $invoice): array
    {
        return (array) json_decode((string) $invoice->deleted_company, true);
    }

    /** @param array<string, mixed> $details */
    private function encode(array $details): string
    {
        return json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
