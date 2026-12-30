<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Billing\KeptInvoices;
use App\Domain\Billing\ManualSubscriptionPayments;
use App\Domain\Billing\SaasInvoiceDocument;
use App\Domain\Billing\SaasRefunds;
use App\Domain\Entitlements\Actions\RunPlanMutation;
use App\Domain\Entitlements\PlanPrice;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Platform\Actions\SaasEmails;
use App\Http\Controllers\Controller;
use App\Support\DisplayTime;
use App\Support\FriendlyUrl;
use App\Support\PerPage;
use App\Support\SpreadsheetText;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SaasInvoiceController extends Controller
{
    public function index(Request $request): View
    {
        $account = $this->financeActor($request);
        $input = $request->validate([
            'company' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
            'method' => ['nullable', 'in:razorpay,cash,upi,bank_transfer'],
            'q' => ['nullable', 'string', 'max:80'],
            'status' => ['nullable', 'in:all,paid,refunded,cancelled'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $companyToken = $input['company'] ?? null;
        $methodFilter = $input['method'] ?? null;
        $search = trim((string) ($input['q'] ?? ''));
        $statusFilter = $input['status'] ?? 'all';
        $fromFilter = $input['from'] ?? null;
        $toFilter = $input['to'] ?? null;
        $selectedCompany = $companyToken !== null
            ? FriendlyUrl::where(DB::table('tenants'), $companyToken)->first(['id', 'public_id', 'name'])
            : null;

        $isPaymentsPage = $request->routeIs('platform.saas-payments.index', 'platform.saas-payments.friendly');
        $query = $isPaymentsPage
            ? $this->paymentList($companyToken, $methodFilter)
            : $this->invoiceList($companyToken, $search, $statusFilter, $fromFilter, $toFilter);
        $invoices = (clone $query)->paginate(PerPage::resolve(25, $request))->withQueryString();
        // Aggregate the same unpaginated ledger, excluding voids from settlements.
        $totals = DB::query()->fromSub((clone $query)->reorder(), 'filtered')
            ->whereNull('filtered.cancelled_at')
            ->selectRaw("count(*) as invoices, coalesce(sum(case when currency = 'INR' then amount_minor else 0 end), 0) as received, coalesce(sum(case when currency = 'INR' then refunded_minor else 0 end), 0) as refunded")
            ->firstOrFail();

        return view('platform.saas-invoices.index', [
            'panel' => Panel::Platform,
            'account' => $account,
            'invoices' => $invoices,
            'totals' => $totals,
            'deletedCompanies' => KeptInvoices::among($invoices->pluck('id')),
            'isPaymentsPage' => $isPaymentsPage,
            'methodFilter' => $methodFilter,
            'filters' => [
                'q' => $search,
                'status' => $statusFilter,
                'from' => $fromFilter,
                'to' => $toFilter,
            ],
            'selectedCompany' => $selectedCompany,
            'title' => $isPaymentsPage ? 'SaaS payments' : 'SaaS invoices',
        ]);
    }

    public function export(Request $request, RecordPlatformAudit $audit): StreamedResponse
    {
        $account = $this->financeActor($request);
        $input = $request->validate([
            'company' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
            'method' => ['nullable', 'in:razorpay,cash,upi,bank_transfer'],
            'q' => ['nullable', 'string', 'max:80'],
            'status' => ['nullable', 'in:all,paid,refunded,cancelled'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'payments_ledger' => ['nullable', 'boolean'],
        ]);
        $isPaymentsLedger = $request->boolean('payments_ledger') || $request->routeIs('platform.saas-payments.*');
        $query = $this->invoiceList(
            $input['company'] ?? null,
            trim((string) ($input['q'] ?? '')),
            $input['status'] ?? 'all',
            $input['from'] ?? null,
            $input['to'] ?? null,
        )->when($isPaymentsLedger, fn ($q) => $q->whereNull('invoice.cancelled_at'))
            ->when($input['method'] ?? null, fn ($q, $ch) => $q->where('invoice.channel', $ch));
        $rows = $query->limit(5001)->get();
        if ($rows->count() > 5000) {
            throw ValidationException::withMessages(['company' => 'Choose one company or use the date-filtered finance report for larger exports.']);
        }
        // The address of a company may carry its name; the log keeps the id.
        $company = isset($input['company']) ? FriendlyUrl::where(DB::table('tenants'), $input['company'])->first(['id', 'public_id']) : null;
        $audit->handle($account->id, 'billing.ledger.exported', $company->public_id ?? $account->public_id, $company === null ? null : (int) $company->id, ['rows' => $rows->count()]);

        return response()->streamDownload(function () use ($rows): void {
            $output = fopen('php://output', 'wb');
            if ($output === false) {
                throw new \RuntimeException('The settlement export could not be written.');
            }
            try {
                fputcsv($output, ['Invoice', 'Company', 'Plan', 'Method', 'Issued UTC', 'Paid (minor units)', 'Refunded (minor units)', 'Currency', 'Status'], escape: '');
                foreach ($rows as $row) {
                    $statusText = $row->cancelled_at !== null
                        ? 'cancelled'
                        : ((int) $row->refunded_minor === 0 ? 'paid' : ((int) $row->refunded_minor < (int) $row->amount_minor ? 'partially_refunded' : 'refunded'));
                    fputcsv($output, [$row->number, SpreadsheetText::safe($row->company_name), SpreadsheetText::safe($row->plan_name), $row->channel,
                        $row->issued_at, $row->amount_minor, (int) $row->refunded_minor, $row->currency, $statusText], escape: '');
                }
            } finally {
                fclose($output);
            }
        }, 'saas-settlements.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function paymentList(?string $company, ?string $method = null): Builder
    {
        $refundTotal = DB::table('saas_refunds')->whereColumn('invoice_id', 'invoice.id')->where('state', 'approved')
            ->selectRaw('SUM(amount_minor)');

        return DB::table('saas_invoices as invoice')
            ->leftJoin('billing_captures as capture', function ($join): void {
                $join->whereIn('invoice.source', ['checkout', 'mandate'])
                    ->on('capture.id', '=', 'invoice.source_id')
                    ->on('capture.tenant_id', '=', 'invoice.tenant_id');
            })
            ->leftJoin('manual_subscription_payments as manual_pay', function ($join): void {
                $join->where('invoice.source', '=', 'manual')
                    ->where('manual_pay.state', '=', 'approved')
                    ->on('manual_pay.id', '=', 'invoice.source_id')
                    ->on('manual_pay.tenant_id', '=', 'invoice.tenant_id');
            })
            ->select([
                'invoice.id', 'invoice.number', 'invoice.company_name', 'invoice.plan_name', 'invoice.channel', 'invoice.source',
                'invoice.issued_at', 'invoice.cancelled_at', 'invoice.cancel_reason', 'invoice.amount_minor', 'invoice.currency', 'invoice.provider_payment_id',
                'capture.provider_payment_id as capture_payment_id', 'manual_pay.public_id as manual_public_id',
            ])
            ->whereNull('invoice.cancelled_at')
            ->when($company, fn ($query, $token) => $query->whereIn('invoice.tenant_id', FriendlyUrl::where(DB::table('tenants'), $token)->select('id')))
            ->when($method, fn ($query, $ch) => $query->where('invoice.channel', $ch))
            ->addSelect(['refunded_minor' => $refundTotal])
            ->orderByDesc('invoice.issued_at')
            ->orderByDesc('invoice.id');
    }

    private function invoiceList(?string $company, string $search = '', string $status = 'all', ?string $from = null, ?string $to = null): Builder
    {
        $refundTotal = DB::table('saas_refunds')->whereColumn('invoice_id', 'invoice.id')->where('state', 'approved')
            ->selectRaw('SUM(amount_minor)');

        $query = DB::table('saas_invoices as invoice')->select([
            'invoice.id', 'invoice.number', 'invoice.company_name', 'invoice.plan_name', 'invoice.channel', 'invoice.issued_at',
            'invoice.cancelled_at', 'invoice.cancel_reason', 'invoice.amount_minor', 'invoice.currency',
        ])->when($company, fn ($q, $token) => $q->whereIn('invoice.tenant_id', FriendlyUrl::where(DB::table('tenants'), $token)->select('id')))
            ->when($search !== '', function ($q) use ($search): void {
                $term = '%'.addcslashes($search, '\\%_').'%';
                $q->where(fn ($w) => $w->where('invoice.number', 'like', $term)
                    ->orWhere('invoice.company_name', 'like', $term)
                    ->orWhere('invoice.plan_name', 'like', $term));
            })
            ->when($from, fn ($q, $d) => $q->where('invoice.issued_at', '>=', DisplayTime::dayStartUtc($d)))
            ->when($to, fn ($q, $d) => $q->where('invoice.issued_at', '<', DisplayTime::dayEndUtc($d)))
            ->addSelect(['refunded_minor' => $refundTotal]);

        if ($status === 'cancelled') {
            $query->whereNotNull('invoice.cancelled_at');
        } elseif ($status === 'refunded') {
            $query->whereNull('invoice.cancelled_at')->whereExists(fn ($r) => $r->selectRaw('1')->from('saas_refunds')->whereColumn('invoice_id', 'invoice.id')->where('state', 'approved'));
        } elseif ($status === 'paid') {
            $query->whereNull('invoice.cancelled_at')
                ->whereNotExists(fn ($r) => $r->selectRaw('1')->from('saas_refunds')->whereColumn('invoice_id', 'invoice.id')->where('state', 'approved'));
        }

        return $query->orderByDesc('invoice.issued_at')->orderByDesc('invoice.id');
    }

    public function show(Request $request, string $number, SaasInvoiceDocument $document, SaasEmails $emails): View
    {
        $account = $this->financeActor($request);
        $invoice = $this->invoice($number);
        $refunds = DB::table('saas_refunds')->where('invoice_id', $invoice->id)->where('tenant_id', $invoice->tenant_id);
        $totals = (clone $refunds)->select('state')->selectRaw('SUM(amount_minor) AS total')->groupBy('state')->pluck('total', 'state');
        $history = $refunds->latest('id')->paginate(PerPage::resolve(20, $request))->withQueryString()->through(function (object $refund): object {
            $refund->reference = Crypt::decryptString($refund->reference);

            return $refund;
        });
        $refunded = (int) $totals->get('approved', 0);
        $available = $invoice->cancelled_at !== null ? 0 : (int) $invoice->amount_minor - $refunded - (int) $totals->get('pending', 0);

        return view('platform.saas-invoices.show', [
            'panel' => Panel::Platform,
            'account' => $account,
            'invoice' => $invoice,
            'paper' => $document->paper($invoice),
            'webLink' => $document->link($invoice),
            'lastEmail' => $emails->lastInvoiceEmail($invoice),
            'canSend' => $emails->canSend(app(PlatformSettings::class)),
            'companyDeleted' => KeptInvoices::isKept($invoice),
            'refunds' => $history,
            'refunded' => $refunded,
            'soleReviewer' => ManualSubscriptionPayments::soleReviewer($account),
            'pendingRefundMinor' => (int) $totals->get('pending', 0),
            'available' => $available,
            'requestKey' => (string) Str::uuid(),
        ]);
    }

    public function pdf(Request $request, string $number, SaasInvoiceDocument $document): Response
    {
        $this->financeActor($request);

        return $document->respond($this->invoice($number), $request->boolean('download'));
    }

    /** Email the web link of the invoice to the company once more. The first email leaves by itself with the payment. */
    public function email(Request $request, string $number, SaasEmails $emails, RecordPlatformAudit $audit): RedirectResponse
    {
        $actor = $this->financeActor($request);
        $invoice = $this->invoice($number);
        $owner = KeptInvoices::isKept($invoice) ? null : $emails->ownerEmail((int) $invoice->tenant_id);
        if ($owner === null) {
            throw ValidationException::withMessages(['invoice_email' => 'This company has no active owner with a verified email address, so there is nobody to send the invoice to.']);
        }
        DB::transaction(function () use ($emails, $audit, $actor, $invoice): void {
            $emails->invoiceAgain($invoice);
            $audit->handle($actor->id, 'billing.invoice.emailed', substr((string) $invoice->number, -26), (int) $invoice->tenant_id, ['invoice' => (string) $invoice->number]);
        });

        return redirect()->route('platform.saas-invoices.show', $invoice->number)->with('status', 'The invoice link goes to '.$owner.' within a minute or two.');
    }

    public function refunds(Request $request): View
    {
        $account = $this->financeActor($request);
        $refunds = DB::table('saas_refunds as refund')->join('saas_invoices as invoice', function ($join) {
            $join->on('invoice.id', '=', 'refund.invoice_id')->on('invoice.tenant_id', '=', 'refund.tenant_id');
        })->orderByDesc('refund.id')->paginate(PerPage::resolve(25, $request), ['refund.amount_minor', 'refund.state', 'refund.created_at',
            'invoice.id as invoice_id', 'invoice.number', 'invoice.company_name', 'invoice.currency', 'invoice.issued_at'])->withQueryString();

        return view('platform.saas-invoices.refunds', ['panel' => Panel::Platform, 'account' => $account, 'refunds' => $refunds]);
    }

    public function recordRefund(Request $request, string $number, SaasRefunds $refunds): RedirectResponse
    {
        $actor = $this->financeActor($request);
        $invoice = $this->invoice($number);
        $provider = $invoice->channel === 'razorpay';
        $input = $request->validate([
            'refund_reference' => ['required', 'string', $provider ? 'regex:/\Arfnd_[A-Za-z0-9]{1,40}\z/' : 'regex:/\A[A-Za-z0-9][A-Za-z0-9._\/-]{1,79}\z/'],
            'amount' => $provider ? ['prohibited'] : ['required', 'string', 'regex:'.PlanPrice::PATTERN],
            'request_key' => ['required', 'uuid'],
        ]);
        $refunds->record($actor, $invoice, $input['refund_reference'], $provider ? null : PlanPrice::minor($input['amount']), $input['request_key']);

        return redirect()->route('platform.saas-invoices.show', $number)->with('status', 'Refund recorded for review.');
    }

    public function cancel(Request $request, string $number, RecordPlatformAudit $audit, RunPlanMutation $mutations): RedirectResponse
    {
        $actor = $this->financeActor($request);
        Gate::forUser($actor)->authorize('manage', PlatformUser::class);
        $data = $request->validate([
            'request_key' => ['required', 'uuid'],
            'cancel_reason' => ['required', 'string', 'min:5', 'max:300'],
        ]);
        $reason = trim($data['cancel_reason']);

        $result = $mutations->handle(
            $actor,
            $data['request_key'],
            'billing.invoice.cancel',
            ['number' => $number, 'reason' => $reason],
            function () use ($actor, $number, $reason, $audit): array {
                $invoice = $this->invoice($number);
                $locked = DB::table('saas_invoices')->where('id', $invoice->id)->lockForUpdate()->firstOrFail();
                if ($locked->cancelled_at !== null) {
                    throw ValidationException::withMessages(['cancel_reason' => 'This invoice has already been cancelled.']);
                }
                if (DB::table('saas_refunds')->where('invoice_id', $locked->id)->whereIn('state', ['pending', 'approved'])->exists()) {
                    throw ValidationException::withMessages(['cancel_reason' => 'Invoices with pending or approved refunds cannot be voided.']);
                }
                DB::table('saas_invoices')->where('id', $locked->id)->update([
                    'cancelled_at' => now(),
                    'cancelled_by' => $actor->id,
                    'cancel_reason' => $reason,
                ]);
                // The audit subject holds 26 characters: the payment or order reference at the end of the invoice
                // number (ABQ-MN-…, ABQ-RZ-…), the same subject as that payment's other entries. The full number is kept too.
                $audit->handle($actor->id, 'billing.invoice.cancelled', substr((string) $locked->number, -26), KeptInvoices::tenantId($locked), [
                    'invoice' => (string) $locked->number,
                    'reason' => $reason,
                    'amount_minor' => (int) $locked->amount_minor,
                ]);

                return ['body' => ['number' => (string) $locked->number], 'status' => 200];
            },
            PlatformUser::class,
        );

        $routeNumber = (string) ($result['body']['number'] ?? $number);

        return redirect()->route('platform.saas-invoices.show', $routeNumber)->with('status', 'Invoice cancelled and excluded from active revenue totals.');
    }

    public function reviewRefund(Request $request, string $number, string $refund, SaasRefunds $refunds): RedirectResponse
    {
        $actor = $this->financeActor($request);
        $input = $request->validate(['decision' => ['required', 'in:approve,reject']]);
        $refunds->review($actor, $this->invoice($number), $refund, $input['decision']);

        return redirect()->route('platform.saas-invoices.show', $number)->with('status', $input['decision'] === 'approve' ? 'Refund approved.' : 'Refund rejected.');
    }

    private function invoice(string $number): object
    {
        if (preg_match('/\A(ABQ-(?:MN|RZ|RC)-[A-Z0-9]{1,26})/', $number, $matches) === 1) {
            $number = $matches[1];
        }

        return DB::table('saas_invoices')->where('number', $number)->firstOrFail();
    }

    private function financeActor(Request $request): PlatformUser
    {
        Gate::authorize(Permission::ManageFinance->value);
        $actor = $request->user();
        abort_unless($actor instanceof PlatformUser, 403);

        return $actor;
    }
}
