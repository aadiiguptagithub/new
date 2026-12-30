<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Boq\BoqAccess;
use App\Domain\Boq\BoqDesk;
use App\Domain\Boq\BoqLeadScope;
use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\BoqWorkspace;
use App\Domain\Boq\DeskList;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Boq\QuotationBranding;
use App\Domain\Boq\QuotationDelivery;
use App\Domain\Boq\QuotationRemarks;
use App\Domain\Boq\QuotationTemplates;
use App\Domain\Crm\ConvertLead;
use App\Domain\Crm\LeadAccess;
use App\Domain\Crm\LeadPage;
use App\Domain\Crm\TeamClients;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Integrations\IntegrationPlan;
use App\Domain\WhatsApp\ChatAccess;
use App\Http\Controllers\Controller;
use App\Http\Requests\Workspace\BoqQuotationRequest;
use App\Support\FriendlyUrl;
use App\Support\ListFilters;
use App\Support\PerPage;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class BoqQuotationController extends Controller
{
    public function __construct(private BoqQuotations $quotations, private BoqWorkspace $workspace) {}

    /**
     * Leads this member may pick or open here: for a BOQ Maker the leads given to them; everything
     * for members who can view all leads; otherwise leads handed over for BOQ work and the member's own leads.
     */
    private function visibleLeads(Request $request): Builder
    {
        $membership = $request->attributes->get('membership');
        $leads = DB::table('leads')->where('leads.tenant_id', $membership->tenant_id);
        $memberId = (int) ($membership->membership_id ?? 0);
        $scope = app(BoqLeadScope::class);
        if ($scope->limited()) {
            return $scope->limitLeads($leads);
        }
        if (Gate::allows(Permission::ViewAllLeads->value)) {
            return $leads;
        }

        return $leads->where(fn (Builder $visible) => $visible
            ->where(fn (Builder $handedOver) => $handedOver->whereNotNull('leads.boq_transferred_at')->whereNull('leads.archived_at'))
            ->orWhere('leads.assignee_id', $memberId));
    }

    /**
     * The page while no lead is chosen: every lead with a BOQ or a quotation, the newest quotation first. A search without a
     * view looks through all leads this member may open.
     *
     * @param  array<string, mixed>  $filters
     */
    private function directory(Request $request, array $filters): View
    {
        $member = $request->attributes->get('membership');
        $makerOnly = BoqLeadScope::appliesTo($member);
        if ($makerOnly) {
            unset($filters['maker']);
        }
        [$desk, $list] = [app(BoqDesk::class), app(DeskList::class)];
        $costed = DB::table('boq_quotations')->where('tenant_id', $member->tenant_id)->select('lead_id')
            ->union(DB::table('boq_templates')->where('tenant_id', $member->tenant_id)->where('kind', 'scope')->where('status', 'active')->whereNotNull('lead_id')->select('lead_id'));
        $started = fn (): Builder => $this->visibleLeads($request)->joinSub($costed, 'costed', 'costed.lead_id', '=', 'leads.id');
        $unstarted = fn (): Builder => $this->visibleLeads($request)->whereNull('leads.archived_at')->leftJoinSub($costed, 'costed', 'costed.lead_id', '=', 'leads.id')->whereNull('costed.lead_id');

        $all = $started()->count();
        $board = $desk->board($started());
        $counts = BoqDesk::tally($board, $all);
        $views = ['' => ['All BOQs & quotations', $all]];
        foreach (array_diff_key(BoqDesk::VIEWS, ['waiting' => 1]) as $key => $label) {
            $views[$key] = [$label, $counts[$key]];
        }
        $views['unstarted'] = ['Leads without a BOQ', $unstarted()->count()];

        $view = $filters['view'] ?? '';
        $search = trim($filters['q'] ?? '');
        $leads = match (true) {
            $view === 'unstarted' => $unstarted(),
            isset($counts[$view]) => BoqDesk::inView($started(), $board, $view),
            $search !== '' => $this->visibleLeads($request),
            default => $started(),
        };
        $leads = $list->narrow($list->withQuotation($list->lines($leads)), $filters, $search);
        $leads = DeskList::opened(ListFilters::between($leads, 'shown.created_at', $filters), $filters['opened'] ?? null)
            ->orderByDesc('shown.id')->orderByDesc('leads.id')->paginate(PerPage::resolve(25, $request))->withQueryString();
        $list->fill($leads->getCollection());
        $people = $list->people($started());

        return view('workspace.quotations.directory', [
            'panel' => Panel::Workspace,
            'account' => $request->user(),
            'leads' => $leads,
            'makerOnly' => $makerOnly,
            'list' => new ListFilters('workspace.quotations.index', $filters, $views, [
                'Stage & people' => ['layers', ($makerOnly ? [] : ['maker' => ['BOQ Maker', $people['maker']]]) + ['owner' => ['Lead owner', $people['owner']],
                    'opened' => ['Opened by the client', ['yes' => 'Opened', 'no' => 'Sent, not opened yet']]]],
                'Quotation prepared on (IST)' => ['calendar', ['from' => ['From', 'date'], 'to' => ['To', 'date']]],
            ], searchName: 'q', always: ['lead' => 'none']),
            'leadAccess' => LeadAccess::of($member),
            'chatLeads' => app(ChatAccess::class)->among($member, $leads->pluck('assignee_id', 'id')->all()),
            'callLeads' => app(TeamClients::class)->among($member, $leads->pluck('id')->all()),
        ]);
    }

    public function index(Request $request): View|JsonResponse
    {
        Gate::authorize('viewAny', BoqCategory::class);
        $filters = $request->validate([
            'page' => ['nullable', 'integer', 'between:1,10000'],
            'status' => ['nullable', 'in:draft,send_queued,sent,accepted,rejected,superseded'],
            'lead' => ['nullable', 'string', 'regex:/\A(none|'.FriendlyUrl::PATTERN.')\z/'],
            'q' => ['nullable', 'string', 'max:80'],
            'view' => ['nullable', Rule::in([...array_diff(array_keys(BoqDesk::VIEWS), ['waiting']), 'unstarted'])],
        ] + array_diff_key(DeskList::rules(), ['via' => 1]));
        $tenantId = $request->attributes->get('membership')->tenant_id;

        if ($this->json($request)) {
            $apiQuery = $this->quotations->query()
                ->when($filters['status'] ?? null, fn ($rows, $status) => $rows->where('boq_quotations.status', $status));
            if (! empty($filters['lead']) && $filters['lead'] !== 'none') {
                $apiLead = FriendlyUrl::where($this->visibleLeads($request), $filters['lead'], 'leads')->first(['leads.id']) ?? abort(404);
                $apiQuery->where('boq_quotations.lead_id', $apiLead->id);
            }
            $quotes = $apiQuery->select([
                'boq_quotations.public_id',
                'boq_quotations.number',
                'boq_quotations.edition',
                'boq_quotations.revision',
                'boq_quotations.status',
                'boq_quotations.is_final',
                'boq_quotations.created_at',
            ])->orderByDesc('boq_quotations.id')->paginate(PerPage::resolve(25, $request))->withQueryString();

            return response()->json(['quotations' => $quotes]);
        }

        $isPrefetch = $request->headers->has('X-Panel-Prefetch');
        if (($filters['lead'] ?? null) === 'none') {
            if (! $isPrefetch && $request->session()->has('selected_lead_id')) {
                $request->session()->forget('selected_lead_id');
            }
            $lead = null;
        } elseif (! empty($filters['lead'])) {
            $lead = FriendlyUrl::where($this->visibleLeads($request), $filters['lead'], 'leads')
                ->first(['leads.id', 'leads.public_id', 'leads.url_reference', 'leads.name', 'leads.phone', 'leads.assignee_id']) ?? abort(404);
            if (! $isPrefetch && $request->session()->get('selected_lead_id') !== (int) $lead->id) {
                $request->session()->put('selected_lead_id', (int) $lead->id);
            }
        } else {
            $activeProject = $request->attributes->get('active_project');
            $candidateLeadId = $activeProject !== null ? $activeProject->lead_id : $request->session()->get('selected_lead_id');
            $lead = is_int($candidateLeadId)
                ? $this->visibleLeads($request)->where('leads.id', $candidateLeadId)->first(['leads.id', 'leads.public_id', 'leads.url_reference', 'leads.name', 'leads.phone', 'leads.assignee_id'])
                : null;
            if ($lead === null && ! $isPrefetch && $request->session()->has('selected_lead_id')) {
                $request->session()->forget('selected_lead_id');
            }
        }

        if ($lead === null) {
            return $this->directory($request, $filters);
        }

        $canCreate = Gate::allows('create', BoqCategory::class);
        $deliveryStats = DB::table('boq_quotation_deliveries')
            ->where('tenant_id', $tenantId)
            ->selectRaw('tenant_id as del_tenant_id, quotation_id as del_quotation_id, COALESCE(SUM(open_count), 0) as open_count_sum, MAX(last_opened_at) as last_opened_max')
            ->groupBy('tenant_id', 'quotation_id');

        $query = $this->quotations->query()
            ->where('boq_quotations.lead_id', $lead->id)
            ->when($filters['status'] ?? null, fn ($rows, $status) => $rows->where('boq_quotations.status', $status))
            ->leftJoinSub($deliveryStats, 'del_stats', fn ($j) => $j->on('del_stats.del_quotation_id', '=', 'boq_quotations.id')->on('del_stats.del_tenant_id', '=', 'boq_quotations.tenant_id'))
            ->select([
                'boq_quotations.public_id',
                'boq_quotations.number',
                'boq_quotations.edition',
                'boq_quotations.revision',
                'boq_quotations.status',
                'boq_quotations.is_final',
                'boq_quotations.created_at',
                'boq_quotations.source_revision',
                'boq_quotations.grand_total_minor as total_minor',
                'boq_quotations.snapshot->recipient->name as recipient',
                'boq_quotations.snapshot->title as title',
                DB::raw('COALESCE(del_stats.open_count_sum, 0) as open_count'),
                'del_stats.last_opened_max as last_opened_at',
            ]);
        $quotes = $query->orderByDesc('boq_quotations.id')->paginate(PerPage::resolve(25, $request))->withQueryString();

        $source = $this->workspace->activeScope((int) $lead->id);
        $cards = DB::query()->selectSub(
            $this->quotations->query()->where('lead_id', $lead->id)->where('status', 'accepted')->where('is_final', true)
                ->latest('id')->limit(1)->select('number'),
            'final_number'
        )->selectSub($this->quotations->query()->where('lead_id', $lead->id)->whereNotNull('sent_at')->selectRaw('COUNT(*)'), 'sent_count');
        if ($source) {
            $cards->selectSub($this->workspace->versions($source->id)->latest('id')->limit(1)->select('scope_revision'), 'last_version')
                ->selectSub($this->quotations->query()->where('template_id', $source->id)->latest('id')->limit(1)->select('public_id'), 'preview');
        }
        if (isset($filters['status'])) {
            $cards->selectSub($this->quotations->query()->where('lead_id', $lead->id)->selectRaw('COUNT(*)'), 'saved_count');
        }
        $metadata = $cards->firstOrFail();
        $canDecide = $quotes->getCollection()->contains('status', 'sent') && $this->quotations->mayDecide($request->user(), (int) $lead->id);
        $sourceVersions = collect();
        $versionQuotes = collect();
        $workingTotalMinor = null;
        if ($source) {
            $sourceVersions = $this->workspace->versions($source->id)->orderByDesc('id')->limit(20)
                ->select(['public_id', 'scope_revision', 'created_at'])
                ->selectRaw("JSON_LENGTH(snapshot, '$.lines') AS item_count, CAST(JSON_UNQUOTE(JSON_EXTRACT(snapshot, '$.totals.grand_total_minor')) AS SIGNED) AS total_minor, NULLIF(JSON_UNQUOTE(JSON_EXTRACT(snapshot, '$.revision_reason')), 'null') AS reason")
                ->get();
            $versionQuotes = $this->quotations->query()->where('template_id', $source->id)
                ->orderBy('id')->limit(200)->get(['public_id', 'number', 'source_revision'])->keyBy('source_revision');
            // Only the version that matches the working BOQ can become a new quotation; older ones can only be opened.
            $sourceVersions->each(function (object $saved) use ($versionQuotes, $source): void {
                $saved->is_current = (int) $saved->scope_revision === (int) $source->revision;
                $saved->quotable = $saved->is_current || $versionQuotes->has($saved->scope_revision);
            });
            $latestSaved = $sourceVersions->first();
            $workingTotalMinor = ($latestSaved !== null && (int) $latestSaved->scope_revision === (int) $source->revision)
                ? (int) $latestSaved->total_minor
                : $this->workspace->summary($this->workspace->scope($source->public_id))['totals']['grand_total_minor'];
        }

        $project = DB::table('projects')->where('tenant_id', $tenantId)->where('lead_id', $lead->id)->first(['public_id', 'url_reference', 'name']);
        $boqContext = [
            'lead' => $lead->name,
            'lead_url' => LeadPage::url($lead, $request->attributes->get('membership')),
            'scope' => $source->name ?? 'Lead quotations',
            'project' => $project,
            'project_url' => $project ? route('workspace.projects.show', FriendlyUrl::ref($project->url_reference ?? null, $project->public_id, $lead->name, $project->name)) : null,
            'status' => $metadata->final_number ? 'Final '.$metadata->final_number : (($quotes->total() > 0) ? $quotes->total().' '.(Str::plural('quotation', $quotes->total())) : 'No quotations yet'),
        ];

        return view('workspace.quotations.index', [
            'panel' => Panel::Workspace,
            'account' => $request->user(),
            'quotes' => $quotes,
            'source' => $source,
            'lead' => $lead,
            'leadOptions' => collect(),
            'boqContext' => $boqContext,
            'lastVersion' => $metadata->last_version ?? null,
            'preview' => $metadata->preview ?? null,
            'sourceVersions' => $sourceVersions,
            'versionQuotes' => $versionQuotes,
            'workingTotalMinor' => $workingTotalMinor,
            'finalNumber' => $metadata->final_number,
            'savedCount' => $metadata->saved_count ?? $quotes->total(),
            'sentCount' => (int) $metadata->sent_count,
            'canCreate' => $canCreate,
            'canDecide' => $canDecide,
            'filters' => $filters,
        ]);
    }

    public function showDecision(Request $request, string $quote, string $decision): View|JsonResponse
    {
        $request->merge(['decision' => $decision]);

        return $this->show($request, $quote);
    }

    public function show(Request $request, string $quote): View|JsonResponse
    {
        Gate::authorize('viewAny', BoqCategory::class);
        $openDecision = $this->json($request) ? null : $request->validate(['decision' => ['nullable', 'in:accept,reject']])['decision'] ?? null;
        $record = $this->quotations->find($quote);
        if (! $this->json($request) && ! $request->headers->has('X-Panel-Prefetch') && $request->session()->get('selected_lead_id') !== (int) $record->lead_id) {
            $request->session()->put('selected_lead_id', (int) $record->lead_id);
        }
        $view = $this->quotations->present($record);
        $conversion = app(ConvertLead::class)->forLead($record->lead_id);
        $history = $this->quotations->events($record->id)->orderByDesc('id')->limit(30)->get(['kind', 'created_at']);
        $deliveryService = app(QuotationDelivery::class);
        $deliveries = $deliveryService->query()->where('quotation_id', $record->id)->orderByDesc('id')->limit(20)
            ->get(['quotation_id', 'public_id', 'mode', 'status', 'pdf_hash', 'failure_code', 'revoked_at', 'expires_at', 'open_count', 'last_opened_at', 'encrypted_token', 'created_at']);
        $totalOpens = (int) $deliveries->sum('open_count');
        $lastOpenedAt = $deliveries->pluck('last_opened_at')->filter()->sortDesc()->first();
        $activeLinkRow = $deliveries->first(fn ($row) => in_array($row->mode, ['link', 'email'], true)
            && $row->status === 'accepted'
            && $row->revoked_at === null
            && Carbon::parse($row->expires_at, 'UTC')->isFuture());
        $pdfOnly = IntegrationPlan::pdfOnly((int) $record->tenant_id);
        $canShareQuote = Gate::allows('create', BoqCategory::class);
        // On a PDF-only plan the link exists only so the client can write a remark; it is not offered as a web quotation.
        $activeShareUrl = $canShareQuote && ! $pdfOnly && $activeLinkRow !== null && in_array($view['status'], ['sent', 'accepted'], true)
            ? $deliveryService->shareUrl($activeLinkRow)
            : null;
        $publicDeliveries = $deliveries->map(fn ($row) => (object) [
            'public_id' => $row->public_id,
            'mode' => $row->mode,
            'status' => $row->status,
            'pdf_hash' => $row->pdf_hash,
            'failure_code' => $row->failure_code,
            'revoked_at' => $row->revoked_at,
            'expires_at' => $row->expires_at,
            'open_count' => (int) $row->open_count,
            'last_opened_at' => $row->last_opened_at,
            'created_at' => $row->created_at,
        ]);

        $latestQuotation = $this->quotations->query()
            ->where('template_id', $record->template_id)
            ->orderByDesc('id')
            ->first(['public_id', 'number', 'status']);

        $templateKey = QuotationTemplates::normalize($record->template ?? null);

        return $this->json($request) ? response()->json([
            'quotation' => $view,
            'template' => $templateKey,
            'history' => $history,
            'deliveries' => $publicDeliveries,
            'open_count' => $totalOpens,
            'last_opened_at' => $lastOpenedAt,
        ])
            : view('workspace.quotations.show', ['panel' => Panel::Workspace, 'account' => $request->user(), 'quote' => $view,
                'canWhatsapp' => IntegrationPlan::allows((int) $record->tenant_id, 'personal_whatsapp'), 'pdfOnly' => $pdfOnly, 'history' => $history, 'conversion' => $conversion,
                'versions' => $this->workspace->versions($record->template_id)->orderByDesc('id')->limit(20)->get(['public_id', 'scope_revision']),
                'deliveries' => $publicDeliveries, 'totalOpens' => $totalOpens, 'lastOpenedAt' => $lastOpenedAt, 'activeShareUrl' => $activeShareUrl,
                'latestQuotation' => $latestQuotation, 'templateKey' => $templateKey, 'quoteTemplates' => QuotationTemplates::all(),
                'sourceRevision' => (int) $record->source_revision, 'openDecision' => $openDecision, 'canEdit' => Gate::allows('create', BoqCategory::class),
                'canDecide' => $this->quotations->mayDecide($request->user(), (int) $record->lead_id),
                'runsDesk' => BoqDesk::runs($request->attributes->get('membership')),
                'mayExport' => $this->quotations->mayExport($record, $request->user()),
                'reviewPeople' => DB::table('users')->whereIn('id', array_filter([$record->review_requested_by, $record->reviewed_by]))->pluck('name', 'id'),
                'reviewRecord' => $record,
                'leadArchived' => DB::table('leads')->where('tenant_id', $record->tenant_id)->where('id', $record->lead_id)->whereNotNull('archived_at')->exists(),
                'canReopen' => $this->quotations->canReopen($record),
                'remarks' => app(QuotationRemarks::class)->of((int) $record->id)] + app(QuotationBranding::class)->of($record));
    }

    public function store(BoqQuotationRequest $request): JsonResponse|RedirectResponse
    {
        // The page's "Select BOQ version" form behaves like the builder; the API keeps creating exactly what it is asked for.
        $result = $this->json($request)
            ? $this->quotations->create($request->user(), $request->validated('version'), $request->validated())
            : $this->quotations->prepare($request->user(), $request->validated('version'), $request->validated());
        if ($this->json($request)) {
            return response()->json($result, 201);
        }

        return redirect()->route('workspace.quotations.show', $this->friendlyQuote($result['quotation']));
    }

    public function mutate(BoqQuotationRequest $request, string $quote, string $operation): JsonResponse|RedirectResponse
    {
        $result = $operation === 'revise'
            ? $this->quotations->create($request->user(), $request->validated('version'), $request->validated(), $quote)
            : $this->quotations->transition($request->user(), $quote, $operation, $request->validated());

        return $this->json($request)
            ? response()->json($result)
            : redirect()->route('workspace.quotations.show', $this->friendlyQuote($result['quotation']))->with('status', match ($operation) {
                'accept' => 'Quotation marked final.',
                'reject' => 'Rejection recorded.',
                'reopen' => 'This version is open again. Record the client\'s decision on it.',
                default => 'Quotation updated.',
            });
    }

    /** The review before a draft may go to the client: request it, approve it, or send it back with a remark. */
    public function review(Request $request, string $quote, string $step): JsonResponse|RedirectResponse
    {
        $step === 'request' ? Gate::authorize('create', BoqCategory::class) : Gate::authorize(Permission::LeadBoq->value);
        $data = $request->validate([
            'request_key' => ['required', 'uuid'],
            'revision' => ['required', 'integer', 'min:1'],
            'remark' => [$step === 'return' ? 'required' : 'nullable', 'string', 'max:1000'],
            'tenant_id' => ['prohibited'], 'status' => ['prohibited'], 'review_state' => ['prohibited'],
        ]);
        $result = $this->quotations->review($request->user(), $quote, $step, $data);

        return $this->json($request)
            ? response()->json($result)
            : redirect()->route('workspace.quotations.show', $this->friendlyQuote($result['quotation']))->with('status', match ($step) {
                'request' => 'Sent for review. It can go to the client once it is approved.',
                'approve' => 'Quotation approved. It can now be sent to the client.',
                default => 'Quotation sent back to the BOQ Maker with your remark.',
            });
    }

    public function markSent(Request $request, string $quote): JsonResponse|RedirectResponse
    {
        Gate::authorize('create', BoqCategory::class);
        $data = $request->validate([
            'request_key' => ['required', 'uuid'],
            'channel' => ['nullable', 'string', 'in:whatsapp,manual'],
            'revision' => ['nullable', 'integer', 'min:1'],
        ]);
        $result = $this->quotations->markSent($request->user(), $quote, $data);

        return $this->json($request)
            ? response()->json($result)
            : redirect()->route('workspace.quotations.show', $this->friendlyQuote($result['quotation']))
                ->with('status', 'Quotation marked as sent. Client web & PDF links and final decision actions are now active.');
    }

    public function updateTemplate(Request $request, string $quote): JsonResponse|RedirectResponse
    {
        Gate::authorize('create', BoqCategory::class);
        $data = $request->validate([
            'template' => ['required', 'string', Rule::in(QuotationTemplates::keys())],
            'revision' => ['nullable', 'integer', 'min:1'],
        ]);
        $record = DB::transaction(function () use ($request, $quote, $data): object {
            app(BoqAccess::class)->lock();
            Gate::forUser($request->user())->authorize('create', BoqCategory::class);
            $locked = FriendlyUrl::where($this->quotations->query(), $quote)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['draft', 'sent'], true)) {
                throw new PlanConflict('Quotation A4 design cannot be changed after a final decision or archival.');
            }
            if (isset($data['revision']) && (int) $locked->revision !== (int) $data['revision']) {
                throw new PlanConflict('This quotation changed. Reload before changing its A4 design.');
            }
            $this->quotations->query()
                ->where('id', $locked->id)
                ->update([
                    'template' => $data['template'],
                    'revision' => (int) $locked->revision + 1,
                    'updated_at' => now(),
                ]);
            app(QuotationDelivery::class)->query()
                ->where('quotation_id', $locked->id)
                ->where('mode', 'pdf')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'updated_at' => now()]);
            $this->quotations->event((int) $locked->id, 'template_changed', $request->user()->id, [
                'template' => $data['template'],
            ]);

            return $locked;
        }, 3);
        if (! $this->json($request) && ! $request->headers->has('X-Panel-Prefetch') && $request->session()->get('selected_lead_id') !== (int) $record->lead_id) {
            $request->session()->put('selected_lead_id', (int) $record->lead_id);
        }

        return $this->json($request)
            ? response()->json(['template' => $data['template'], 'revision' => (int) $record->revision + 1])
            : redirect()->route('workspace.quotations.show', $this->friendlyQuote($record->public_id))->with('status', 'Quotation A4 design updated.');
    }

    private function friendlyQuote(string $publicId): string
    {
        $record = $this->quotations->find($publicId);

        return FriendlyUrl::quote($record->public_id, $record->number);
    }

    private function json(Request $request): bool
    {
        return $request->expectsJson() || $request->routeIs('workspace.api.*');
    }
}
