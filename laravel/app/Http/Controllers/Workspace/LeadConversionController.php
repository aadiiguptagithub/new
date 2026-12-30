<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Boq\BoqQuotations;
use App\Domain\Crm\ClientScope;
use App\Domain\Crm\ConvertLead;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\Models\Client;
use App\Domain\Crm\Models\LeadConversion;
use App\Domain\Crm\Models\Project;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Workspace\LeadConversionRequest;
use App\Support\FriendlyUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class LeadConversionController extends Controller
{
    public function create(Request $request, string $quote, BoqQuotations $quotes, ConvertLead $conversion, TenantContext $context): View|RedirectResponse
    {
        Gate::authorize('create', LeadConversion::class);
        $record = $quotes->find($quote);
        $prior = $conversion->forLead($record->lead_id);
        $lead = DB::table('leads')->where('tenant_id', $context->id())->where('id', $record->lead_id)->firstOrFail();
        if ($prior !== null) {
            return redirect()->route('workspace.conversions.show', FriendlyUrl::id($prior->public_id, $lead->name));
        }
        $filter = $request->validate(['search' => ['nullable', 'string', 'max:80']]);

        return view('workspace.conversions.create', [
            'panel' => Panel::Workspace, 'account' => $request->user(), 'quote' => $quotes->present($record), 'lead' => $lead,
            'clients' => Client::query()->when($filter['search'] ?? null, fn ($rows, $search) => $rows->where('name', 'like', addcslashes($search, '%_\\').'%'))
                ->orderBy('name')->limit(100)->get(['public_id', 'name']),
            // A repeat enquiry already belongs to a client; the form shows that client as the choice.
            'linkedClient' => ($lead->client_id ?? null) !== null ? Client::query()->whereKey($lead->client_id)->first(['public_id', 'name']) : null,
        ]);
    }

    public function store(LeadConversionRequest $request, string $quote, ConvertLead $conversion): JsonResponse|RedirectResponse
    {
        $result = $conversion->convert($request->user(), $quote, $request->validated());

        return $request->expectsJson() || $request->routeIs('workspace.api.*') ? response()->json($result, 201)
            : redirect()->route('workspace.conversions.show', FriendlyUrl::id($result['conversion'], $request->validated('project_name')))->with('status', 'Client and confirmed project linked.');
    }

    public function show(Request $request, string $conversion, BoqQuotations $quotes, LeadDirectory $leads): View|JsonResponse
    {
        Gate::authorize(Permission::ReadWorkspace->value);
        abort_unless(ClientScope::canRead(), 403, 'You do not have permission to view conversions.');
        $record = FriendlyUrl::where(LeadConversion::query(), $conversion)->firstOrFail();
        // A salesperson reads the conversions of their own leads, a BOQ Maker those of the leads given to them.
        abort_unless(app(ClientScope::class)->allowsLead((int) $record->getAttribute('lead_id')), 404);
        $result = json_decode($record->getAttribute('response'), true, flags: JSON_THROW_ON_ERROR);
        $quote = $quotes->present($quotes->find($result['quotation']));
        $project = Project::query()->where('public_id', $result['project'])->firstOrFail(['public_id', 'name', 'status']);
        $client = Client::query()->where('public_id', $result['client'])->firstOrFail(['public_id', 'name']);
        $lead = $leads->find($result['lead']);

        return $request->expectsJson() || $request->routeIs('workspace.api.*') ? response()->json(['conversion' => $result, 'project' => $project, 'client' => $client])
            : view('workspace.conversions.show', ['panel' => Panel::Workspace, 'account' => $request->user(), 'result' => $result,
                'project' => $project, 'client' => $client, 'lead' => $lead, 'quote' => $quote, 'createdAt' => $record->getAttribute('created_at')]);
    }
}
