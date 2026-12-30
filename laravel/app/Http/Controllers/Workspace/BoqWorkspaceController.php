<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Boq\BoqAccess;
use App\Domain\Boq\BoqConflict;
use App\Domain\Boq\BoqDesk;
use App\Domain\Boq\BoqItemForm;
use App\Domain\Boq\BoqLeadBrief;
use App\Domain\Boq\BoqLeadScope;
use App\Domain\Boq\BoqLineEditor;
use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\BoqTemplateService;
use App\Domain\Boq\BoqWorkspace;
use App\Domain\Boq\CostingEngine;
use App\Domain\Boq\DeskList;
use App\Domain\Boq\MeasurementRefused;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Boq\Models\BoqSubcategory;
use App\Domain\Boq\QuotationRemarks;
use App\Domain\Crm\BoqRequests;
use App\Domain\Crm\LeadAccess;
use App\Domain\Crm\LeadPage;
use App\Domain\Crm\LeadVisitReport;
use App\Domain\Crm\Models\Project;
use App\Domain\Crm\ReturningClients;
use App\Domain\Crm\SiteVisitWorkflow;
use App\Domain\Crm\TeamCalls;
use App\Domain\Crm\TeamClients;
use App\Domain\Identity\Panel;
use App\Domain\WhatsApp\ChatAccess;
use App\Http\Controllers\Controller;
use App\Http\Requests\Workspace\BoqWorkspaceRequest;
use App\Support\BoqReferenceImage;
use App\Support\FriendlyUrl;
use App\Support\ListFilters;
use App\Support\PerPage;
use App\Support\SpreadsheetText;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BoqWorkspaceController extends Controller
{
    public function __construct(private BoqWorkspace $workspace) {}

    public function builder(): RedirectResponse
    {
        Gate::authorize('viewAny', BoqCategory::class);

        return redirect()->route('workspace.boq.index');
    }

    public function openLead(Request $request): RedirectResponse
    {
        Gate::authorize('viewAny', BoqCategory::class);
        $data = $request->validate([
            'lead' => ['required', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
            'name' => ['nullable', 'string', 'max:140'],
            'tenant_id' => ['prohibited'],
        ]);
        $tenantId = $request->attributes->get('membership')->tenant_id;
        $leadRow = FriendlyUrl::where(DB::table('leads')->where('tenant_id', $tenantId), $data['lead'])
            ->first(['id', 'public_id', 'name', 'assignee_id', 'boq_transferred_at']) ?? abort(404);
        // BOQ work is open on a lead once BOQ is turned on for it (or it already has a BOQ);
        // a BOQ Maker opens only the leads given to them.
        abort_unless($this->workspace->coversLead($leadRow), 404);

        $existing = $this->workspace->activeScope((int) $leadRow->id);
        if (! $request->headers->has('X-Panel-Prefetch')) {
            $request->session()->put('selected_lead_id', (int) $leadRow->id);
        }
        if ($existing !== null) {
            return redirect()->route('workspace.boq.show', FriendlyUrl::ref($existing->url_reference ?? null, $existing->public_id, $leadRow->name, $existing->name));
        }

        Gate::authorize('create', BoqCategory::class);
        $title = trim((string) ($data['name'] ?? ''));
        if ($title === '') {
            $title = mb_substr($leadRow->name.' BOQ', 0, 140);
        }
        [$doc, $wasCreated] = DB::transaction(function () use ($request, $leadRow, $title): array {
            app(BoqAccess::class)->lock();
            $lockedExisting = $this->workspace->activeScope((int) $leadRow->id);
            if ($lockedExisting !== null) {
                return [$lockedExisting, false];
            }
            $created = $this->workspace->create($request->user(), $leadRow->public_id, [
                'name' => $title,
                'request_key' => (string) Str::uuid(),
            ]);

            return [$this->workspace->scope($created['document']), true];
        }, 3);

        $redirect = redirect()->route('workspace.boq.show', FriendlyUrl::ref($doc->url_reference ?? null, $doc->public_id, $leadRow->name, $doc->name));

        return $wasCreated
            ? $redirect->with('status', 'Lead BOQ draft created. Add a room or apply a template.')
            : $redirect;
    }

    public function index(Request $request, BoqDesk $desk, DeskList $list): View|JsonResponse
    {
        Gate::authorize('viewAny', BoqCategory::class);
        $request->validate(['page' => ['nullable', 'integer', 'between:1,10000']]);
        if ($request->expectsJson() || $request->routeIs('workspace.api.*')) {
            $scopes = $this->workspace->scopes()->orderByDesc('id')->paginate(25, ['public_id', 'name', 'revision', 'status']);

            return response()->json(['scopes' => $scopes]);
        }

        $filters = $request->validate(['search' => ['nullable', 'string', 'max:120'], 'show' => ['nullable', Rule::in(array_keys(BoqDesk::VIEWS))]] + array_diff_key(DeskList::rules(), ['opened' => 1]));
        $member = $request->attributes->get('membership');
        $runsDesk = BoqDesk::runs($member);
        $makerOnly = BoqLeadScope::appliesTo($member);
        // Leads without a maker are the business of whoever runs the desk.
        if (! $runsDesk && ($filters['show'] ?? null) === 'waiting') {
            unset($filters['show']);
        }
        // A BOQ Maker sees only the leads given to them.
        if ($makerOnly) {
            unset($filters['maker']);
        }
        $show = $filters['show'] ?? null;
        $all = $this->workspace->transferredLeads()->count();
        $board = $desk->board($this->workspace->transferredLeads());
        $counts = BoqDesk::tally($board, $all);
        $leads = $list->lines($this->workspace->transferredLeads())
            ->when($show !== null, fn (Builder $query) => BoqDesk::inView($query, $board, $show));
        $leads = ListFilters::between($list->narrow($leads, $filters, trim($filters['search'] ?? '')), 'leads.boq_transferred_at', $filters)
            ->latest('leads.boq_transferred_at')->orderByDesc('leads.id')
            ->paginate(PerPage::resolve(25, $request))->withQueryString();
        $list->fill($leads->getCollection());
        $people = $list->people($this->workspace->transferredLeads());

        return view('workspace.boq.workspaces', [
            'panel' => Panel::Workspace,
            'account' => $request->user(),
            'leads' => $leads,
            'runsDesk' => $runsDesk,
            'show' => $show,
            'all' => $all,
            'counts' => $counts,
            'list' => new ListFilters('workspace.boq.index', $filters,
                ['' => [$runsDesk ? 'All BOQ requests' : 'All BOQ leads', $all]] + array_map(static fn (string $view): array => [BoqDesk::VIEWS[$view], $counts[$view]],
                    array_diff_key(array_combine(array_keys(BoqDesk::VIEWS), array_keys(BoqDesk::VIEWS)), $runsDesk ? [] : ['waiting' => 1])),
                ['Stage & people' => ['layers', ($makerOnly ? [] : ['maker' => ['BOQ Maker', $people['maker']]]) + ['owner' => ['Lead owner', $people['owner']],
                    'via' => ['Client confirmed', BoqRequests::VIA_LABELS + [DeskList::DIRECT => 'Added to the list directly']]]],
                    'Requested on (IST)' => ['calendar', ['from' => ['From', 'date'], 'to' => ['To', 'date']]]], 'show'),
            'leadAccess' => LeadAccess::of($member),
            'chatLeads' => app(ChatAccess::class)->among($member, $leads->pluck('assignee_id', 'id')->all()),
            'callLeads' => app(TeamClients::class)->among($member, $leads->pluck('id')->all()),
            // Who a BOQ can be given to: only for whoever runs the desk.
            'makers' => $runsDesk ? $desk->makers() : collect(),
        ]);
    }

    /**
     * A lead's page in the BOQ module: its BOQs, and in further sections what the lead's handler and the
     * site visitor gathered, so the BOQ is built on what the client agreed. Open once BOQ is turned on.
     */
    public function lead(Request $request, string $lead, BoqRequests $requests, BoqDesk $desk, BoqLeadBrief $brief, string $section = 'boqs'): View
    {
        Gate::authorize('viewAny', BoqCategory::class);
        $filters = $request->validate([
            'boq_page' => ['nullable', 'integer', 'between:1,10000'],
            'versions_page' => ['nullable', 'integer', 'between:1,10000'],
            'remarks_page' => ['nullable', 'integer', 'between:1,10000'],
            'visit' => ['nullable', 'ulid'],
        ]);
        $member = $request->attributes->get('membership');
        $record = FriendlyUrl::where(DB::table('leads')->where('tenant_id', $member->tenant_id), $lead)
            ->firstOrFail(['id', 'public_id', 'url_reference', 'name', 'phone', 'archived_at', 'boq_transferred_at', 'assignee_id', 'client_id']);
        abort_unless($this->workspace->coversLead($record), 404);

        $canOpenLead = LeadPage::mayOpen($record, $member);
        $canCreate = $record->boq_transferred_at !== null && $record->archived_at === null
            && ! DB::table('lead_conversions')->where('tenant_id', $member->tenant_id)->where('lead_id', $record->id)->exists()
            && Gate::allows('create', BoqCategory::class)
            // One lead has one working BOQ; further changes are saved as versions of it.
            && $this->workspace->activeScope((int) $record->id) === null;
        $counts = $brief->counts($record);

        return view('workspace.boq.lead', [
            'panel' => Panel::Workspace,
            'account' => $request->user(),
            'lead' => $record,
            'section' => $section,
            'canCreate' => $canCreate,
            'canOpenLead' => $canOpenLead,
            'canChat' => app(ChatAccess::class)->among($member, [(int) $record->id => $record->assignee_id]) !== [],
            'canLogCall' => ! $canOpenLead && app(TeamClients::class)->among($member, [(int) $record->id]) !== [],
            'sections' => [
                'boqs' => ['BOQs', 'layers', null],
                'hand-over' => ['Hand-over', 'check', null],
                'requirements' => ['Requirements', 'file', $counts['questionnaires']],
                'remarks' => ['Sales remarks', 'message', $counts['remarks']],
                'site-report' => ['Site report', 'location', null],
            ],
            'returningClient' => app(ReturningClients::class)->forLead($record),
        ] + match ($section) {
            'hand-over' => ['boqRequest' => $requests->openFor($record)],
            'requirements' => ['requirements' => $brief->requirements($record), 'questionnaires' => $brief->questionnaires($record)],
            'remarks' => ['remarks' => $brief->remarks($record), 'teamCalls' => app(TeamCalls::class)->recent($record, TeamCalls::BOQ, 30)],
            'site-report' => [
                'visitReport' => app(LeadVisitReport::class)->forLead($record, $filters['visit'] ?? null),
                'canAccessSiteVisits' => app(SiteVisitWorkflow::class)->canAccessSiteVisits($member),
            ],
            default => $this->leadBoqs($record, $desk, $member),
        });
    }

    /**
     * The BOQs of a lead, its saved versions, who builds them and what the client asked to change.
     *
     * @return array<string, mixed>
     */
    private function leadBoqs(object $record, BoqDesk $desk, object $member): array
    {
        $leadScopes = $this->workspace->scopes()->where('lead_id', $record->id);
        $runsDesk = BoqDesk::runs($member) && $record->boq_transferred_at !== null && $record->archived_at === null;

        return [
            'scopes' => (clone $leadScopes)->latest('id')->paginate(15, ['public_id', 'url_reference', 'name', 'status', 'revision', 'updated_at'], 'boq_page')->withQueryString(),
            'versions' => DB::table('boq_workspace_versions as version')
                ->joinSub($leadScopes->select(['id', 'tenant_id', 'public_id', 'url_reference', 'name']), 'scope', function ($join): void {
                    $join->on('scope.id', '=', 'version.template_id')->on('scope.tenant_id', '=', 'version.tenant_id');
                })
                ->latest('version.id')->paginate(20, [
                    'version.public_id as version_ref', 'version.scope_revision', 'version.created_at',
                    'scope.public_id as scope_ref', 'scope.url_reference as scope_url_reference', 'scope.name as scope_name',
                ], 'versions_page')->withQueryString(),
            // Who builds this BOQ, and for whoever runs the desk the members it can be given to.
            'maker' => $desk->makerOf((int) $record->id),
            'runsDesk' => $runsDesk,
            'makers' => $runsDesk ? $desk->makers() : collect(),
            // The changes the client asked for on the private link, on any version: the next version answers them.
            'clientRemarks' => app(QuotationRemarks::class)->ofLead((int) $record->id),
        ];
    }

    /** The old addresses of a lead's BOQ page, from when it sat under Leads. */
    public function leadMoved(Request $request, string $lead, ?string $section = null): RedirectResponse
    {
        return redirect()->route('workspace.boq.lead', array_filter([$lead, $section]) + $request->query(), 301);
    }

    public function storeQueued(Request $request, string $lead): JsonResponse|RedirectResponse
    {
        Gate::authorize('create', BoqCategory::class);

        return DB::transaction(function () use ($request, $lead): JsonResponse|RedirectResponse {
            $tenant = app(BoqAccess::class)->lock();
            $record = FriendlyUrl::where($this->workspace->transferredLeads(), $lead, 'leads')
                ->lockForUpdate()->firstOrFail(['leads.id', 'leads.public_id']);
            abort_if(DB::table('lead_conversions')->where('tenant_id', $tenant->id)->where('lead_id', $record->id)->exists(),
                409, 'This enquiry has already been converted.');

            return $this->store($request, $record->public_id);
        }, 3);
    }

    public function store(Request $request, string $lead): JsonResponse|RedirectResponse
    {
        Gate::authorize('create', BoqCategory::class);
        $data = $request->validate(['name' => ['required', 'string', 'max:140'], 'request_key' => ['required', 'uuid'], 'tenant_id' => ['prohibited']]);
        $created = $this->workspace->create($request->user(), $lead, $data);
        if ($request->expectsJson()) {
            return response()->json($created, 201);
        }

        $doc = $this->workspace->scope($created['document']);
        $leadName = DB::table('leads')->where('tenant_id', $doc->tenant_id)->where('id', $doc->lead_id)->value('name');

        return redirect()->route('workspace.boq.show', FriendlyUrl::ref($doc->url_reference ?? null, $doc->public_id, is_string($leadName) ? $leadName : null, $doc->name))
            ->with('status', 'Lead BOQ draft created. Add a room or apply a template.');
    }

    public function showTrades(Request $request, string $scope): View|JsonResponse
    {
        $request->merge(['headings' => 'trades']);

        return $this->show($request, $scope);
    }

    public function showVersion(Request $request, string $scope, string $version): View|JsonResponse
    {
        $request->merge(['version' => $version]);

        return $this->show($request, $scope);
    }

    public function showEditItem(Request $request, string $scope, string $line): View|JsonResponse
    {
        $request->merge(['edit_item' => $line]);

        return $this->show($request, $scope);
    }

    public function showCopyItem(Request $request, string $scope, string $line): View|JsonResponse
    {
        $request->merge(['copy_item' => $line]);

        return $this->show($request, $scope);
    }

    /**
     * The item form alone, for the drawer that opens over the BOQ page: a new item, or a saved line to edit
     * or duplicate. Only that line is read, so it opens as fast on a long BOQ as on a short one.
     */
    public function itemDrawer(Request $request, string $scope, BoqItemForm $form): Response
    {
        Gate::authorize('create', BoqCategory::class);
        $data = $request->validate([
            'line' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
            'copy' => ['nullable', 'boolean'],
            'group' => ['nullable', 'ulid'],
        ]);
        $document = $this->workspace->scope($scope);
        abort_if($document->status !== 'active', 409, 'This BOQ was archived, so items cannot be changed in it.');
        $line = isset($data['line']) ? $this->workspace->editorLine($document, $data['line']) : null;
        abort_if(isset($data['line']) && $line === null, 404, 'This item is no longer in the BOQ.');
        $copy = $line !== null && $request->boolean('copy');
        $lead = DB::table('leads')->where('tenant_id', $document->tenant_id)->where('id', $document->lead_id)->firstOrFail(['public_id', 'name']);

        return response()->view('workspace.boq.item-drawer', [
            'document' => $document,
            'boq' => ['scope' => $document->public_id, 'name' => $document->name, 'lead' => ['id' => $lead->public_id, 'name' => $lead->name]],
            'boqReference' => $document->url_reference,
            'projectOverview' => ['project' => Project::query()->where('lead_id', $document->lead_id)->toBase()->first(['name'])],
            'editorLine' => $line, 'copyItem' => $copy, 'selectedRoom' => null, 'filters' => ['add_item_group' => $data['group'] ?? null],
        ] + BoqItemForm::rooms($this->workspace->groupRows($document)) + $form->choices($line !== null && ! $copy))
            ->header('Cache-Control', 'private, no-store');
    }

    /** Catalogue items matching a search, as the options of the form's picker. */
    public function itemCatalogue(Request $request, string $scope, BoqItemForm $form): Response
    {
        Gate::authorize('create', BoqCategory::class);
        $this->workspace->scope($scope);
        $data = $request->validate(['search' => ['nullable', 'string', 'max:80']]);

        return response()->view('workspace.boq.builder-catalogue-options', [
            'catalogue' => $form->catalogue(trim((string) ($data['search'] ?? '')), 50),
            'categories' => BoqCategory::query()->get(['id', 'public_id', 'name']),
            'subcategories' => BoqSubcategory::query()->get(['id', 'public_id']),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $scope): View|JsonResponse
    {
        Gate::authorize('viewAny', BoqCategory::class);
        $document = $this->workspace->scope($scope);
        $versions = $this->workspace->versions($document->id)->orderByDesc('id')->limit(20);
        if ($request->expectsJson() || $request->routeIs('workspace.api.*')) {
            return response()->json(['boq' => $this->workspace->summary($document), 'versions' => $versions->get(['public_id', 'scope_revision', 'created_at'])]);
        }
        if (! $request->headers->has('X-Panel-Prefetch') && $request->session()->get('selected_lead_id') !== (int) $document->lead_id) {
            $request->session()->put('selected_lead_id', (int) $document->lead_id);
        }

        $filters = $request->validate([
            'room' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
            'search' => ['nullable', 'string', 'max:150'],
            'trade' => ['nullable', 'string', 'max:140'],
            'headings' => ['nullable', 'in:rooms,trades'],
            'version' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
            'edit_item' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
            'copy_item' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
            'revise_quote' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
            'add_item_group' => ['nullable', 'ulid'],
        ]);

        return $this->renderBuilder($request, $document, $filters);
    }

    private function renderBuilder(Request $request, object $document, array $filters): View
    {
        $versions = $this->workspace->versions($document->id)->orderByDesc('id')->limit(20);
        $saved = isset($filters['version']) ? $this->workspace->savedVersion($document, $filters['version']) : null;
        $canEdit = $saved === null && Gate::allows('create', BoqCategory::class) && $document->status === 'active';
        $history = $versions->select(['public_id', 'scope_revision', 'created_at'])
            ->selectRaw("COUNT(*) OVER () AS version_count, NULLIF(JSON_UNQUOTE(JSON_EXTRACT(snapshot, '$.revision_reason')), 'null') AS reason, JSON_LENGTH(snapshot, '$.lines') AS item_count, JSON_EXTRACT(snapshot, '$.totals.grand_total_minor') AS total")
            ->get();
        $quotations = app(BoqQuotations::class)->query()->where('template_id', $document->id)
            ->orderByDesc('id')->limit(25)
            ->get(['public_id', 'number', 'edition', 'status', 'is_final', 'source_revision', 'grand_total_minor', 'created_at', 'sent_at']);
        $quote = $quotations->first(fn ($q) => (int) $q->source_revision === (int) $document->revision && $q->status !== 'superseded')
            ?? $quotations->first(fn ($q) => (int) $q->source_revision === (int) $document->revision);
        $templates = $canEdit ? app(BoqTemplateService::class)->documents()
            ->where('kind', 'template')->where('status', 'active')->where('publication_status', 'published')->orderBy('name')->limit(100)->get() : collect();

        $boq = $this->workspace->summary($document, editor: true);
        $leadDetails = $boq['lead_context'];
        $intake = json_decode($leadDetails['intake'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $project = Project::query()->where('lead_id', $document->lead_id)->toBase()->first(['public_id', 'url_reference', 'name', 'city', 'project_type', 'property_type']);
        $projectOverview = [
            'project' => $project,
            'lead_url' => LeadPage::url((object) ($leadDetails + ['public_id' => $boq['lead']['id'], 'name' => $boq['lead']['name']]), $request->attributes->get('membership')),
            'type' => $project->project_type ?? $intake['property_type'] ?? $intake['service'] ?? null,
            'scope' => $intake['service'] ?? $project->name ?? $boq['name'],
            'city' => $project->city ?? $intake['city'] ?? null,
            'area' => $intake['property_area'] ?? null,
            'valid_until' => $document->quote_valid_until,
        ];
        $copySource = $filters['copy_item'] ?? $request->session()->getOldInput('copy_source');
        $targetLineParam = $filters['edit_item'] ?? $copySource ?? $request->session()->getOldInput('line');
        $targetLineShort = is_string($targetLineParam) ? FriendlyUrl::extractShortId($targetLineParam) : null;
        $editorLine = $canEdit && is_string($targetLineParam) && $targetLineParam !== ''
            ? collect($boq['lines'])->first(fn (array $l) => $l['line'] === $targetLineParam || ($targetLineShort !== null && strtolower(substr($l['line'], -12)) === $targetLineShort))
            : null;
        $choices = $canEdit ? app(BoqItemForm::class)->choices($editorLine !== null && blank($copySource))
            : ['categories' => collect(), 'subcategories' => collect(), 'units' => collect(), 'catalogue' => collect(), 'catalogueSearch' => false, 'workspaceDefaults' => []];

        return view('workspace.boq.builder', ['panel' => Panel::Workspace, 'account' => $request->user(), 'document' => $document,
            'boq' => $boq, 'boqReference' => $document->url_reference, 'versions' => $history, 'editorLine' => $editorLine, 'copyItem' => filled($copySource),
            'canEdit' => $canEdit, 'filters' => $filters, 'saved' => $saved, 'quotation' => $quote?->public_id,
            'quotationStatus' => $quote?->status, 'quotations' => $quotations, 'templates' => $templates, 'projectOverview' => $projectOverview,
            'versionCount' => (int) ($history->first()->version_count ?? 0)] + $choices);
    }

    public function previewItem(BoqWorkspaceRequest $request, string $scope, BoqLineEditor $editor, CostingEngine $engine): JsonResponse
    {
        // The price of this item does not depend on the other items, so an older revision is fine here.
        $document = $this->workspace->scope($scope);
        if ($document->status !== 'active') {
            throw new BoqConflict('This BOQ was archived, so items cannot be saved in it.', 'archived');
        }
        $validated = $request->validated();
        unset($validated['reference_image']);
        try {
            $result = $editor->preview($document, $validated, $engine);
        } catch (\DomainException $error) {
            throw ValidationException::withMessages([$error instanceof MeasurementRefused ? 'measurement.'.$error->field : 'measurement' => $error->getMessage()]);
        }

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    public function mutate(BoqWorkspaceRequest $request, string $scope, string $operation): JsonResponse|RedirectResponse|Response
    {
        $validated = $request->validated();
        unset($validated['reference_image']);
        if ($operation === 'item' && $request->hasFile('reference_image')) {
            $file = $request->file('reference_image');
            if ($file !== null) {
                $validated['reference_image_data'] = BoqReferenceImage::toDataUri($file);
            }
        }
        try {
            $result = $this->workspace->mutate($request->user(), $scope, $operation, $validated);
        } catch (\DomainException $error) {
            throw ValidationException::withMessages([$error instanceof MeasurementRefused ? 'measurement.'.$error->field : 'boq' => $error->getMessage()]);
        }

        if (! $request->expectsJson() && $operation === 'prepare-quotation') {
            $quoteRow = app(BoqQuotations::class)->find($result['quotation']);

            // Nothing has gone out yet: a draft still passes the review before the client sees it.
            $next = match (true) {
                $quoteRow->status !== 'draft' => 'is the quotation of this BOQ version.',
                app(BoqLeadScope::class)->limited() => 'is ready as a draft. Send it for review; it goes to the client after approval.',
                default => 'is ready as a draft. Approve it or send it to the client.',
            };

            return redirect()->route('workspace.quotations.show', FriendlyUrl::quote($quoteRow->public_id, $quoteRow->number))
                ->with('status', 'Quotation V'.$quoteRow->edition.' ('.$quoteRow->number.') '.$next);
        }

        if ($request->expectsJson()) {
            return response()->json($result);
        }

        $doc = $this->workspace->scope($scope);
        $leadName = DB::table('leads')->where('tenant_id', $doc->tenant_id)->where('id', $doc->lead_id)->value('name');

        $route = ['scope' => FriendlyUrl::ref($doc->url_reference ?? null, $doc->public_id, is_string($leadName) ? $leadName : null, $doc->name)];
        $filters = [];
        if ($operation === 'item' && empty($validated['line']) && $request->boolean('add_another')) {
            $filters['add_item_group'] = $validated['group'];
        }
        $status = match ($operation) {
            'snapshot' => 'Immutable BOQ version saved.',
            'item' => 'BOQ item and costing saved.',
            'price-line' => 'BOQ pricing updated.',
            'calculate-pending' => 'Pending BOQ items calculated. You can now save a BOQ version or prepare a quotation.',
            'remove-item' => 'Item removed from the working BOQ.',
            default => 'BOQ updated.',
        };

        if ($operation === 'item' && $request->header('X-Panel-Fragment') === '1') {
            $request->session()->now('status', $status);

            return response($this->renderBuilder($request, $doc, $filters))
                ->header('X-Panel-Location', route('workspace.boq.show', $route + $filters, absolute: false))
                ->header('Cache-Control', 'private, no-store');
        }

        return redirect()->route('workspace.boq.show', $route + $filters)->with('status', $status);
    }

    public function export(Request $request, string $scope): StreamedResponse
    {
        Gate::authorize('viewAny', BoqCategory::class);
        $summary = $this->workspace->summary($this->workspace->scope($scope));

        // Amounts are written in rupees with two decimals and no grouping, so a spreadsheet reads them as numbers.
        $rupees = static fn (int|string $minor): string => bcdiv((string) $minor, '100', 2);

        return response()->streamDownload(function () use ($summary, $rupees): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['Room / work', 'Item', 'Included', 'Measured quantity', 'Billed quantity', 'Unit', 'Rate (INR)', 'Amount (INR)', 'Discount (INR)', 'Tax (INR)', 'Line total (INR)'], escape: '');
            foreach ($summary['lines'] as $line) {
                $result = $line['result'];
                $start = [SpreadsheetText::safe($line['room']), SpreadsheetText::safe($line['name']), $line['included'] ? 'Yes' : 'No'];
                if ($result === null) {
                    fputcsv($output, [...$start, 'Pending', 'Pending', '', 'Pending', 'Pending', 'Pending', 'Pending', 'Pending'], escape: '');

                    continue;
                }
                // The rate the client reads on the quotation: the amount before discount and tax, per billed unit.
                $unitRate = CostingEngine::unitRate($result, (string) $result['billable_quantity']);
                $rate = $unitRate === null ? '' : $rupees($unitRate);
                fputcsv($output, [...$start, $result['measured_quantity'], $result['billable_quantity'], $result['unit_snapshot']['code'] ?? '', $rate,
                    $rupees($result['subtotal_minor']), $rupees($result['discount_minor']), $rupees($result['tax_minor']), $rupees($result['total_minor'])], escape: '');
            }
            $totals = $summary['totals'];
            fputcsv($output, ['Items total (INR)', $rupees($totals['total_minor'])], escape: '');
            if ((int) $totals['additional_charge_minor'] > 0) {
                fputcsv($output, [SpreadsheetText::safe(($summary['charge_label'] ?: 'Additional work').' (INR)'), $rupees($totals['additional_charge_minor'])], escape: '');
                fputcsv($output, ['Tax on additional work (INR)', $rupees($totals['charge_tax_minor'])], escape: '');
            }
            fputcsv($output, ['Grand total (INR)', $rupees($totals['grand_total_minor']), $summary['ready'] ? 'Complete' : 'Partial: calculations pending'], escape: '');
            fclose($output);
        }, 'boq-'.$scope.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private']);
    }
}
