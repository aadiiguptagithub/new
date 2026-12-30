<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Boq\BoqLeadScope;
use App\Domain\Crm\ClientScope;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Support\FriendlyUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class WorkspaceSearchController extends Controller
{
    public function __invoke(Request $request, TenantContext $context): JsonResponse
    {
        Gate::authorize(Permission::ReadWorkspace->value);
        $data = $request->validate(['q' => ['nullable', 'string', 'max:80']]);
        $query = trim((string) ($data['q'] ?? ''));

        if (mb_strlen($query) < 2) {
            return response()->json(['groups' => []]);
        }

        $tenantId = $context->id();
        $term = '%'.addcslashes($query, '\\%_').'%';
        $groups = [];

        $canViewAllLeads = Gate::allows(Permission::ViewAllLeads->value);
        $canViewRecords = ClientScope::canRead();
        // A salesperson and a BOQ Maker find only the clients and projects of their own leads.
        $clientScope = app(ClientScope::class);
        $memberId = (int) ($request->attributes->get('membership')->membership_id ?? 0);

        if (Gate::allows(Permission::EditLeads->value)) {
            $leads = DB::table('leads')
                ->where('tenant_id', $tenantId)
                ->when(! $canViewAllLeads, fn ($q) => $q->where('assignee_id', $memberId))
                ->where(function ($q) use ($term) {
                    $q->where('name', 'like', $term)
                        ->orWhere('email', 'like', $term)
                        ->orWhere('phone', 'like', $term);
                })
                ->latest('id')
                ->limit(6)
                ->get(['public_id', 'url_reference', 'name', 'phone', 'email']);

            if ($leads->isNotEmpty()) {
                $groups[] = [
                    'label' => 'Leads',
                    'items' => $leads->map(fn (object $r) => [
                        'title' => $r->name,
                        'meta' => $r->phone ?: ($r->email ?: 'Lead'),
                        'url' => route('workspace.leads.show', $r->url_reference ?? $r->public_id),
                    ])->all(),
                ];
            }
        }

        if (! $canViewRecords) {
            return response()->json(['groups' => $groups]);
        }

        $clients = $clientScope->limitClients(DB::table('clients'))
            ->where('tenant_id', $tenantId)
            ->where(function ($q) use ($term) {
                $q->where('name', 'like', $term)
                    ->orWhere('email', 'like', $term)
                    ->orWhere('phone', 'like', $term)
                    ->orWhere('city', 'like', $term);
            })
            ->latest('id')
            ->limit(6)
            ->get(['public_id', 'url_reference', 'name', 'city', 'phone']);

        if ($clients->isNotEmpty()) {
            $groups[] = [
                'label' => 'Clients',
                'items' => $clients->map(fn (object $r) => [
                    'title' => $r->name,
                    'meta' => $r->city ?: ($r->phone ?: 'Client'),
                    'url' => route('workspace.clients.show', FriendlyUrl::ref($r->url_reference ?? null, $r->public_id, $r->name)),
                ])->all(),
            ];
        }

        $projects = $clientScope->limitProjects(DB::table('projects'))
            ->leftJoin('clients as p_client', fn ($j) => $j->on('p_client.id', '=', 'projects.client_id')->on('p_client.tenant_id', '=', 'projects.tenant_id'))
            ->where('projects.tenant_id', $tenantId)
            ->where(function ($q) use ($term) {
                $q->where('projects.name', 'like', $term)
                    ->orWhere('projects.city', 'like', $term);
            })
            ->latest('projects.id')
            ->limit(6)
            ->get(['projects.public_id', 'projects.url_reference', 'projects.name', 'projects.city', 'p_client.name as client_name']);

        if ($projects->isNotEmpty()) {
            $groups[] = [
                'label' => 'Projects',
                'items' => $projects->map(fn (object $r) => [
                    'title' => $r->name,
                    'meta' => $r->city ?: 'Project',
                    'url' => route('workspace.projects.show', FriendlyUrl::ref($r->url_reference ?? null, $r->public_id, $r->client_name ?? null, $r->name)),
                ])->all(),
            ];
        }

        if (Gate::allows(Permission::EditBoq->value)) {
            // A BOQ Maker finds only the BOQs of the leads given to them.
            $boqs = app(BoqLeadScope::class)->limitDocuments(DB::table('boq_templates'))
                ->leftJoin('leads as b_lead', fn ($j) => $j->on('b_lead.id', '=', 'boq_templates.lead_id')->on('b_lead.tenant_id', '=', 'boq_templates.tenant_id'))
                ->where('boq_templates.tenant_id', $tenantId)
                ->where('boq_templates.kind', 'scope')
                ->where('boq_templates.name', 'like', $term)
                ->latest('boq_templates.id')
                ->limit(6)
                ->get(['boq_templates.public_id', 'boq_templates.url_reference', 'boq_templates.name', 'boq_templates.status', 'b_lead.name as lead_name']);

            if ($boqs->isNotEmpty()) {
                $groups[] = [
                    'label' => 'BOQs',
                    'items' => $boqs->map(fn (object $r) => [
                        'title' => $r->name,
                        'meta' => ucfirst((string) $r->status).' BOQ',
                        'url' => route('workspace.boq.show', FriendlyUrl::ref($r->url_reference ?? null, $r->public_id, $r->lead_name ?? null, $r->name)),
                    ])->all(),
                ];
            }
        }

        return response()->json(['groups' => $groups]);
    }
}
