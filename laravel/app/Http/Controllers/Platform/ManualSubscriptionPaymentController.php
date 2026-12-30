<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Billing\ManualSubscriptionPayments;
use App\Domain\Billing\SaleTax;
use App\Domain\Billing\UnappliedCaptures;
use App\Domain\Entitlements\BillingCycle;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Platform\Actions\CompanyDocumentScanner;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Http\Controllers\Controller;
use App\Support\FriendlyUrl;
use App\Support\PerPage;
use App\Support\ReadableId;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ManualSubscriptionPaymentController extends Controller
{
    public function index(Request $request, UnappliedCaptures $unapplied, ManualSubscriptionPayments $manualPayments, SaleTax $tax): View
    {
        $actor = $this->actor($request);
        $input = $request->validate([
            'company_search' => ['nullable', 'string', 'max:100'],
            'company' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
        ]);
        $companyToken = $input['company'] ?? null;
        $selectedCompanyRow = $companyToken !== null
            ? FriendlyUrl::where(DB::table('tenants'), $companyToken)->first(['id', 'public_id', 'name'])
            : null;
        $selectedCompany = $selectedCompanyRow !== null ? $selectedCompanyRow->public_id : $companyToken;
        $search = trim((string) ($input['company_search'] ?? ''));

        $companies = DB::table('tenants')->join('tenant_subscriptions', 'tenant_subscriptions.tenant_id', '=', 'tenants.id')
            ->join('plan_versions', 'plan_versions.id', '=', 'tenant_subscriptions.plan_version_id')
            ->where('tenants.status', 'active')->where('tenant_subscriptions.status', '<>', 'suspended')
            ->whereRaw(BillingCycle::sqlAmountCase('tenant_subscriptions', 'plan_versions').' > 0')
            ->when($selectedCompany, fn ($query, $id) => $query->where('tenants.public_id', $id))
            ->when($search !== '', fn ($query) => $query->where('tenants.name', 'like', addcslashes($search, '\\%_').'%'))
            ->orderBy('tenants.name')->orderBy('tenants.id')->limit(50)->get([
                'tenants.public_id', 'tenants.name', 'plan_versions.name as plan_name', 'tenant_subscriptions.cycle', 'plan_versions.monthly_amount_minor', 'plan_versions.quarterly_amount_minor', 'plan_versions.half_yearly_amount_minor', 'plan_versions.annual_amount_minor',
            ]);

        $summary = DB::table('manual_subscription_payments as payments')
            ->join('tenants', 'tenants.id', '=', 'payments.tenant_id')
            ->when($selectedCompany, fn ($query, $id) => $query->where('tenants.public_id', $id))
            ->selectRaw("
                count(*) as total,
                sum(case when payments.state = 'pending' then 1 else 0 end) as pending,
                sum(case when payments.state = 'approved' then 1 else 0 end) as approved,
                sum(case when payments.state = 'rejected' then 1 else 0 end) as rejected,
                coalesce(sum(case when payments.state = 'approved' then payments.amount_minor else 0 end), 0) as approved_minor
            ")
            ->first();

        $payments = DB::table('manual_subscription_payments as payments')->join('tenants', 'tenants.id', '=', 'payments.tenant_id')
            ->when($selectedCompany, fn ($query, $id) => $query->where('tenants.public_id', $id))
            ->leftJoin('users as submitters', 'submitters.id', '=', 'payments.submitted_by')
            ->leftJoin('support_tickets', 'support_tickets.id', '=', 'payments.support_ticket_id')
            ->leftJoin('plan_versions', 'plan_versions.id', '=', 'payments.plan_version_id')
            ->orderByRaw("CASE WHEN payments.state = 'pending' THEN 0 ELSE 1 END")
            ->latest('payments.id')->paginate(PerPage::resolve(20, $request), [
                'payments.tenant_id', 'payments.subscription_id', 'payments.plan_version_id', 'payments.submitted_by', 'payments.review_note', 'submitters.name as submitter_name', 'support_tickets.public_id as ticket_id', 'support_tickets.url_reference as ticket_url_reference', 'plan_versions.name as plan_name',
                'payments.public_id', 'payments.method', 'payments.cycle', 'payments.state', 'payments.amount_minor', 'payments.currency', 'payments.transaction_reference',
                'payments.proof_path', 'payments.recorded_by', 'payments.created_at', 'tenants.name as company_name',
            ])->withQueryString()->through(function (object $row): object {
                $row->transaction_reference = $row->transaction_reference === null ? null : Crypt::decryptString($row->transaction_reference);
                $row->plan_change = ManualSubscriptionPayments::planChange($row);

                return $row;
            });

        $captured = DB::table('billing_captures as captures')->join('billing_orders as orders', function ($join) {
            $join->on('orders.id', '=', 'captures.billing_order_id')->on('orders.tenant_id', '=', 'captures.tenant_id');
        })->join('tenants', 'tenants.id', '=', 'captures.tenant_id')->when($selectedCompany, fn ($query, $id) => $query->where('tenants.public_id', $id))->latest('captures.id')->paginate(PerPage::resolve(20, $request, 'razorpay_page_per_page'), [
            'tenants.name as company_name', 'orders.public_id', 'orders.amount_minor', 'orders.currency', 'orders.provider_mode', 'captures.created_at',
        ], 'razorpay_page')->withQueryString();

        return view('platform.manual-payments.index', [
            'panel' => Panel::Platform,
            'account' => $actor,
            'soleReviewer' => $manualPayments->soleReviewer($actor),
            'canOpenChat' => Gate::allows(Permission::ManageSupport->value),
            'companies' => $companies,
            'saleTax' => $tax,
            'payments' => $payments,
            'captured' => $captured,
            'unapplied' => $unapplied->query()->when($selectedCompany, fn ($query, $id) => $query->where('tenants.public_id', $id))
                ->orderByDesc('inbox.id')->limit(50)->get([
                    'tenants.name as company_name', 'orders.public_id', 'orders.amount_minor', 'orders.currency', 'orders.provider_mode',
                    'inbox.status as inbox_status', 'inbox.attempts', 'inbox.received_at',
                ])->unique('public_id')->values(),
            'summary' => $summary,
            'search' => $search,
            'selectedCompany' => $selectedCompany,
            'selectedCompanyRow' => $selectedCompanyRow,
            'requestKey' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request, ManualSubscriptionPayments $payments, CompanyDocumentScanner $scanner): RedirectResponse
    {
        $actor = $this->actor($request);
        $data = $request->validate([
            'company' => ['required', 'ulid'], 'method' => ['required', 'in:bank_transfer,upi,cash'], 'request_key' => ['required', 'uuid'],
            'amount_minor' => ['prohibited'], 'currency' => ['prohibited'],
            'transaction_id' => ['required_if:method,bank_transfer,upi', 'prohibited_if:method,cash', 'nullable', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._\/-]{1,79}\z/'],
            'proof' => ['required_if:method,bank_transfer,upi', 'prohibited_if:method,cash', 'nullable', 'file', 'image',
                'mimetypes:image/jpeg,image/png,image/webp', 'dimensions:max_width=8192,max_height=8192', 'max:4096'],
        ]);
        $id = (string) Str::ulid();
        $path = null;
        $digest = null;
        if ($data['method'] !== 'cash') {
            $proof = $request->file('proof');
            $scannerConfigured = $scanner->configured();
            abort_unless($proof instanceof UploadedFile && $scanner->available(), 503, 'Payment proof scanning is unavailable.');
            if ($scannerConfigured) {
                try {
                    $clean = $scanner->clean($proof->getPathname());
                } catch (RuntimeException) {
                    abort(503, 'Payment proof scanning is unavailable.');
                }
                if (! $clean) {
                    throw ValidationException::withMessages(['proof' => 'The payment screenshot could not be accepted.']);
                }
            }
            $digest = hash_file('sha256', $proof->getPathname());
            abort_unless(is_string($digest), 422);
            $path = Storage::disk('local')->putFileAs('manual-payment-proof', $proof, $id);
            abort_unless(is_string($path), 503, 'Payment proof could not be stored.');
        }

        try {
            $payments->record($actor, $id, $data['company'], $data['method'], $data['request_key'], $data['transaction_id'] ?? null, $path, $digest);
        } catch (Throwable $exception) {
            if ($path !== null && ! DB::table('manual_subscription_payments')->where('public_id', $id)->exists()) {
                Storage::disk('local')->delete($path);
            }

            throw $exception;
        }

        return redirect()->route('platform.manual-payments.index')->with('status', 'Payment recorded for review.');
    }

    public function retryCapture(Request $request, string $order, UnappliedCaptures $unapplied): RedirectResponse
    {
        $actor = $this->actor($request);
        $queued = $unapplied->retry($actor, $order);

        return redirect()->route('platform.manual-payments.index')->with('status', $queued > 0
            ? 'The payment is queued again. It is applied within a few minutes if the subscription now matches the order.'
            : 'This payment is no longer waiting: it was applied or is already being retried.');
    }

    public function review(Request $request, string $payment, ManualSubscriptionPayments $payments): RedirectResponse
    {
        $actor = $this->actor($request);
        $input = $request->validate(['decision' => ['required', 'in:approve,reject'], 'note' => ['nullable', 'string', 'max:300'], 'return_to' => ['nullable', 'in:chat']]);
        $approve = $input['decision'] === 'approve';
        $row = FriendlyUrl::where(DB::table('manual_subscription_payments'), $payment)->firstOrFail();
        if ($approve && $row->state === 'pending' && $row->method !== 'cash') {
            $this->requireProof($row);
        }
        $payments->review($actor, (string) $row->public_id, $approve, $input['note'] ?? null);
        $ticket = ($input['return_to'] ?? null) === 'chat' && $row->support_ticket_id !== null && Gate::allows(Permission::ManageSupport->value)
            ? DB::table('support_tickets')->where('id', $row->support_ticket_id)->first(['public_id', 'url_reference']) : null;

        return ($ticket === null ? redirect()->route('platform.manual-payments.index') : redirect()->route('platform.tickets.show', $ticket->url_reference ?? $ticket->public_id))->with('status', $approve ? 'Payment approved.' : 'Payment rejected.');
    }

    public function proof(Request $request, string $payment, RecordPlatformAudit $audit): StreamedResponse
    {
        $actor = $this->actor($request);
        $row = FriendlyUrl::where(DB::table('manual_subscription_payments'), $payment)->firstOrFail();
        $path = $this->requireProof($row);
        $audit->handle($actor->id, 'billing.manual.proof.downloaded', (string) $row->public_id, $row->tenant_id);

        $disk = Storage::disk('local');
        $extension = match ($disk->mimeType($path)) {
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', default => abort(404),
        };

        return $disk->download($path, 'payment-proof-'.ReadableId::payment($row->public_id).'.'.$extension, ['Content-Type' => 'application/octet-stream']);
    }

    private function requireProof(object $payment): string
    {
        $disk = Storage::disk('local');
        $path = $payment->proof_path;
        abort_unless(is_string($path) && $disk->exists($path)
            && hash_equals($payment->proof_digest, (string) hash_file('sha256', $disk->path($path))), 404, 'Payment proof is unavailable.');

        return $path;
    }

    private function actor(Request $request): PlatformUser
    {
        $actor = $request->user();
        abort_unless($actor instanceof PlatformUser, 403);
        Gate::authorize(Permission::ManageFinance->value);

        return $actor;
    }
}
