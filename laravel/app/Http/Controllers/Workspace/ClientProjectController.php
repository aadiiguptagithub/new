<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Boq\BoqLeadScope;
use App\Domain\Boq\BoqWorkspace;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Crm\ClientDocuments;
use App\Domain\Crm\ClientProjects;
use App\Domain\Crm\ClientScope;
use App\Domain\Crm\LeadAccess;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadSource;
use App\Domain\Crm\Models\Client;
use App\Domain\Crm\Models\LeadConversion;
use App\Domain\Crm\Models\Project;
use App\Domain\Crm\TeamClients;
use App\Domain\Crm\WorkspaceSettings;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Http\Controllers\Controller;
use App\Support\FriendlyUrl;
use App\Support\ListFilters;
use App\Support\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ClientProjectController extends Controller
{
    public function index(Request $request, string $kind, ClientProjects $directory): View|JsonResponse
    {
        Gate::authorize(Permission::ReadWorkspace->value);
        abort_unless(ClientScope::canRead(), 403, 'You do not have permission to view clients and projects.');
        $filter = $request->validate([
            'search' => ['nullable', 'string', 'max:80'],
            'client' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
            'status' => ['nullable', 'in:active'],
            'view' => ['nullable', Rule::in($kind === 'clients' ? array_keys(ClientProjects::VIEWS) : ['new'])],
            'owner' => ['nullable', 'string', 'regex:/\A('.ClientProjects::NOBODY.'|[0-9a-hjkmnp-tv-zA-HJKMNP-TV-Z]{26})\z/'],
            'city' => ['nullable', 'string', 'max:120'],
            'project_type' => ['nullable', 'string', 'max:80'],
            'property_type' => ['nullable', 'string', 'max:80'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'between:1,10000'],
            'client_detail' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
            'profile_files' => ['nullable', 'integer', 'between:1,10000'],
        ]);
        if (isset($filter['client']) && ! FriendlyUrl::isRawUlid($filter['client'])) {
            $filter['client'] = FriendlyUrl::where($directory->clientQuery(), $filter['client'])->value('public_id') ?? abort(404);
        }
        $clients = $kind === 'clients';
        $chosen = $filter;
        $query = $clients ? $directory->clients($filter) : $directory->projects($filter);
        $query->select($clients
            ? ['public_id', 'url_reference', 'name', 'email', 'phone', 'city', 'revision']
            : ['projects.public_id', 'projects.url_reference', 'projects.name', 'projects.city', 'projects.status', 'projects.revision', 'client.name as client_name', 'client.public_id as client', 'client.url_reference as client_url_reference']);
        $stats = [];
        if (! $request->expectsJson()) {
            if ($clients) {
                $scope = app(ClientScope::class);
                $query->addSelect(['address', 'created_at'])->selectSub($directory->projectsOfClient()->selectRaw('COUNT(*)'), 'project_count')
                    ->selectSub($directory->followUps()->selectRaw('MIN(task.starts_at)'), 'next_follow_up');
                $statRow = DB::query()
                    ->selectSub($directory->clientQuery()->toBase()->selectRaw('COUNT(*)'), 'clients')
                    ->selectSub($directory->projectQuery()->toBase()->selectRaw('COUNT(*)'), 'projects')
                    ->selectSub($directory->projectQuery()->toBase()->selectRaw('COUNT(DISTINCT client_id)'), 'linked_clients')
                    ->firstOrFail();
                $stats = ['clients' => (int) $statRow->clients, 'projects' => (int) $statRow->projects, 'linked_clients' => (int) $statRow->linked_clients, 'views' => $directory->tally()];
                $relatedLead = DB::table('projects as project')->join('leads as lead', fn ($join) => $join->on('lead.id', '=', 'project.lead_id')->on('lead.tenant_id', '=', 'project.tenant_id'))
                    ->whereColumn('project.client_id', 'clients.id')->whereColumn('project.tenant_id', 'clients.tenant_id')
                    ->latest('project.id')->limit(1);
                $scope->limitProjects($relatedLead, 'project.lead_id');
                $query->selectSub((clone $relatedLead)->select('lead.public_id'), 'lead_public_id')
                    ->selectSub((clone $relatedLead)->selectRaw('COALESCE(lead.url_reference, lead.public_id)'), 'lead_ref')
                    ->selectSub((clone $relatedLead)->select('lead.assignee_id'), 'lead_assignee_id')
                    ->selectSub((clone $relatedLead)->select('lead.id'), 'lead_id')
                    ->selectSub((clone $relatedLead)->join('memberships as holder', 'holder.id', '=', 'lead.assignee_id')->join('users as holder_account', 'holder_account.id', '=', 'holder.user_id')
                        ->select('holder_account.name'), 'holder_name')
                    ->selectSub((clone $relatedLead)->select('lead.intake->whatsapp'), 'lead_whatsapp');
            } else {
                $query->leftJoin('leads as p_lead', fn ($join) => $join->on('p_lead.id', '=', 'projects.lead_id')->on('p_lead.tenant_id', '=', 'projects.tenant_id'))
                    ->addSelect(['projects.address', 'projects.project_type', 'projects.property_type'])
                    ->selectRaw('COALESCE(p_lead.url_reference, p_lead.public_id) as lead_ref');
                if (Gate::allows('viewAny', BoqCategory::class)) {
                    // A BOQ Maker gets the BOQ link only on the projects of the leads given to them.
                    $leadScope = app(BoqLeadScope::class);
                    $query->join('boq_quotations as quote', fn ($join) => $join->on('quote.id', '=', 'projects.quotation_id')->on('quote.tenant_id', '=', 'projects.tenant_id'))
                        ->leftJoin('boq_templates as boq', fn ($join) => $leadScope->limit($join->on('boq.id', '=', 'quote.template_id')->on('boq.tenant_id', '=', 'quote.tenant_id'), 'boq.lead_id'))
                        ->addSelect(['quote.number as quotation_number', 'boq.public_id as boq', 'boq.url_reference as boq_url_reference'])
                        ->selectRaw("JSON_LENGTH(quote.snapshot, '$.lines') as item_count")
                        ->selectSub(DB::table('boq_template_groups as room')->whereColumn('room.tenant_id', 'boq.tenant_id')
                            ->whereColumn('room.template_id', 'boq.id')->where('room.type', 'room')->selectRaw('COUNT(*)'), 'room_count');
                }
            }
        }
        if ($clients || $request->expectsJson()) {
            $rows = $query->paginate(PerPage::resolve(25, $request))->withQueryString();
        } else {
            // The Projects page lists clients first, each with all of its projects (newest work on top).
            $clientColumns = ['client.id', 'client.public_id', 'client.url_reference', 'client.name', 'client.phone', 'client.email', 'client.city'];
            $rows = $directory->projects($filter)->toBase()->reorder()
                ->select($clientColumns)->selectRaw('COUNT(*) as project_count, MAX(projects.id) as latest_project')
                ->groupBy($clientColumns)->orderByDesc('latest_project')
                ->paginate(PerPage::resolve(25, $request))->withQueryString();
            $projects = $query->addSelect('projects.client_id')->whereIn('projects.client_id', $rows->pluck('id'))->limit(500)->get()->groupBy('client_id');
            foreach ($rows as $client) {
                $client->projects = $projects->get($client->id, collect());
            }
        }

        if ($request->expectsJson()) {
            return response()->json(['data' => $rows]);
        }

        $profile = $clients && isset($filter['client_detail']) ? FriendlyUrl::where($directory->clientQuery(), $filter['client_detail'])->firstOrFail() : null;
        $linkedProjects = $profile ? $directory->projectQuery()->where('client_id', $profile->getKey())->latest('id')->limit(15)->get(['public_id', 'url_reference', 'name', 'status']) : collect();
        // Documents are part of BOQ work: whoever cannot read BOQs gets the client and its projects only.
        $profileDocuments = $profile && Gate::allows(Permission::ViewBoq->value) ? app(ClientDocuments::class)->readable()->where('client_id', $profile->getKey())->latest('id')
            ->paginate(PerPage::resolve(10, $request, 'profile_files_per_page'), ['public_id', 'label', 'category', 'remarks', 'state', 'scanned_at', 'archived_at', 'mime', 'created_at'], 'profile_files')->withQueryString() : null;

        return view('workspace.projects.index', ['panel' => Panel::Workspace, 'account' => $request->user(), 'kind' => $kind, 'rows' => $rows, 'stats' => $stats, 'list' => $clients ? $this->clientFilters($directory, $chosen, $stats) : $this->projectFilters($directory, $chosen),
            'leadAccess' => LeadAccess::of($request->attributes->get('membership')),
            'callLeads' => $clients ? app(TeamClients::class)->among($request->attributes->get('membership'), $rows->pluck('lead_id')->filter()->map(intval(...))->values()->all()) : [],
            'profile' => $profile, 'linkedProjects' => $linkedProjects, 'profileDocuments' => $profileDocuments]);
    }

    /** @param  array<string, mixed>  $chosen  @param  array<string, mixed>  $stats */
    private function clientFilters(ClientProjects $directory, array $chosen, array $stats): ListFilters
    {
        $views = ['' => ['All clients', $stats['clients']]];
        foreach (ClientProjects::VIEWS as $key => $label) {
            $views[$key] = [$label, $stats['views'][$key]];
        }

        return new ListFilters('workspace.clients.index', $chosen, $views, [
            'Client' => ['user', ['owner' => ['Lead owner', $directory->handlers()], 'city' => ['City', $directory::valuesOf($directory->clientQuery(), 'clients.city')], 'status' => ['Status', ['active' => 'Active']]]],
            'Client since (IST)' => ['calendar', ['from' => ['From', 'date'], 'to' => ['To', 'date']]],
        ]);
    }

    /** @param  array<string, mixed>  $chosen */
    private function projectFilters(ClientProjects $directory, array $chosen): ListFilters
    {
        $clients = [];
        // A studio with very many clients gets the newest ones, and always the one chosen.
        foreach ($directory->clientQuery()->toBase()->latest('id')->limit(300)->get(['public_id', 'url_reference', 'name']) as $client) {
            $clients[FriendlyUrl::ref($client->url_reference, $client->public_id, $client->name)] = $client->name;
        }
        if (isset($chosen['client'])) {
            $client = FriendlyUrl::where($directory->clientQuery(), $chosen['client'])->toBase()->firstOrFail(['public_id', 'url_reference', 'name']);
            $chosen['client'] = FriendlyUrl::ref($client->url_reference, $client->public_id, $client->name);
            $clients[$chosen['client']] = $client->name;
        }
        natcasesort($clients);

        return new ListFilters('workspace.projects.index', $chosen, [
            '' => ['All projects', $directory->projectQuery()->count()],
            'new' => [ClientProjects::VIEWS['new'], $directory->projects(['view' => 'new'])->count()],
        ], [
            'Client & people' => ['user', ['client' => ['Client', $clients], 'owner' => ['Lead owner', $directory->handlers()]]],
            'Project' => ['folder', ['project_type' => ['Project type', $directory::valuesOf($directory->projectQuery(), 'projects.project_type')],
                'property_type' => ['Property type', $directory::valuesOf($directory->projectQuery(), 'projects.property_type')], 'city' => ['City', $directory::valuesOf($directory->projectQuery(), 'projects.city')]]],
            'Confirmed on (IST)' => ['calendar', ['from' => ['From', 'date'], 'to' => ['To', 'date']]],
        ]);
    }

    public function edit(Request $request, string $record, string $kind, ClientProjects $directory): View|JsonResponse
    {
        $request->merge(['edit' => '1']);

        return $this->show($request, $record, $kind, $directory);
    }

    /**
     * Start a new enquiry for an existing client. Each job is its own lead, with its own BOQ
     * and quotation, and becomes another project under the same client when it is converted.
     */
    public function storeEnquiry(Request $request, string $record, LeadDirectory $leads): RedirectResponse|JsonResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        $data = $request->validate(['request_key' => ['required', 'uuid'], 'tenant_id' => ['prohibited']]);
        $client = FriendlyUrl::where(Client::query(), $record)->firstOrFail();
        $tenantId = (int) $request->attributes->get('membership')->tenant_id;
        $memberId = (int) ($request->attributes->get('membership')->membership_id ?? 0);
        $clientLeads = fn () => DB::table('leads')->where('leads.tenant_id', $tenantId)
            ->where(fn ($linked) => $linked->where('leads.client_id', $client->getKey())
                ->orWhereExists(fn ($converted) => $converted->selectRaw('1')->from('lead_conversions as conversion')
                    ->whereColumn('conversion.tenant_id', 'leads.tenant_id')->whereColumn('conversion.lead_id', 'leads.id')
                    ->where('conversion.client_id', $client->getKey())));
        abort_unless(
            Gate::allows(Permission::ViewAllLeads->value) || $clientLeads()->where('leads.assignee_id', $memberId)->exists(),
            403,
            'You can start a new enquiry only for your own clients.'
        );

        $open = $clientLeads()->whereNull('leads.archived_at')
            ->whereNotExists(fn ($converted) => $converted->selectRaw('1')->from('lead_conversions as done')
                ->whereColumn('done.tenant_id', 'leads.tenant_id')->whereColumn('done.lead_id', 'leads.id'))
            ->orderByDesc('leads.id')->first(['leads.public_id', 'leads.url_reference']);
        $created = $open === null;
        if ($created) {
            $details = array_filter([
                'name' => (string) $client->getAttribute('name'),
                'email' => is_string($client->getAttribute('email')) ? strtolower($client->getAttribute('email')) : null,
                'phone' => $client->getAttribute('phone'),
                'source' => LeadSource::Manual->value,
            ], fn ($value): bool => $value !== null && $value !== '');
            $open = $leads->record($details, 'client-enquiry:'.strtolower($data['request_key']), $request->user()->id, clientId: (int) $client->getKey());
        }
        if ($request->expectsJson()) {
            return response()->json(['data' => ['id' => $open->public_id, 'created' => $created]], $created ? 201 : 200);
        }

        return redirect()->route('workspace.leads.show', $open->url_reference ?? $open->public_id)
            ->with('status', $created ? 'New enquiry started for '.$client->getAttribute('name').'.' : 'This client already has an open enquiry.');
    }

    public function show(Request $request, string $record, string $kind, ClientProjects $directory): View|JsonResponse
    {
        Gate::authorize(Permission::ReadWorkspace->value);
        abort_unless(ClientScope::canRead(), 403, 'You do not have permission to view clients and projects.');
        $entry = FriendlyUrl::where($kind === 'clients' ? $directory->clientQuery() : $directory->projectQuery(), $record)->firstOrFail();
        $projects = $kind === 'clients' ? $directory->projectQuery()->where('client_id', $entry->getKey())->latest('id')->paginate(PerPage::resolve(25, $request), ['public_id', 'url_reference', 'name', 'status']) : null;
        $conversion = $kind === 'projects' ? LeadConversion::query()->where('project_id', $entry->getKey())->firstOrFail(['public_id']) : null;
        $client = $kind === 'projects' ? Client::query()->whereKey($entry->getAttribute('client_id'))->firstOrFail(['public_id', 'url_reference', 'name', 'email', 'phone']) : null;
        $safe = $entry->only(['public_id', 'name', 'email', 'phone', 'address', 'city', 'revision', 'project_type', 'property_type', 'status']);

        if ($request->expectsJson()) {
            return response()->json(['data' => $safe, 'projects' => $projects, 'conversion' => $conversion, 'client' => $client?->only(['public_id', 'name'])]);
        }

        $filters = $request->validate(['edit' => ['nullable', 'in:1'], 'files_page' => ['nullable', 'integer', 'between:1,10000']]);
        $attachment = $kind === 'projects' ? $entry : $directory->projectQuery()->where('client_id', $entry->getKey())->latest('id')->first(['tenant_id', 'lead_id']);
        $leadId = $attachment?->getAttribute('lead_id');
        $membershipId = (int) ($request->attributes->get('membership')->membership_id ?? 0);
        $canOpenEmbeddedLead = $leadId !== null
            && Gate::allows(Permission::EditLeads->value)
            && (Gate::allows(Permission::ViewAllLeads->value)
                || ($membershipId > 0
                    && (int) DB::table('leads')
                        ->where('tenant_id', $attachment->getAttribute('tenant_id'))
                        ->where('id', $leadId)
                        ->value('assignee_id') === $membershipId));
        if ($canOpenEmbeddedLead) {
            $tabName = $kind === 'clients' ? 'client' : 'project';

            return app(LeadController::class)->showForRecord(
                $request,
                (int) $leadId,
                $tabName,
                isset($filters['edit']) ? $tabName : null
            );
        }

        // Documents are part of BOQ work: whoever cannot read BOQs gets the client and its projects only.
        $documents = ! Gate::allows(Permission::ViewBoq->value) ? null : app(ClientDocuments::class)->readable()->where('client_id', ($client ?? $entry)->getKey())
            ->when($kind === 'projects', fn ($rows) => $rows->where('project_id', $entry->getKey()))
            ->latest('id')->paginate(PerPage::resolve(15, $request, 'files_page_per_page'), ['public_id', 'label', 'category', 'remarks', 'state', 'scanned_at', 'archived_at', 'mime', 'created_at'], 'files_page')->withQueryString();
        $relatedLead = null;
        $scope = $kind === 'projects' && $leadId !== null && Gate::allows('viewAny', BoqCategory::class)
            ? app(BoqWorkspace::class)->activeScope((int) $leadId) : null;

        return view('workspace.projects.show', ['panel' => Panel::Workspace, 'account' => $request->user(), 'kind' => $kind, 'entry' => $entry, 'projects' => $projects, 'conversion' => $conversion, 'client' => $client,
            'documents' => $documents, 'relatedLead' => $relatedLead, 'scope' => $scope, 'openEdit' => isset($filters['edit']),
            'workspaceTypes' => app(WorkspaceSettings::class)->read()['values']]);
    }

    public function update(Request $request, string $record, string $kind, ClientProjects $directory): RedirectResponse|JsonResponse
    {
        Gate::authorize(Permission::FinalizeQuotation->value);
        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'revision' => ['required', 'integer', 'min:1'],
            'email' => ['nullable', 'email:rfc', 'max:254'], 'phone' => ['nullable', 'string', 'regex:/\A\+?[0-9 ()-]{7,24}\z/'],
            'address' => ['nullable', 'string', 'max:320'], 'city' => ['nullable', 'string', 'max:80'], 'project_type' => ['nullable', 'string', 'max:80'], 'property_type' => ['nullable', 'string', 'max:80'],
            'return_lead' => ['nullable', 'string', 'max:80', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'], 'edit_kind' => ['nullable', 'in:client,project'],
            'tenant_id' => ['prohibited'], 'client_id' => ['prohibited'], 'quotation_id' => ['prohibited'], 'status' => ['prohibited']]);
        $returnLead = $data['return_lead'] ?? null;
        unset($data['return_lead'], $data['edit_kind']);
        $directory->update($request->user(), $kind, $record, $data);

        if ($request->expectsJson()) {
            return response()->json(['saved' => true]);
        }
        if (filled($returnLead) && Gate::allows(Permission::EditLeads->value)) {
            return redirect()->route('workspace.leads.show', [
                'lead' => $returnLead,
                'tab' => $kind === 'clients' ? 'client' : 'project',
            ])->with('status', 'Details saved.');
        }

        return redirect()->route('workspace.'.$kind.'.show', $record)->with('status', 'Details saved.');
    }

    public function choices(Request $request, ClientProjects $directory): View
    {
        Gate::authorize(Permission::ReadWorkspace->value);
        abort_unless(ClientScope::canRead(), 403, 'You do not have permission to view clients and projects.');
        $client = $request->attributes->get('active_client');
        $clients = $directory->clientQuery()->orderBy('name')->limit(100)->get(['id', 'public_id', 'name']);
        $projects = $clients->isEmpty() ? collect()
            : $directory->projectQuery()->whereIn('client_id', $clients->pluck('id'))->latest('id')->limit(300)->get(['client_id', 'public_id', 'name']);

        $canViewBoq = Gate::allows('viewAny', BoqCategory::class);
        $boqQuoteCountSub = DB::table('boq_quotations as bq')
            ->whereColumn('bq.tenant_id', 'boq_templates.tenant_id')
            ->whereColumn('bq.lead_id', 'boq_templates.lead_id')
            ->selectRaw('COUNT(*)');
        $boqScopes = $canViewBoq
            ? app(BoqWorkspace::class)->scopes()
                ->leftJoin('leads as scope_lead', fn ($j) => $j->on('scope_lead.id', '=', 'boq_templates.lead_id')->on('scope_lead.tenant_id', '=', 'boq_templates.tenant_id'))
                ->where('boq_templates.status', 'active')
                ->whereNotNull('scope_lead.boq_transferred_at')
                ->whereNull('scope_lead.archived_at')
                ->orderByDesc('boq_templates.id')
                ->limit(25)
                ->select([
                    'boq_templates.public_id',
                    'boq_templates.url_reference',
                    'boq_templates.name',
                    'boq_templates.revision',
                    'scope_lead.name as lead_name',
                    'scope_lead.public_id as lead_public_id',
                    'scope_lead.url_reference as lead_url_reference',
                ])
                ->selectSub($boqQuoteCountSub, 'quote_count')
                ->get()
            : collect();

        return view('workspace.projects.context-choices', [
            'activeClient' => $client,
            'activeProject' => $request->attributes->get('active_project'),
            'contextClients' => $clients,
            'contextProjects' => $projects,
            'clientById' => $clients->keyBy('id'),
            'boqScopes' => $boqScopes,
            'canViewBoq' => $canViewBoq,
        ]);
    }

    public function select(Request $request, ClientProjects $directory): RedirectResponse
    {
        Gate::authorize(Permission::ReadWorkspace->value);
        abort_unless(ClientScope::canRead(), 403, 'You do not have permission to view clients and projects.');
        $data = $request->validate([
            'client' => ['nullable', 'ulid'],
            'project' => ['nullable', 'ulid'],
            'from_drawer' => ['nullable', 'boolean'],
            'tenant_id' => ['prohibited'],
        ]);
        $client = empty($data['client']) ? null : $directory->clientQuery()->where('public_id', $data['client'])->firstOrFail(['id']);
        $project = empty($data['project']) ? null : $directory->projectQuery()->where('public_id', $data['project'])->where('client_id', $client?->getKey())->firstOrFail(['id']);
        $request->session()->forget(['client_id', 'selected_client', 'project_id', 'selected_project']);
        if ($client !== null) {
            $request->session()->put('client_id', $client->getKey());
        }
        if ($project !== null) {
            $request->session()->put('project_id', $project->getKey());
        }
        if (! empty($data['from_drawer'])) {
            $referer = (string) $request->headers->get('referer', '');
            $scheme = strtolower((string) parse_url($referer, PHP_URL_SCHEME));
            $host = parse_url($referer, PHP_URL_HOST);
            $path = (string) parse_url($referer, PHP_URL_PATH);
            $query = parse_url($referer, PHP_URL_QUERY);
            if (
                in_array($scheme, ['http', 'https'], true)
                && is_string($host)
                && strcasecmp($host, $request->getHost()) === 0
                && str_starts_with($path, '/')
                && ! str_starts_with($path, '//')
            ) {
                $safeTarget = $path.(is_string($query) && $query !== '' ? '?'.$query : '');

                return redirect()->to($safeTarget)->with('status', 'Active client and project updated.');
            }
        }

        return redirect()->route('workspace.projects.index');
    }
}
