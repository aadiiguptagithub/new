<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\Actions\AvailableMemberships;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Support\FriendlyUrl;
use App\Support\WorkspaceAnnouncements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class FoundationController extends Controller
{
    public function index(Request $request, AvailableMemberships $memberships, TenantContext $context): View
    {
        Gate::authorize(Permission::ReadWorkspace->value);
        $filters = $request->validate(['role' => ['nullable', Rule::in(['owner', 'manager', 'estimator', 'sales', 'viewer'])], 'status' => ['nullable', Rule::in(['active'])], 'tenant_id' => ['prohibited']]);
        $rows = $memberships->query($request->user())
            ->leftJoin('tenant_subscriptions as sub', 'sub.tenant_id', '=', 'tenants.id')
            ->leftJoin('plan_versions as pv', 'pv.id', '=', 'sub.plan_version_id')
            ->addSelect(['tenants.city as tenant_city', 'pv.name as plan_name', 'sub.status as subscription_status'])
            ->when($filters['role'] ?? null, fn ($query, $role) => $query->where('memberships.role', $role))
            ->limit(100)
            ->get();

        $activeTenantId = $context->id();
        $activeMembership = $request->attributes->get('membership');

        return view('workspace.home', [
            'panel' => Panel::Workspace,
            'account' => $request->user(),
            'memberships' => $rows,
            'filters' => $filters,
            'activeTenantId' => $activeTenantId,
            'activeMembership' => $activeMembership,
        ]);
    }

    public function show(Request $request, string $publicId): JsonResponse
    {
        $membership = FriendlyUrl::where(Membership::query(), $publicId)->firstOrFail();
        Gate::authorize('view', $membership);

        return response()->json(['membership' => $membership->public_id, 'role' => $membership->role]);
    }

    public function announcements(Request $request, TenantContext $context): View
    {
        Gate::authorize(Permission::ReadWorkspace->value);
        $request->validate(['page' => ['nullable', 'integer', 'between:1,10000']]);
        $notices = WorkspaceAnnouncements::visibleForTenant($context->id(), now())
            ->orderByDesc('pa.published_at')
            ->orderByDesc('pa.id')
            ->paginate(20, ['pa.title', 'pa.message', 'pa.published_at']);

        return view('workspace.announcements', ['panel' => Panel::Workspace, 'account' => $request->user(), 'notices' => $notices]);
    }

    public function entitlements(ManageQuota $quota): JsonResponse
    {
        Gate::authorize(Permission::ManageCompany->value);

        return response()->json($quota->snapshot());
    }

    public function context(Request $request): JsonResponse
    {
        return response()->json([
            'tenant' => $request->attributes->get('membership')->public_id,
            'role' => $request->attributes->get('membership')->role,
        ]);
    }
}
