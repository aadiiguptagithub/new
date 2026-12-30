<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Entitlements\Models\Plan;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use App\Support\FriendlyUrl;
use App\Support\ReadableId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class PlatformSearchController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:80']]);
        $query = trim((string) ($data['q'] ?? ''));

        if (mb_strlen($query) < 2) {
            return response()->json(['groups' => []]);
        }

        $term = '%'.addcslashes($query, '\\%_').'%';
        $groups = [];

        if (Gate::allows('viewAny', Tenant::class)) {
            $companies = DB::table('tenants')
                ->where(function ($q) use ($term): void {
                    $q->where('name', 'like', $term)
                        ->orWhere('slug', 'like', $term)
                        ->orWhere('contact_email', 'like', $term)
                        ->orWhere('public_id', 'like', $term);
                })
                ->latest('id')
                ->limit(5)
                ->get(['public_id', 'url_reference', 'name', 'status', 'contact_email']);

            if ($companies->isNotEmpty()) {
                $groups[] = [
                    'label' => 'Companies',
                    'items' => $companies->map(fn (object $c) => [
                        'title' => $c->name,
                        'meta' => ReadableId::company((string) $c->public_id).' · '.ucfirst((string) $c->status),
                        'url' => route('platform.companies.show', FriendlyUrl::ref($c->url_reference ?? null, (string) $c->public_id, (string) $c->name)),
                    ])->all(),
                ];
            }
        }

        if (Gate::allows('viewAny', Plan::class)) {
            $plans = DB::table('plans as p')
                ->join('plan_versions as v', 'v.id', '=', 'p.latest_version_id')
                ->where(function ($q) use ($term): void {
                    $q->where('v.name', 'like', $term)
                        ->orWhere('p.code', 'like', $term)
                        ->orWhere('p.public_id', 'like', $term);
                })
                ->orderBy('v.name')
                ->limit(5)
                ->get(['p.public_id', 'p.code', 'p.status', 'v.name']);

            if ($plans->isNotEmpty()) {
                $groups[] = [
                    'label' => 'Plans & Pricing',
                    'items' => $plans->map(fn (object $p) => [
                        'title' => $p->name,
                        'meta' => $p->code.' · '.ucfirst((string) $p->status),
                        'url' => route('platform.plans.show', FriendlyUrl::ref($p->code, (string) $p->public_id, (string) $p->code)),
                    ])->all(),
                ];
            }
        }

        if (Gate::allows(Permission::ManageFinance->value)) {
            $invoices = DB::table('saas_invoices')
                ->where(function ($q) use ($term): void {
                    $q->where('number', 'like', $term)
                        ->orWhere('company_name', 'like', $term)
                        ->orWhere('plan_name', 'like', $term);
                })
                ->latest('id')
                ->limit(5)
                ->get(['id', 'number', 'company_name', 'plan_name', 'issued_at']);

            if ($invoices->isNotEmpty()) {
                $groups[] = [
                    'label' => 'Invoices & Payments',
                    'items' => $invoices->map(fn (object $inv) => [
                        'title' => ReadableId::invoice((string) $inv->number, $inv->issued_at, (int) $inv->id).' · '.$inv->company_name,
                        'meta' => $inv->plan_name.' · '.$inv->number,
                        'url' => route('platform.saas-invoices.show', (string) $inv->number.'-'.FriendlyUrl::slug((string) $inv->company_name)),
                    ])->all(),
                ];
            }
        }

        return response()->json(['groups' => $groups]);
    }
}
