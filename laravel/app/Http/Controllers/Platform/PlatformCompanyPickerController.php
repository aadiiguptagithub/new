<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Billing\SaleTax;
use App\Domain\Entitlements\BillingCycle;
use App\Domain\Entitlements\Models\Subscription;
use App\Domain\Entitlements\PlanPrice;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class PlatformCompanyPickerController extends Controller
{
    public function __invoke(Request $request, SaleTax $tax): JsonResponse
    {
        $data = $request->validate([
            'scope' => ['nullable', 'in:all,unsubscribed,paid'],
            'q' => ['nullable', 'string', 'max:80'],
        ]);
        $scope = (string) ($data['scope'] ?? 'all');
        $query = trim((string) ($data['q'] ?? ''));
        $term = $query !== '' ? '%'.addcslashes($query, '\\%_').'%' : null;

        if ($scope === 'unsubscribed') {
            Gate::authorize('manage', Subscription::class);
            $rows = DB::table('tenants')
                ->where('status', 'active')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('tenant_subscriptions')->whereColumn('tenant_id', 'tenants.id'))
                ->when($term !== null, fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', $term)->orWhere('slug', 'like', $term)->orWhere('contact_email', 'like', $term)))
                ->orderBy('name')
                ->limit(40)
                ->get(['public_id', 'name']);

            return response()->json([
                'options' => $rows->map(fn (object $r) => [
                    'value' => (string) $r->public_id,
                    'label' => (string) $r->name,
                ])->all(),
            ]);
        }

        if ($scope === 'paid') {
            Gate::authorize(Permission::ManageFinance->value);
            $rows = DB::table('tenants')
                ->join('tenant_subscriptions', 'tenant_subscriptions.tenant_id', '=', 'tenants.id')
                ->join('plan_versions', 'plan_versions.id', '=', 'tenant_subscriptions.plan_version_id')
                ->where('tenants.status', 'active')
                ->where('tenant_subscriptions.status', '<>', 'suspended')
                ->whereRaw(BillingCycle::sqlAmountCase('tenant_subscriptions', 'plan_versions').' > 0')
                ->when($term !== null, fn ($q) => $q->where(fn ($w) => $w->where('tenants.name', 'like', $term)->orWhere('tenants.slug', 'like', $term)->orWhere('plan_versions.name', 'like', $term)))
                ->orderBy('tenants.name')
                ->orderBy('tenants.id')
                ->limit(40)
                ->get([
                    'tenants.public_id',
                    'tenants.name',
                    'plan_versions.name as plan_name',
                    'tenant_subscriptions.cycle',
                    'plan_versions.monthly_amount_minor',
                    'plan_versions.quarterly_amount_minor',
                    'plan_versions.half_yearly_amount_minor',
                    'plan_versions.annual_amount_minor',
                ]);

            return response()->json([
                'options' => $rows->map(function (object $r) use ($tax): array {
                    $minor = $tax->total(BillingCycle::amountFromVersion($r, (string) $r->cycle));

                    return [
                        'value' => (string) $r->public_id,
                        'label' => $r->name.' · '.$r->plan_name.' ('.BillingCycle::label((string) $r->cycle).') · ₹'.PlanPrice::format($minor),
                    ];
                })->all(),
            ]);
        }

        // Support staff open tickets for any company, so they can search the same names the ticket form lists.
        abort_unless(Gate::allows('viewAny', Tenant::class) || Gate::allows('manage', PlatformUser::class)
            || Gate::allows(Permission::ManageSupport->value), 403);
        $rows = DB::table('tenants')
            ->where('status', 'active')
            ->when($term !== null, fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', $term)->orWhere('slug', 'like', $term)->orWhere('contact_email', 'like', $term)))
            ->orderBy('name')
            ->limit(40)
            ->get(['public_id', 'name']);

        return response()->json([
            'options' => $rows->map(fn (object $r) => [
                'value' => (string) $r->public_id,
                'label' => (string) $r->name,
            ])->all(),
        ]);
    }
}
