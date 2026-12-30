<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Entitlements\Actions\ManageSubscriptions;
use App\Domain\Entitlements\Actions\SetCompanyPlan;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\Subscription;
use App\Domain\Entitlements\SubscriptionStatus;
use App\Domain\Identity\Panel;
use App\Domain\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\ChangeSubscriptionRequest;
use App\Http\Requests\Platform\SetCompanyPlanRequest;
use App\Http\Requests\Platform\StartTrialRequest;
use App\Support\FriendlyUrl;
use App\Support\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class SubscriptionController extends Controller
{
    public function index(Request $request): View|JsonResponse
    {
        Gate::authorize('viewAny', Subscription::class);
        $filters = $request->validate(['status' => ['nullable', 'in:trial,active,grace,expired,suspended'], 'search' => ['nullable', 'string', 'max:80'], 'page' => ['nullable', 'integer', 'min:1'], 'per_page' => PerPage::VALIDATION_RULE, 'tenant_id' => ['prohibited'], 'company' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'], 'plan' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/']]);
        $prefix = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filters['search'] ?? '').'%';
        $perPage = $request->expectsJson()
            ? (is_numeric($filters['per_page'] ?? null) ? (int) $filters['per_page'] : 20)
            : PerPage::resolve(20, $request);
        $subscriptions = DB::table('tenant_subscriptions as s')->join('tenants as t', 't.id', '=', 's.tenant_id')->join('plan_versions as v', 'v.id', '=', 's.plan_version_id')->join('plans as p', 'p.id', '=', 's.plan_id')
            ->when($filters['company'] ?? null, fn ($q, $id) => $q->whereIn('t.id', FriendlyUrl::where(DB::table('tenants'), $id)->select('id')))
            ->when($filters['plan'] ?? null, fn ($q, $id) => $q->whereIn('p.id', FriendlyUrl::where(DB::table('plans'), $id)->select('id')))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('s.status', $status))
            ->when($filters['search'] ?? null, fn ($q) => $q->where(fn ($sub) => $sub->where('t.name', 'like', $prefix)->orWhere('v.name', 'like', $prefix)->orWhere('s.public_id', 'like', $prefix)))
            ->orderBy('s.ends_at')->orderBy('s.id')
            ->select(['s.public_id as subscription', 't.public_id as tenant', 't.name as company', 't.url_reference as company_url_reference', 'p.public_id as plan', 'p.code as plan_code', 'v.public_id as plan_version', 'v.name as plan_name', 'v.version', 'v.currency', 'v.monthly_amount_minor', 'v.quarterly_amount_minor', 'v.half_yearly_amount_minor', 'v.annual_amount_minor', 'v.seat_limit', 'v.project_limit', 'v.storage_limit_bytes', 'v.meta_integration', 's.cycle', 's.status', 's.starts_at', 's.ends_at', 's.grace_ends_at', 's.revision'])
            ->paginate($perPage)->withQueryString();
        $subscriptions->getCollection()->transform(function ($row) {
            $row->effective_status = SubscriptionStatus::from($row->status)->effective($row->ends_at, $row->grace_ends_at)->value;

            return $row;
        });
        if ($request->expectsJson()) {
            return response()->json($subscriptions);
        }
        $now = now();
        $metrics = DB::table('tenant_subscriptions')->selectRaw(
            "count(*) as total,
            count(case when status = 'active' and ends_at > ? then 1 end) as active,
            count(case when status = 'trial' and ends_at > ? then 1 end) as trial,
            count(case when status in ('suspended', 'expired', 'grace') or (status in ('active', 'trial') and ends_at <= ?) then 1 end) as attention",
            [$now, $now, $now]
        )->firstOrFail();
        $canManage = Gate::allows('manage', Subscription::class);

        return view('platform.subscriptions', ['panel' => Panel::Platform, 'account' => $request->user(), 'subscriptions' => $subscriptions, 'filters' => $filters,
            'filterPlanName' => ! empty($filters['plan']) ? FriendlyUrl::where(DB::table('plans'), $filters['plan'])->value('name') : null,
            'metrics' => $metrics,
            'canOpenCompany' => Gate::allows('viewAny', Tenant::class), 'canOpenPlan' => Gate::allows('viewAny', Plan::class),
            'companies' => $canManage ? DB::table('tenants')->where('status', 'active')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('tenant_subscriptions')->whereColumn('tenant_id', 'tenants.id'))->orderBy('name')->limit(100)->get(['public_id', 'name']) : collect(),
            'plans' => $canManage ? DB::table('plans')->join('plan_versions as v', 'v.id', '=', 'plans.published_version_id')->where('plans.status', 'published')->where('plans.code', 'not like', Plan::OWN_PREFIX.'%')->where('v.seat_limit', '>', 0)->orderBy('plans.name')->limit(100)->get(['plans.public_id', 'plans.name', 'v.monthly_amount_minor', 'v.annual_amount_minor', 'v.seat_limit']) : collect(),
        ]);
    }

    public function store(StartTrialRequest $request, ManageSubscriptions $subscriptions): JsonResponse|RedirectResponse
    {
        $data = $request->validated();
        $free = ($data['assignment'] ?? null) === 'free';
        $result = $free ? $subscriptions->activateFree($request->actor(), $data) : $subscriptions->startTrial($request->actor(), $data);

        return $request->expectsJson() ? response()->json($result['body'], $result['status']) : redirect()->route('platform.subscriptions.index')->with('status', $free ? 'Free subscription activated.' : 'Trial started. No payment was recorded.');
    }

    public function change(ChangeSubscriptionRequest $request, string $publicId, ManageSubscriptions $subscriptions): JsonResponse|RedirectResponse
    {
        $validated = $request->validated();
        $result = $subscriptions->change($request->actor(), $publicId, $validated);
        $message = match ($validated['action']) {
            'change_plan' => 'Subscription plan updated.',
            'change_cycle' => 'Subscription billing cycle updated.',
            'renew' => 'Subscription period renewed.',
            'extend' => 'Extra days added. No payment was recorded.',
            default => 'Subscription access updated.',
        };

        return $request->expectsJson() ? response()->json($result['body'], $result['status']) : redirect()->route('platform.subscriptions.index')->with('status', $message);
    }

    /** Own limits or an own price for one company. */
    public function own(SetCompanyPlanRequest $request, string $company, SetCompanyPlan $plans): JsonResponse|RedirectResponse
    {
        $tenant = FriendlyUrl::where(DB::table('tenants'), $company)->firstOrFail(['id', 'public_id']);
        $result = $plans->handle($request->actor(), (int) $tenant->id, $request->validated());

        return $request->expectsJson() ? response()->json($result['body'], $result['status'])
            : redirect()->route('platform.companies.show', ['company' => $tenant->public_id, 'tab' => 'subscription'])->with('status', 'This company has its own limits now.');
    }
}
