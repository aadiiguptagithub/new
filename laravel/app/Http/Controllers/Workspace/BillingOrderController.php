<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Billing\BillingOrder;
use App\Domain\Billing\PaidTimeLeft;
use App\Domain\Billing\PaymentMethods;
use App\Domain\Billing\PrepareBillingOrder;
use App\Domain\Billing\ProRenewal;
use App\Domain\Billing\SaasInvoiceDocument;
use App\Domain\Billing\SaleTax;
use App\Domain\Billing\SettleBillingCapture;
use App\Domain\Billing\SwitchToFreePlan;
use App\Domain\Billing\UpgradeSubscriptionPlan;
use App\Domain\Crm\LeadAllowance;
use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Entitlements\PlanStatus;
use App\Domain\Entitlements\PlanUsage;
use App\Domain\Identity\Panel;
use App\Domain\Retention\FreeLimitRules;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\VerifyBillingCheckoutRequest;
use App\Http\Requests\Workspace\StoreBillingOrderRequest;
use App\Http\Resources\Workspace\BillingOrderResource;
use App\Infrastructure\Billing\RazorpayAccount;
use App\Infrastructure\Billing\RazorpayGateway;
use App\Support\DisplayTime;
use App\Support\FriendlyUrl;
use App\Support\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;

class BillingOrderController extends Controller
{
    public function reminder(Request $request, ProRenewal $renewal): JsonResponse
    {
        Gate::authorize('purchaseSubscription', Membership::class);

        return response()->json($renewal->reminder($request))->header('Cache-Control', 'no-store');
    }

    public function index(Request $request, RazorpayGateway $gateway, TenantContext $context, UpgradeSubscriptionPlan $upgrades, ManageQuota $quota, PaymentMethods $methods, SwitchToFreePlan $switch, SaleTax $tax, FreeLimitRules $overLimit): View
    {
        Gate::authorize('purchaseSubscription', Membership::class);
        $selection = $request->validate(['from' => ['nullable', 'in:website'], 'plan' => ['nullable', 'ulid']]);
        $website = ($selection['from'] ?? null) === 'website';
        // The plan picked on the public website has done its job once this page is open.
        $request->session()->forget('website_checkout_plan');
        $tenantId = $context->id();
        $assignment = DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->first();
        $version = $assignment === null ? null : PlanVersion::query()->find($assignment->plan_version_id);
        $razorpayAccount = $gateway->account();
        $razorpayEnabled = $methods->razorpayEnabled();
        $eligible = $assignment !== null && $upgrades->eligible($assignment);
        // A paid plan can be left for another one at any time. What is left of it moves along: see PaidTimeLeft.
        $changeable = ! $eligible && $assignment !== null && $upgrades->changeable($assignment);
        $gatewayReady = $razorpayEnabled && $razorpayAccount?->canReceiveWebhooks() === true;
        $available = ($eligible || $changeable) && $gatewayReady;
        // Paying online for the paid plan the company is already on (trial, or a renewal that is due).
        $payable = ! $eligible && $assignment !== null && $upgrades->payable($assignment);

        $catalogPlans = Plan::query()
            // A hidden plan is shown only to the company that is on it.
            ->where(fn ($query) => $query->onSale()->when($assignment !== null, fn ($sale) => $sale->orWhere(fn ($own) => $own
                ->where('plans.id', $assignment->plan_id)->where('plans.status', PlanStatus::Published->value))))
            ->whereHas('publishedVersion')
            ->when($website && isset($selection['plan']), fn ($query) => $query->whereHas('publishedVersion', fn ($v) => $v->where('public_id', $selection['plan'])))
            ->with('publishedVersion')
            ->orderByRaw('COALESCE((SELECT monthly_amount_minor FROM plan_versions WHERE plan_versions.id = plans.published_version_id), 0) ASC')
            ->orderBy('id')
            ->paginate(PerPage::resolve(20, $request))
            ->withQueryString();

        $openOrder = $eligible || $payable || $changeable ? BillingOrder::query()->where('upgrade_from_subscription_id', $assignment->id)
            ->whereIn('status', ['creating', 'reconciling', 'ready'])->orderBy('id')->first(['public_id', 'plan_version_id', 'cycle']) : null;

        $quotaSnap = $quota->snapshot();
        // Told before the customer pays, not after: a plan smaller than what the studio already uses.
        $used = PlanUsage::of($tenantId);
        $shortfalls = [];
        foreach ($catalogPlans as $plan) {
            $shortfalls[$plan->id] = PlanUsage::beyond($used, $plan->publishedVersion);
        }
        $liveProjects = DB::table('projects')->where('tenant_id', $tenantId)->where('status', 'confirmed')->count();
        $quotaSnap['resources']['seats']['used'] = max((int) ($quotaSnap['resources']['seats']['used'] ?? 0), $used['seats']);
        $quotaSnap['resources']['projects']['used'] = max((int) ($quotaSnap['resources']['projects']['used'] ?? 0), $liveProjects);

        $invoices = DB::table('saas_invoices as invoice')->where('invoice.tenant_id', $tenantId)
            ->orderByDesc('invoice.issued_at')->orderByDesc('invoice.id')
            ->select(['invoice.id', 'invoice.number', 'invoice.plan_name', 'invoice.cycle', 'invoice.amount_minor', 'invoice.currency', 'invoice.issued_at', 'invoice.cancelled_at'])
            ->selectSub(DB::table('saas_refunds')->whereColumn('invoice_id', 'invoice.id')->where('state', 'approved')->selectRaw('COALESCE(SUM(amount_minor), 0)'), 'refunded_minor')
            ->paginate(10, pageName: 'invoices_page')->withQueryString();
        // The free plan a company can go back to, and why it cannot do that right now (null when it can).
        $freeVersion = $assignment === null || $version?->isFree() ? null : Plan::freeOnSale();
        $freeBlocked = $freeVersion === null ? null : $switch->blocked($assignment);

        $recentOrders = BillingOrder::query()
            ->where('tenant_id', $tenantId)
            ->with('planVersion')
            ->orderByDesc('id')
            ->paginate(10, pageName: 'orders_page')
            ->withQueryString();

        $bankTransfers = DB::table('manual_subscription_payments as payments')
            ->join('plan_versions', 'plan_versions.id', '=', 'payments.plan_version_id')
            ->leftJoin('support_tickets', 'support_tickets.id', '=', 'payments.support_ticket_id')
            ->where('payments.tenant_id', $tenantId)
            ->latest('payments.id')
            ->paginate(10, [
                'payments.public_id', 'payments.method', 'payments.state', 'payments.cycle', 'payments.amount_minor', 'payments.currency',
                'payments.review_note', 'payments.created_at', 'payments.reviewed_at', 'plan_versions.name as plan_name', 'support_tickets.public_id as ticket_id', 'support_tickets.url_reference as ticket_url_reference',
            ], 'transfers_page')
            ->withQueryString();
        $pendingTransfer = $assignment === null ? null : DB::table('manual_subscription_payments as payments')
            ->join('plan_versions', 'plan_versions.id', '=', 'payments.plan_version_id')
            ->leftJoin('support_tickets', 'support_tickets.id', '=', 'payments.support_ticket_id')
            ->where('payments.tenant_id', $tenantId)->where('payments.subscription_id', $assignment->id)->where('payments.state', 'pending')
            ->first(['payments.cycle', 'payments.amount_minor', 'payments.currency', 'payments.created_at', 'payments.submitted_by', 'plan_versions.name as plan_name', 'support_tickets.public_id as ticket_id', 'support_tickets.url_reference as ticket_url_reference']);
        if ($pendingTransfer !== null) {
            $pendingTransfer->verify_by = DisplayTime::parse($pendingTransfer->created_at)?->addHours(PaymentMethods::VERIFY_WITHIN_HOURS)->format('d M, g:i a');
        }

        return view('workspace.billing.index', [
            'panel' => Panel::Workspace,
            'account' => $request->user(),
            'available' => $available,
            'razorpayEnabled' => $razorpayEnabled,
            'manualPaymentEnabled' => $methods->manualEnabled(),
            'manualPaymentInstructions' => $methods->customerNote(),
            'bankAccount' => $methods->bankAccount(),
            'bankTransfers' => $bankTransfers,
            'pendingTransfer' => $pendingTransfer,
            'eligible' => $eligible,
            'payable' => $payable,
            'changeable' => $changeable,
            'paidTime' => $assignment === null ? null : PaidTimeLeft::of($assignment),
            'payAvailable' => $payable && $gatewayReady,
            'assignment' => $assignment,
            'cycle' => $assignment?->cycle,
            'revision' => $assignment?->revision,
            'version' => $version,
            'saleTax' => $tax,
            'plans' => $catalogPlans,
            'shortfalls' => $shortfalls,
            'openOrder' => $openOrder?->public_id,
            'openOrderRenews' => $openOrder !== null && (int) $openOrder->plan_version_id === (int) $assignment->plan_version_id && $openOrder->cycle === $assignment->cycle,
            'website' => $website,
            'selectedPlanVersion' => $selection['plan'] ?? null,
            'quota' => $quotaSnap,
            'recentOrders' => $recentOrders,
            'invoices' => $invoices,
            'leads' => LeadAllowance::of($tenantId),
            'freeVersion' => $freeVersion,
            'freeBlocked' => $freeBlocked,
            'freeBeyond' => $freeVersion === null ? null : PlanUsage::beyond($used, $freeVersion),
            'deletesAfterDays' => $freeVersion !== null && $overLimit->deletes() ? $overLimit->days() : null,
        ]);
    }

    /** The PDF of one of the company's own invoices. */
    public function invoice(Request $request, string $number, TenantContext $context, SaasInvoiceDocument $document): Response
    {
        Gate::authorize('purchaseSubscription', Membership::class);

        return $document->respond(DB::table('saas_invoices')->where('tenant_id', $context->id())->where('number', $number)->firstOrFail(), $request->boolean('download'));
    }

    public function switchToFree(SwitchToFreePlan $switch): RedirectResponse
    {
        Gate::authorize('purchaseSubscription', Membership::class);
        $free = $switch->handle();

        return redirect()->route('workspace.billing.index')->with('status', 'Your studio is on '.$free->name.' now. Everything you saved is still here.');
    }

    public function show(Request $request, string $order, RazorpayGateway $gateway, PaymentMethods $methods): View|BillingOrderResource
    {
        Gate::authorize('purchaseSubscription', Membership::class);
        $billingOrder = $this->findOrder($order);
        if ($request->routeIs('workspace.api.billing.*')) {
            return new BillingOrderResource($billingOrder);
        }

        $account = $gateway->account();
        $keyId = $billingOrder->status === 'ready' && $methods->razorpayEnabled() && $billingOrder->upgrade_from_subscription_id !== null && $account?->canReceiveWebhooks() === true
            && $account->ownsFingerprint($billingOrder->provider_account) ? $account->keyId : null;
        if ($keyId !== null) {
            $request->attributes->set('allow_razorpay_checkout', true);
        }

        return view('workspace.billing.order', ['panel' => Panel::Workspace, 'account' => $request->user(), 'order' => $billingOrder, 'keyId' => $keyId, 'razorpayEnabled' => $methods->razorpayEnabled()]);
    }

    public function store(StoreBillingOrderRequest $request, RazorpayGateway $gateway, PrepareBillingOrder $prepare, PaymentMethods $methods): JsonResponse|RedirectResponse
    {
        abort_unless($methods->razorpayEnabled(), 503, 'Razorpay checkout is currently disabled by the platform administrator.');
        $account = $this->account($gateway);
        abort_unless($account->canReceiveWebhooks(), 503, 'Configure webhook recovery before starting checkout.');
        $revision = $request->validated('subscription_revision');
        $order = $prepare->handle($account, $request->validated('plan_version'), $request->validated('cycle'),
            $request->validated('request_key'), $revision === null ? null : (int) $revision);
        if (! $request->routeIs('workspace.api.billing.*') && $request->validated('checkout_destination') === 'website') {
            return $this->websiteRedirect($order);
        }

        return $this->checkoutResponse($request, $order);
    }

    public function reconcile(Request $request, string $order, RazorpayGateway $gateway, PrepareBillingOrder $prepare): JsonResponse|RedirectResponse
    {
        Gate::authorize('purchaseSubscription', Membership::class);
        $billingOrder = $prepare->reconcile($this->account($gateway), $this->findOrder($order));

        return $this->checkoutResponse($request, $billingOrder);
    }

    public function cancel(Request $request, string $order, PrepareBillingOrder $prepare): JsonResponse|RedirectResponse
    {
        Gate::authorize('purchaseSubscription', Membership::class);
        $cancelled = $prepare->cancel($this->findOrder($order));
        if ($request->routeIs('workspace.api.billing.*') || $request->expectsJson()) {
            return (new BillingOrderResource($cancelled))->response()->setStatusCode(200);
        }

        return redirect()->route('workspace.billing.index')->with('status', 'Pending checkout order cancelled. You can now choose a new plan or billing cycle.');
    }

    public function verify(VerifyBillingCheckoutRequest $request, string $order, RazorpayGateway $gateway, SettleBillingCapture $settle): JsonResponse|RedirectResponse
    {
        Gate::authorize('purchaseSubscription', Membership::class);
        $billingOrder = $this->findOrder($order);
        $account = $this->account($gateway);

        return $this->checkoutResponse($request, $settle->handle($account, $billingOrder, $request->paymentId($billingOrder, $account)));
    }

    public function website(Request $request, string $order): RedirectResponse
    {
        Gate::authorize('purchaseSubscription', Membership::class);

        return $this->websiteRedirect($this->findOrder($order));
    }

    private function websiteRedirect(BillingOrder $order): RedirectResponse
    {
        abort_if($order->upgrade_from_subscription_id === null, 404);

        return redirect()->to(URL::temporarySignedRoute('website.checkout.start', now()->addMinutes(10), ['order' => $order->public_id]));
    }

    private function account(RazorpayGateway $gateway): RazorpayAccount
    {
        return $gateway->account() ?? abort(503, 'Checkout is unavailable.');
    }

    private function findOrder(string $order): BillingOrder
    {
        return FriendlyUrl::where(BillingOrder::query(), $order)->firstOrFail();
    }

    private function checkoutResponse(Request $request, BillingOrder $order): JsonResponse|RedirectResponse
    {
        if ($request->routeIs('workspace.api.billing.*')) {
            return (new BillingOrderResource($order))->response()->setStatusCode($order->provider_order_id === null ? 202 : 200);
        }

        return redirect()->route('workspace.billing.orders.show', ['order' => FriendlyUrl::id($order->public_id, 'order')]);
    }
}
