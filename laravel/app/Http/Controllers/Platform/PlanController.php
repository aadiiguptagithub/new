<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Entitlements\Actions\ManagePlanCatalogue;
use App\Domain\Entitlements\Actions\MovePlanCustomers;
use App\Domain\Entitlements\Jobs\MoveCustomersToNewPrices;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\PlanExtras;
use App\Domain\Entitlements\PlanStatus;
use App\Domain\Identity\Panel;
use App\Domain\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\ArchivePlanRequest;
use App\Http\Requests\Platform\DeletePlanRequest;
use App\Http\Requests\Platform\MovePlanCustomersRequest;
use App\Http\Requests\Platform\PlanVisibilityRequest;
use App\Http\Requests\Platform\PublishPlanRequest;
use App\Http\Requests\Platform\StorePlanRequest;
use App\Http\Requests\Platform\StorePlanVersionRequest;
use App\Http\Requests\Platform\UpdatePlanRequest;
use App\Http\Resources\Platform\PlanResource;
use App\Http\Resources\Platform\PlanVersionResource;
use App\Support\FriendlyUrl;
use App\Support\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PlanController extends Controller
{
    public function index(Request $request): View|AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Plan::class);
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:80'], 'status' => ['nullable', Rule::enum(PlanStatus::class)], 'sort' => ['nullable', 'in:name,code'], 'per_page' => PerPage::VALIDATION_RULE, 'page' => ['nullable', 'integer', 'min:1'], 'tenant_id' => ['prohibited']]);
        $prefix = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filters['search'] ?? '').'%';
        $perPage = $request->expectsJson()
            ? (is_numeric($filters['per_page'] ?? null) ? (int) $filters['per_page'] : 12)
            : PerPage::resolve(12, $request);
        // Plans made for one company are opened from that company's page.
        $plans = Plan::query()->with(['latestVersion', 'publishedVersion'])->where('code', 'not like', Plan::OWN_PREFIX.'%')
            ->when($filters['search'] ?? null, fn ($query) => $query->where(fn ($query) => $query->where('name', 'like', $prefix)->orWhere('code', 'like', $prefix)))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->orderBy($filters['sort'] ?? 'name')->orderBy('id')->paginate($perPage)->withQueryString();

        if ($request->expectsJson()) {
            return PlanResource::collection($plans);
        }

        $planMetrics = DB::table('plans')->where('code', 'not like', Plan::OWN_PREFIX.'%')->selectRaw(
            "count(*) as total,
            count(case when status = 'published' then 1 end) as published,
            count(case when status = 'draft' then 1 end) as draft,
            count(case when status = 'archived' then 1 end) as archived,
            (select count(*) from tenant_subscriptions) as subscribers"
        )->firstOrFail();

        $catalogue = app(ManagePlanCatalogue::class);
        $linkedIds = $catalogue->linkedPlanIds($plans->getCollection()->pluck('id')->all());
        $planDeletable = [];
        foreach ($plans as $planItem) {
            $planDeletable[$planItem->id] = ! isset($linkedIds[$planItem->id]);
        }

        return view('platform.plans.index', [
            'panel' => Panel::Platform,
            'account' => $request->user(),
            'plans' => $plans,
            'filters' => $filters,
            'planMetrics' => $planMetrics,
            'planDeletable' => $planDeletable,
            'hiddenPlans' => PlanExtras::hidden(),
        ]);
    }

    public function show(Request $request, string $publicId): View|PlanResource
    {
        Gate::authorize('viewAny', Plan::class);
        $plan = $this->find($publicId)->load(['latestVersion', 'publishedVersion']);
        if ($request->expectsJson()) {
            return new PlanResource($plan);
        }

        return view('platform.plans.show', [
            'panel' => Panel::Platform,
            'account' => $request->user(),
            'plan' => $plan,
            'subscriptionCount' => DB::table('tenant_subscriptions')->where('plan_id', $plan->id)->count(),
            'hidden' => PlanExtras::isHidden($plan->id),
            'waitingCustomers' => $plan->published_version_id === null ? 0 : MovePlanCustomers::waiting($plan)->count(),
            'onlyFreePlan' => $plan->status === PlanStatus::Published && Plan::freeOnSale()?->plan_id === $plan->id
                && Plan::query()->onSale()->whereKeyNot($plan->id)->whereHas('publishedVersion', fn ($version) => $version->where('monthly_amount_minor', 0)->where('annual_amount_minor', 0))->doesntExist(),
            'canDelete' => ! app(ManagePlanCatalogue::class)->hasLinkedRecords($plan->id),
            'versions' => $plan->versions()->orderByDesc('version')->paginate(PerPage::resolve(20, $request))->withQueryString(),
            'events' => DB::table('plan_events')->where('plan_id', $plan->id)->orderByDesc('id')->limit(10)->get(['action', 'created_at']),
        ]);
    }

    public function versions(Request $request, string $publicId): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Plan::class);
        $request->validate(['page' => ['nullable', 'integer', 'min:1']]);

        return PlanVersionResource::collection($this->find($publicId)->versions()->orderByDesc('version')->paginate(20));
    }

    public function store(StorePlanRequest $request, ManagePlanCatalogue $catalogue): JsonResponse|RedirectResponse
    {
        return $this->respond($request, $catalogue->create($request->actor(), $request->validated()), 'Plan created. Review it before publishing.');
    }

    public function update(UpdatePlanRequest $request, string $publicId, ManagePlanCatalogue $catalogue): JsonResponse|RedirectResponse
    {
        $published = $request->boolean('publish_now');

        return $this->respond($request, $catalogue->update($request->actor(), $this->find($publicId), $request->validated()), $published ? 'Plan updated and published.' : 'Plan details saved as a new draft.');
    }

    public function destroy(DeletePlanRequest $request, string $publicId, ManagePlanCatalogue $catalogue): JsonResponse|RedirectResponse
    {
        $result = $catalogue->delete($request->actor(), $this->find($publicId), $request->validated());

        return $request->expectsJson()
            ? response()->json($result['body'], $result['status'])
            : redirect()->route('platform.plans.index')->with('status', 'Plan permanently deleted.');
    }

    public function version(StorePlanVersionRequest $request, string $publicId, ManagePlanCatalogue $catalogue): JsonResponse|RedirectResponse
    {
        return $this->respond($request, $catalogue->version($request->actor(), $this->find($publicId), $request->validated()), 'New price version saved as a draft.');
    }

    public function publish(PublishPlanRequest $request, string $publicId, ManagePlanCatalogue $catalogue): JsonResponse|RedirectResponse
    {
        return $this->respond($request, $catalogue->publish($request->actor(), $this->find($publicId), $request->validated()), 'Plan pricing published.');
    }

    public function archive(ArchivePlanRequest $request, string $publicId, ManagePlanCatalogue $catalogue): JsonResponse|RedirectResponse
    {
        return $this->respond($request, $catalogue->archive($request->actor(), $this->find($publicId), $request->validated()), 'Plan archived. Saved price versions have been retained.');
    }

    public function reopen(ArchivePlanRequest $request, string $publicId, ManagePlanCatalogue $catalogue): JsonResponse|RedirectResponse
    {
        return $this->respond($request, $catalogue->reopen($request->actor(), $this->find($publicId), $request->validated()), 'Plan opened again as a draft. Publish it to sell it.');
    }

    public function visibility(PlanVisibilityRequest $request, string $publicId, ManagePlanCatalogue $catalogue): JsonResponse|RedirectResponse
    {
        return $this->respond($request, $catalogue->visibility($request->actor(), $this->find($publicId), $request->validated()),
            $request->boolean('hidden') ? 'Plan hidden. Companies cannot pick it; you can still give it to one.' : 'Plan is shown for sale again.');
    }

    /** Companies still on an older price or limit of this plan go to the published one. */
    public function moveCustomers(MovePlanCustomersRequest $request, string $publicId, MovePlanCustomers $customers): JsonResponse|RedirectResponse
    {
        $plan = $this->find($publicId)->load('publishedVersion');
        if ($plan->publishedVersion === null || $plan->revision !== (int) $request->validated('revision')) {
            throw new PlanConflict('This plan changed. Refresh and try again.');
        }
        $actor = $request->actor();
        Gate::forUser($actor)->authorize('manageAccess', Tenant::class);
        $over = $request->boolean('accept_over_limit');
        $waiting = MovePlanCustomers::waiting($plan)->count();
        if ($waiting > MovePlanCustomers::AT_ONCE) {
            MoveCustomersToNewPrices::dispatch($plan->id, $plan->publishedVersion->id, $actor->id, $over);
            $message = number_format($waiting).' companies are being moved in the background. This page shows how many are left.';
        } else {
            $result = $customers->handle($plan, $plan->publishedVersion, $actor->id, $over);
            $message = $result['moved'].' '.($result['moved'] === 1 ? 'company is' : 'companies are').' on version '.$plan->publishedVersion->version.' now.'
                .($result['over_limit'] > 0 ? ' '.$result['over_limit'].' use more than its limits and stayed.' : '')
                .($result['paying'] > 0 ? ' '.$result['paying'].' have a payment on its way and stayed.' : '');
        }

        return $this->respond($request, ['body' => ['plan' => $plan->public_id, 'waiting' => MovePlanCustomers::waiting($plan)->count()], 'status' => 200], $message);
    }

    private function find(string $publicId): Plan
    {
        return FriendlyUrl::where(Plan::query(), $publicId)->firstOrFail();
    }

    private function respond(Request $request, array $result, string $message): JsonResponse|RedirectResponse
    {
        return $request->expectsJson() ? response()->json($result['body'], $result['status']) : redirect()->route('platform.plans.show', ['publicId' => $result['body']['plan']])->with('status', $message);
    }
}
