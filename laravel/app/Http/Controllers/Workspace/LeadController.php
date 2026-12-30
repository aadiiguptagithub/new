<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\BoqWorkspace;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Crm\BoqRequests;
use App\Domain\Crm\ClientDocuments;
use App\Domain\Crm\ClientScope;
use App\Domain\Crm\ConvertLead;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadDirectoryFilters;
use App\Domain\Crm\LeadDistributor;
use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadHandlers;
use App\Domain\Crm\LeadIntake;
use App\Domain\Crm\LeadJourney;
use App\Domain\Crm\LeadSource;
use App\Domain\Crm\LeadVisitReport;
use App\Domain\Crm\LeadWork;
use App\Domain\Crm\Models\Client;
use App\Domain\Crm\Models\LeadConversion;
use App\Domain\Crm\Models\Project;
use App\Domain\Crm\ReturningClients;
use App\Domain\Crm\SiteVisitWorkflow;
use App\Domain\Crm\WorkspaceSettings;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\LeadChat;
use App\Domain\WhatsApp\Viewer;
use App\Domain\WhatsApp\WhatsAppModule;
use App\Http\Controllers\Controller;
use App\Http\Resources\Workspace\LeadResource;
use App\Support\ApiPagination;
use App\Support\DisplayTime;
use App\Support\FriendlyUrl;
use App\Support\ListPage;
use App\Support\PerPage;
use App\Support\SpreadsheetText;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LeadController extends Controller
{
    /** Most leads one CSV download holds; a note in the file says when more matched. */
    private const EXPORT_ROW_LIMIT = 50000;

    /** Session key of the filters of the lead list this person last looked at. */
    private const LAST_LIST = 'leads.last_list';

    public function __construct(private LeadDirectory $leads) {}

    public function index(Request $request): View|JsonResponse|StreamedResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        if ($request->header('X-Lead-Table-Ping') === '1' && ! $request->is('api/*')) {
            $pingCanViewAll = Gate::allows(Permission::ViewAllLeads->value);
            $pingMembership = $request->attributes->get('membership');
            $pingMemberId = isset($pingMembership->membership_id)
                ? (int) $pingMembership->membership_id
                : (isset($pingMembership->id) ? (int) $pingMembership->id : 0);

            return response()->json(['sig' => $this->leads->changeMark($pingCanViewAll ? null : $pingMemberId)]);
        }
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'], 'source' => ['nullable', Rule::enum(LeadSource::class)],
            'status' => ['nullable', 'ulid'],
            'assignee' => ['nullable', 'string', 'max:32'],
            'traffic' => ['nullable', 'in:paid,organic,unknown'], 'website_page' => ['nullable', 'string', 'max:300'],
            ...LeadDirectoryFilters::rules($request->all()),
            'view' => ['nullable', 'in:all,active,my,unassigned,visit_scheduled,overdue,proposal_sent,closed,archived'],
            'page' => ['nullable', 'integer', 'between:1,10000'], 'create' => ['nullable', 'in:1'], 'export' => ['nullable', 'in:csv'], 'tenant_id' => ['prohibited'],
        ] + $this->attributionRules());
        $openCreate = isset($filters['create']);
        $download = ! $request->is('api/*') && isset($filters['export']);
        $isTableAjax = ! $download && $request->header('X-Lead-Table-Ajax') === '1' && ! $request->is('api/*');
        $isApi = ! $download && ! $isTableAjax && $this->json($request);
        unset($filters['create'], $filters['export']);
        $this->validateAttribution($filters);
        $activeMembership = $request->attributes->get('membership');
        $currentMemberId = isset($activeMembership->membership_id)
            ? (int) $activeMembership->membership_id
            : (isset($activeMembership->id) ? (int) $activeMembership->id : null);
        $canViewAllLeads = Gate::allows(Permission::ViewAllLeads->value);
        $canExportLeads = Gate::allows(Permission::ExportLeads->value);
        $canDeleteLeads = Gate::allows(Permission::DeleteLeads->value);
        if ($download) {
            Gate::authorize(Permission::ExportLeads->value);
        }
        $listing = $this->listing($filters, $currentMemberId);
        if (! $isApi && ! $download) {
            // "Previous" and "Next" on the lead page walk through the list as it was last seen.
            $request->session()->put(self::LAST_LIST, ['tenant' => app(TenantContext::class)->id(), 'filters' => Arr::except($filters, 'page')]);
        }
        if (! $isApi) {
            $listing->addSelect(['lead.id', 'lead.created_at', 'lead.archived_at', 'lead.intake', 'lead.requirements', 'lead.campaign_id', 'lead.ad_set_id', 'lead.ad_group_id', 'lead.ad_id', 'lead.form_id']);
        }
        if ($download) {
            $journeyService = app(LeadJourney::class);
            $exportTenantId = app(TenantContext::class)->id();

            return response()->streamDownload(function () use ($listing, $journeyService, $exportTenantId): void {
                $ctx = app(TenantContext::class);
                $ctx->set($exportTenantId);
                $output = fopen('php://output', 'w');
                try {
                    fwrite($output, "\xEF\xBB\xBF");
                    fputcsv($output, [
                        'Lead Name',
                        'Phone',
                        'WhatsApp',
                        'Alternate Phones',
                        'Email',
                        'Alternate Emails',
                        'Submissions',
                        'Source',
                        'Platform',
                        'Form / Widget',
                        'Website Page',
                        'UTM / Campaign',
                        'Call Attempts',
                        'Latest Call Status',
                        'Owner',
                        'Stage / Status',
                        'Follow-up (IST)',
                        'Site Visit (IST)',
                        'Site Visit Status',
                        'Last Worked (IST)',
                        'Last Remark',
                        'Submitted At (IST)',
                        'Campaign ID',
                        'Ad Set / Group ID',
                        'Ad / Creative ID',
                        'UTM ID',
                        'UTM Term',
                        'UTM Content',
                        'Placement / Site Source',
                        'Click ID (fbclid / gclid)',
                        'Custom URL Params',
                        'Requirements & Custom Form Fields',
                    ], escape: '');

                    $exported = 0;
                    $maxRows = self::EXPORT_ROW_LIMIT;
                    @set_time_limit(300);
                    $pageNum = 1;
                    while ($exported < $maxRows) {
                        $batchSize = min(500, $maxRows - $exported);
                        $chunk = (clone $listing)->forPage($pageNum, $batchSize)->get();
                        if ($chunk->isEmpty()) {
                            break;
                        }
                        $chunkJourneys = $journeyService->forLeads($chunk->pluck('id')->all());
                        foreach ($chunk as $row) {
                            $rowJourney = $chunkJourneys->get($row->id);
                            $intake = json_decode((string) ($row->intake ?? '{}'), true) ?: [];
                            $whatsapp = trim((string) ($intake['whatsapp'] ?? $row->phone ?? ''));
                            $altPhones = array_values(array_filter(json_decode((string) ($row->alternate_phones ?? '[]'), true) ?: []));
                            $altEmails = array_values(array_filter(json_decode((string) ($row->alternate_emails ?? '[]'), true) ?: []));
                            $subCount = max(1, (int) ($row->submission_count ?? 1));
                            $callAttemptsList = $rowJourney->call_attempts ?? [];
                            $callCount = (int) ($rowJourney->call_attempts_count ?? count($callAttemptsList));
                            $latestAttempt = $rowJourney->latest_call_attempt ?? ($callAttemptsList[count($callAttemptsList) - 1] ?? null);
                            $followAt = $rowJourney->next_follow_up ?? $row->callback_at;
                            $visitAt = $rowJourney->next_site_visit ?? null;
                            $visitStatus = $rowJourney ? (LeadJourney::siteVisitStatus($rowJourney) ?? '') : '';
                            $lastWorkedAt = $rowJourney->last_worked_at ?? null;
                            $lastRemark = (string) ($rowJourney->last_remark ?? '');
                            $platformCsv = (string) ($intake['source_platform'] ?? '');
                            $formNameCsv = (string) ($intake['form_name'] ?? $row->form_id ?? '');
                            $websitePageCsv = (string) ($intake['website_page'] ?? '');
                            $utmCampaignCsv = implode(' / ', array_filter([
                                $intake['utm_source'] ?? null,
                                $intake['utm_medium'] ?? null,
                                $intake['utm_campaign'] ?? ($row->campaign_id ?? null),
                            ]));

                            fputcsv($output, array_map(SpreadsheetText::safe(...), [
                                $row->name,
                                $row->phone ?? '',
                                $whatsapp,
                                implode(', ', $altPhones),
                                $row->email ?? '',
                                implode(', ', $altEmails),
                                (string) $subCount,
                                (LeadSource::tryFrom((string) $row->source) ?? LeadSource::Unknown)->label(),
                                $platformCsv,
                                $formNameCsv,
                                $websitePageCsv,
                                $utmCampaignCsv,
                                (string) $callCount,
                                (string) ($latestAttempt->chip_label ?? ($callCount > 0 ? 'Logged' : 'No calls')),
                                $row->assignee_name ?? 'Unassigned',
                                $row->status ?? 'New',
                                $followAt ? DisplayTime::format($followAt, 'd M Y, g:i a') : '',
                                $visitAt ? DisplayTime::format($visitAt, 'd M Y, g:i a') : '',
                                $visitStatus,
                                $lastWorkedAt ? DisplayTime::format($lastWorkedAt, 'd M Y, g:i a') : 'Awaiting touch',
                                $lastRemark,
                                ! empty($row->created_at) ? DisplayTime::format($row->created_at, 'd M Y, g:i a') : '',
                                (string) ($row->campaign_id ?: ($intake['gad_campaignid'] ?? ($intake['utm_id'] ?? ''))),
                                (string) ($row->ad_set_id ?: ($row->ad_group_id ?: ($intake['adgroupid'] ?? ''))),
                                (string) ($row->ad_id ?: ($intake['creative'] ?? '')),
                                (string) ($intake['utm_id'] ?? ''),
                                (string) ($intake['utm_term'] ?? ''),
                                (string) ($intake['utm_content'] ?? ''),
                                implode(' · ', array_filter([
                                    $intake['site_source_name'] ?? ($intake['platform'] ?? null),
                                    $intake['placement'] ?? null,
                                ])),
                                (string) ($intake['fbclid'] ?? ($intake['gclid'] ?? ($intake['gbraid'] ?? ''))),
                                (string) ($intake['custom_url_params'] ?? ''),
                                str_replace(["\r\n", "\n", "\r"], ' | ', trim((string) ($row->requirements ?? ''))),
                            ]), escape: '');
                            $exported++;
                        }
                        if ($chunk->count() < $batchSize) {
                            break;
                        }
                        $pageNum++;
                    }
                    if ($exported >= $maxRows && (clone $listing)->skip($maxRows)->take(1)->exists()) {
                        fputcsv($output, [sprintf('NOTE: this file stops at %s leads and more match your filters. Narrow the filters (date, status, source or owner) and export again to get the rest.', number_format($maxRows))], escape: '');
                    }
                } finally {
                    fclose($output);
                    $ctx->clear();
                }
            }, 'leads.csv', [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }
        $page = ListPage::of($listing, 'lead.id', PerPage::resolve(25, $request))->withQueryString();
        $statuses = $this->leads->statuses()->orderBy('position')->get(['public_id', 'name', 'stage']);

        if ($isApi) {
            $options = $this->leads->attributionOptions($filters, $canViewAllLeads ? null : ($currentMemberId ?? 0));

            return response()->json(['data' => LeadResource::collection($page->getCollection())->resolve($request), 'pagination' => ApiPagination::from($page),
                'options' => (object) $options, 'statuses' => $statuses]);
        }

        $journey = app(LeadJourney::class);
        $journeys = $journey->forLeads($page->getCollection()->pluck('id')->all());
        $totals = $this->leads->dashboardTotals($currentMemberId, ! $canViewAllLeads);
        $intakeAssignees = app(LeadWork::class)->members()->orderBy('user.name')->limit(100)->get();
        $ownerChoices = app(LeadWork::class)->leadHandlers()->orderBy('user.name')->limit(100)->get();
        $currentMemberPublicId = $activeMembership->membership_public_id ?? null;
        $hasAutoDistribution = app(LeadDistributor::class)->hasActiveRules(app(TenantContext::class)->id());

        if ($isTableAjax) {
            $activeView = (string) ($filters['view'] ?? 'all');
            $savedViews = [
                'all' => ['label' => 'All Leads', 'count' => (int) $totals->total],
                'active' => ['label' => 'All Active', 'count' => (int) ($totals->active_count ?? $totals->total)],
                'my' => ['label' => 'My Leads', 'count' => (int) ($totals->my_count ?? 0)],
                'unassigned' => ['label' => 'Unassigned Pool', 'count' => (int) ($totals->unassigned_count ?? 0)],
                'visit_scheduled' => ['label' => 'Site Visit Scheduled', 'count' => (int) ($totals->visit_scheduled_count ?? 0)],
                'overdue' => ['label' => 'Follow-up Overdue', 'count' => (int) ($totals->overdue_count ?? 0)],
                'proposal_sent' => ['label' => 'Proposal Sent', 'count' => (int) ($totals->proposal_sent_count ?? 0)],
                'closed' => ['label' => 'Closed / Lost', 'count' => (int) ($totals->closed_count ?? 0)],
                'archived' => ['label' => 'Archived', 'count' => (int) ($totals->archived_count ?? 0)],
            ];
            $activeMeta = $savedViews[$activeView] ?? $savedViews['all'];
            $exportFilters = $filters;
            unset($exportFilters['page']);

            return response()->json([
                'html' => view('workspace.leads.directory-results', [
                    'leads' => $page,
                    'journeys' => $journeys,
                    'filters' => $filters,
                    'statuses' => $statuses,
                    'sources' => LeadSource::cases(),
                    'currentMemberPublicId' => $currentMemberPublicId,
                    'intakeAssignees' => $intakeAssignees,
                    'ownerChoices' => $ownerChoices,
                    'canViewAllLeads' => $canViewAllLeads,
                    'canExportLeads' => $canExportLeads,
                    'canDeleteLeads' => $canDeleteLeads,
                ])->render(),
                'total' => $page->total(),
                'active_view' => $activeView,
                'active_view_label' => $activeMeta['label'],
                'active_view_count' => $activeMeta['count'],
                'saved_views' => $savedViews,
                'export_current_url' => route('workspace.leads.export', $exportFilters),
                'refresh_url' => route('workspace.leads.index', $filters),
            ]);
        }

        $options = $this->leads->attributionOptions($filters, $canViewAllLeads ? null : ($currentMemberId ?? 0));

        return view('workspace.leads.index', ['panel' => Panel::Workspace, 'account' => $request->user(), 'leads' => $page,
            'journeys' => $journeys, 'readyToConvert' => $journey->readyToConvert($canViewAllLeads ? null : ($currentMemberId ?? 0)),
            'filters' => $filters, 'options' => $options, 'statuses' => $statuses, 'sources' => LeadSource::cases(), 'requestKey' => (string) Str::uuid(),
            'openCreate' => $openCreate, 'totals' => $totals,
            'canAssignVisit' => Gate::allows(Permission::ManageTeam->value) || Gate::allows(Permission::ManageCompany->value),
            'currentMemberPublicId' => $currentMemberPublicId,
            'intakeAssignees' => $intakeAssignees,
            'ownerChoices' => $ownerChoices,
            'hasAutoDistribution' => $hasAutoDistribution,
            'canViewAllLeads' => $canViewAllLeads,
            'canExportLeads' => $canExportLeads,
            'canDeleteLeads' => $canDeleteLeads]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        $phone = $request->input('phone');
        if (is_string($phone)) {
            $request->merge(['phone' => preg_replace('/[ ().-]/', '', $phone)]);
        }
        $details = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'email' => ['required_without:phone', 'nullable', 'email:rfc', 'max:254'],
            'phone' => ['required_without:email', 'nullable', 'regex:/\A\+?[0-9]{7,15}\z/'],
            'source' => ['required', Rule::enum(LeadSource::class)],
            'callback_at' => ['nullable', 'date_format:Y-m-d\TH:i'], 'requirements' => ['nullable', 'string', 'max:8000'],
            'assignee' => ['nullable', 'ulid'],
            'request_key' => ['required', 'uuid'], 'tenant_id' => ['prohibited'], 'status_id' => ['prohibited'],
            'client_id' => ['prohibited'], 'project_id' => ['prohibited'], 'converted_at' => ['prohibited'],
        ] + $this->attributionRules() + LeadIntake::rules(), LeadIntake::messages(), LeadIntake::attributes());
        $intake = LeadIntake::encode($details['intake'] ?? []);
        unset($details['intake']);
        if ($intake !== null) {
            $details['intake'] = $intake;
        }
        $this->validateAttribution($details);
        $key = strtolower($details['request_key']);
        unset($details['request_key']);
        $details['callback_at'] = $this->timestamp($details['callback_at'] ?? null);
        if (isset($details['email'])) {
            $details['email'] = Str::lower($details['email']);
        }
        $canViewAllLeads = Gate::allows(Permission::ViewAllLeads->value);
        $activeMembership = $request->attributes->get('membership');
        $currentMemberId = isset($activeMembership->membership_id)
            ? (int) $activeMembership->membership_id
            : (isset($activeMembership->id) ? (int) $activeMembership->id : 0);
        $assigneePublicId = $details['assignee'] ?? null;
        unset($details['assignee']);
        if (is_string($assigneePublicId) && $assigneePublicId !== '') {
            if (! $canViewAllLeads) {
                abort(403, 'You do not have permission to assign leads to team members.');
            }
            $details['assignee_id'] = $this->leadHandlerId($assigneePublicId);
        } elseif (! $canViewAllLeads && $currentMemberId > 0 && ! app(LeadDistributor::class)->hasActiveRules(app(TenantContext::class)->id())) {
            $details['assignee_id'] = $currentMemberId;
        }
        $lead = $this->leads->record(
            $details,
            'manual:'.$key,
            $request->user()->id,
            deduplicate: true,
            restrictMergeToMemberId: $canViewAllLeads ? null : $currentMemberId,
        );
        $flash = ! empty($lead->was_deduplicated)
            ? 'Existing lead matched — submission count increased to '.((int) ($lead->submission_count ?? 1)).' and contact details updated.'
            : 'Lead saved.';

        if ($this->json($request)) {
            // The same contact again is the lead that is already there, with one more enquiry on it.
            $again = ! empty($lead->was_deduplicated);

            return response()->json(['data' => ['id' => $lead->public_id, 'revision' => $lead->revision, 'duplicate' => $again]], $again ? 200 : 201);
        }
        if (! $canViewAllLeads && (int) ($lead->assignee_id ?? 0) !== $currentMemberId) {
            return redirect()->route('workspace.leads.index')->with('status', 'Lead saved and routed to the assigned team member.');
        }

        return redirect()->route('workspace.leads.show', $lead->url_reference ?? $lead->public_id)->with('status', $flash);
    }

    public function exportCsv(Request $request): View|JsonResponse|StreamedResponse
    {
        $request->merge(['export' => 'csv']);

        return $this->index($request);
    }

    public function createDrawer(Request $request): View|JsonResponse|StreamedResponse
    {
        $request->merge(['create' => '1']);

        return $this->index($request);
    }

    public function archived(Request $request): View|JsonResponse|StreamedResponse
    {
        abort_unless(Gate::allows(Permission::ViewAllLeads->value) || Gate::allows(Permission::DeleteLeads->value), 403);
        $request->merge(['view' => 'archived']);

        return $this->index($request);
    }

    public function show(Request $request, string $lead, LeadWork $work, LeadForms $forms): View|JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        $filters = $request->validate(array_fill_keys(['activity_page', 'tasks_page', 'notes_page', 'responses_page', 'files_page', 'client_files_page'], ['nullable', 'integer', 'between:1,10000'])
            + ['tab' => ['nullable', 'in:overview,conversation,requirements,site_visit,commercial,client,project'], 'visit' => ['nullable', 'ulid'], 'schedule_visit' => ['nullable', 'in:1'], 'edit_record' => ['nullable', 'in:client,project']]);
        $record = FriendlyUrl::isRawUlid($lead) ? $this->leads->find($lead) : $this->leads->findByUrlReference($lead);
        $this->authorizeLeadAccess($request, $record);
        if (! $this->json($request) && $record->url_reference !== null && $lead !== $record->url_reference) {
            $request->session()->reflash();

            return redirect()->route('workspace.leads.show', ['lead' => $record->url_reference] + $filters);
        }

        return $this->presentLead($request, $record, $filters, $work, $forms);
    }

    public function showTab(Request $request, string $lead, string $tabKey, LeadWork $work, LeadForms $forms): View|JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        $filters = $request->validate(array_fill_keys(['activity_page', 'tasks_page', 'notes_page', 'responses_page', 'files_page', 'client_files_page'], ['nullable', 'integer', 'between:1,10000'])
            + ['visit' => ['nullable', 'ulid']]);
        $record = FriendlyUrl::isRawUlid($lead) ? $this->leads->find($lead) : $this->leads->findByUrlReference($lead);
        $this->authorizeLeadAccess($request, $record);
        $routeMap = [
            'conversation' => 'workspace.leads.conversations',
            'whatsapp' => 'workspace.leads.whatsapp',
            'requirements' => 'workspace.leads.requirements',
            'site_visit' => 'workspace.leads.site-visit',
            'commercial' => 'workspace.leads.commercial',
            'client' => 'workspace.leads.client',
            'project' => 'workspace.leads.project',
        ];
        if (! $this->json($request) && $record->url_reference !== null && $lead !== $record->url_reference && isset($routeMap[$tabKey])) {
            $request->session()->reflash();

            return redirect()->route($routeMap[$tabKey], ['lead' => $record->url_reference] + $filters);
        }

        return $this->presentLead($request, $record, $filters + ['tab' => $tabKey], $work, $forms);
    }

    /**
     * Takes a lead off the BOQ Builder list. BOQ is turned on only from the lead's BOQ card, after the client
     * said yes and any site visit is approved (App\Domain\Crm\BoqRequests): nobody skips that step, the Owner included.
     */
    public function transferToBoq(Request $request, string $lead): RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        Gate::authorize('create', BoqCategory::class);
        $request->validate(['transferred' => ['required', 'boolean', 'declined']], [
            'transferred.declined' => 'Turn BOQ on from the BOQ card on the lead page: first mark that the client said yes.',
        ]);
        $record = FriendlyUrl::isRawUlid($lead) ? $this->leads->find($lead) : $this->leads->findByUrlReference($lead);

        DB::transaction(function () use ($request, $record): void {
            $current = $this->leads->find($record->public_id, lock: true);
            $this->authorizeLeadAccess($request, $current);
            abort_if($current->archived_at !== null, 409, 'Restore the lead before updating its BOQ handoff.');
            if ($current->boq_transferred_at === null) {
                return;
            }
            abort_if(app(BoqRequests::class)->stateOf($current)->hasBoq, 409, BoqRequests::HAS_BOQ_NOTICE);

            DB::table('leads')->where('tenant_id', $current->tenant_id)->where('id', $current->id)->update(['boq_transferred_at' => null]);
            // A lead taken off the list has no BOQ request left open.
            app(BoqRequests::class)->closeAfterRemoval($current, $request->user()->id);
            $this->leads->activity($current, $request->user()->id, 'lead.boq_transfer', 'BOQ turned off. Lead removed from the BOQ Builder list.');
        }, 3);

        return redirect()->route('workspace.leads.commercial', $record->url_reference ?? $record->public_id)
            ->with('status', 'BOQ is off. The lead is out of the BOQ Builder list.');
    }

    public function showRecordEdit(Request $request, string $lead, string $recordKind, LeadWork $work, LeadForms $forms): View|JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        $filters = $request->validate(array_fill_keys(['files_page', 'client_files_page'], ['nullable', 'integer', 'between:1,10000']));
        $record = FriendlyUrl::isRawUlid($lead) ? $this->leads->find($lead) : $this->leads->findByUrlReference($lead);
        $this->authorizeLeadAccess($request, $record);
        if (! $this->json($request) && $record->url_reference !== null && $lead !== $record->url_reference) {
            $request->session()->reflash();

            return redirect()->route('workspace.leads.'.$recordKind.'.edit', ['lead' => $record->url_reference] + $filters);
        }

        return $this->presentLead($request, $record, $filters + ['tab' => $recordKind, 'edit_record' => $recordKind], $work, $forms);
    }

    public function showScheduleVisit(Request $request, string $lead, LeadWork $work, LeadForms $forms): View|JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        $record = FriendlyUrl::isRawUlid($lead) ? $this->leads->find($lead) : $this->leads->findByUrlReference($lead);
        $this->authorizeLeadAccess($request, $record);
        if (! $this->json($request) && $record->url_reference !== null && $lead !== $record->url_reference) {
            $request->session()->reflash();

            return redirect()->route('workspace.leads.schedule-visit', ['lead' => $record->url_reference]);
        }

        $reference = $record->url_reference ?? $record->public_id;
        // The Site Visit table and its picker are only for whoever assigns visits. Everybody else who
        // handles the lead (Sales, Manager) books the visit on the lead page, where it is saved Unassigned.
        if (! app(SiteVisitWorkflow::class)->canAssign($request->attributes->get('membership'))) {
            $blocker = $work->visitBookingBlocker($record);

            return $blocker !== null
                ? redirect()->route('workspace.leads.site-visit', ['lead' => $reference])->withErrors(['visit' => $blocker])
                : redirect()->route('workspace.leads.show', ['lead' => $reference, 'schedule_visit' => 1]);
        }

        return redirect()->route('workspace.site-visits.index', ['lead' => $reference]);
    }

    public function showForRecord(Request $request, int $leadId, string $defaultTab, ?string $editRecord = null): View
    {
        Gate::authorize(Permission::EditLeads->value);
        $publicId = DB::table('leads')->where('tenant_id', $request->attributes->get('membership')->tenant_id)->where('id', $leadId)->value('public_id');
        abort_unless(is_string($publicId), 404);
        $record = $this->leads->find($publicId);
        $filters = $request->validate(array_fill_keys(['activity_page', 'tasks_page', 'notes_page', 'responses_page', 'files_page', 'client_files_page'], ['nullable', 'integer', 'between:1,10000'])
            + ['tab' => ['nullable', 'in:overview,conversation,requirements,site_visit,commercial,client,project'], 'schedule_visit' => ['nullable', 'in:1']]);
        $filters['tab'] = $filters['tab'] ?? $defaultTab;
        if ($editRecord !== null) {
            $filters['edit_record'] = $editRecord;
        }
        /** @var View $view */
        $view = $this->presentLead($request, $record, $filters, app(LeadWork::class), app(LeadForms::class));

        return $view;
    }

    /**
     * The lead list as this member may see it. Without the right to see all leads it holds only their own.
     *
     * @param  array<string, mixed>  $filters  changed to what was really applied
     */
    private function listing(array &$filters, ?int $memberId): Builder
    {
        $seesAll = Gate::allows(Permission::ViewAllLeads->value);
        if (! $seesAll) {
            abort_if(($filters['view'] ?? null) === 'archived' && ! Gate::allows(Permission::DeleteLeads->value), 403, 'You do not have permission to view archived leads.');
            if (! isset($filters['view']) || in_array($filters['view'], ['all', 'unassigned'], true)) {
                $filters['view'] = 'my';
            }
            unset($filters['assignee']);
        }

        return $this->leads->list($filters, $memberId)
            ->when(! $seesAll, fn (Builder $own) => $own->where('lead.assignee_id', $memberId ?? 0));
    }

    /**
     * The leads before and after this one: in the list the person came from, or in the plain list when they came
     * from another page. An archived lead has archived neighbours only.
     *
     * @return array{previous: ?object, next: ?object}
     */
    private function neighbours(Request $request, object $record): array
    {
        $from = (string) parse_url((string) $request->headers->get('referer'), PHP_URL_PATH);
        if ($from !== '' && preg_match('#\A/(leads|archive)(/|\z)#', $from) !== 1) {
            $request->session()->forget(self::LAST_LIST);
        }
        $last = $request->session()->get(self::LAST_LIST);
        $filters = ($last['tenant'] ?? null) === $record->tenant_id ? $last['filters'] : [];
        $archived = $record->archived_at !== null;
        if ($archived !== (($filters['view'] ?? null) === 'archived')) {
            $filters = $archived ? ['view' => 'archived'] : [];
        }
        if ($archived && ! Gate::any([Permission::ViewAllLeads->value, Permission::DeleteLeads->value])) {
            return ['previous' => null, 'next' => null];
        }
        $member = $request->attributes->get('membership');

        return $this->leads->neighbours($this->listing($filters, isset($member->membership_id) ? (int) $member->membership_id : (isset($member->id) ? (int) $member->id : null)), $record);
    }

    private function presentLead(Request $request, object $record, array $filters, LeadWork $work, LeadForms $forms): View|JsonResponse
    {
        $this->authorizeLeadAccess($request, $record);
        $statuses = $this->leads->statuses()->orderBy('position')->get(['id', 'public_id', 'name', 'stage']);
        $status = $statuses->firstWhere('id', $record->status_id);

        if ($this->json($request)) {
            $history = $this->leads->history($record)->latest('id')->paginate(20, ['kind', 'body', 'details', 'created_at'], 'activity_page')->withQueryString();
            $tasks = $work->listing(includeArchived: true)->where('task.lead_id', $record->id)->orderBy('task.starts_at')->orderBy('task.id')->paginate(20, pageName: 'tasks_page')->withQueryString();
            $responses = DB::table('lead_form_responses as response')->join('lead_form_versions as version', function ($join) {
                $join->on('version.id', '=', 'response.version_id')->on('version.tenant_id', '=', 'response.tenant_id');
            })->where('response.tenant_id', $record->tenant_id)->where('response.lead_id', $record->id)->latest('response.id')
                ->paginate(15, ['response.answers', 'response.created_at', 'version.title', 'version.fields'], 'responses_page')->withQueryString();
            $data = (new LeadResource($record))->resolve($request);
            $details = app(LeadVisitReport::class)->timelineDetails($record, $history->getCollection()->values(), $request->attributes->get('membership'));

            return response()->json([
                'data' => $data + ['status' => $status->public_id],
                'activity' => $history->getCollection()->values()->map(fn ($entry, int $i) => ['kind' => $entry->kind, 'body' => $entry->body,
                    'details' => (object) $details[$i], 'created_at' => $entry->created_at])->all(),
                'tasks' => $tasks->items(),
                'activity_pagination' => ApiPagination::from($history),
                'tasks_pagination' => ApiPagination::from($tasks),
                'responses' => $responses->getCollection()->map(fn ($entry) => ['answers' => (object) json_decode($entry->answers, true, flags: JSON_THROW_ON_ERROR),
                    'fields' => json_decode($entry->fields, flags: JSON_THROW_ON_ERROR), 'title' => $entry->title, 'created_at' => $entry->created_at])->all(),
                'responses_pagination' => ApiPagination::from($responses),
            ]);
        }

        $canSeeBoq = Gate::allows('viewAny', BoqCategory::class);
        $assignees = $work->members()->orderBy('user.name')->limit(200)->get();
        $journeys = app(LeadJourney::class);
        $journey = $journeys->forLeads([$record->id])->get($record->id);
        $conversion = (int) $journey->converted > 0 ? app(ConvertLead::class)->forLead($record->id) : null;
        $convertibleQuotation = $canSeeBoq && $conversion === null && (int) $journey->boqs > 0
            ? $journeys->convertibleQuotation($record->id) : null;

        $convertedProject = $conversion ? Project::query()->whereKey($conversion->project_id)->first() : null;
        $convertedClient = null;
        $recordScope = app(ClientScope::class);
        // Documents are part of BOQ work: whoever cannot read BOQs gets the client and its projects only.
        $readsDocuments = Gate::allows(Permission::ViewBoq->value);
        $countsQuery = DB::query()
            ->selectSub($this->leads->history($record)->whereIn('kind', ['lead.conversation', 'lead.call'])->selectRaw('COUNT(*)'), 'notes_count')
            ->selectSub(DB::table('lead_form_responses')->where('tenant_id', $record->tenant_id)->where('lead_id', $record->id)->selectRaw('COUNT(*)'), 'responses_count')
            ->selectSub($work->tasks()->where('task.lead_id', $record->id)->where('task.kind', 'site_visit')->selectRaw('COUNT(*)'), 'site_visits_count');
        if ($convertedProject !== null) {
            $convertedClient = Client::query()->whereKey($convertedProject->getAttribute('client_id'))->first();
            if ($convertedClient !== null) {
                // A salesperson counts the client's projects that came from their own leads.
                $countsQuery->selectSub($recordScope->limitProjects(DB::table('projects')->where('projects.tenant_id', $record->tenant_id)
                    ->where('projects.client_id', $convertedClient->getKey()))->selectRaw('COUNT(*)'), 'client_projects_count');
                if ($readsDocuments) {
                    $countsQuery->selectSub(app(ClientDocuments::class)->readable()->where('client_id', $convertedProject->getAttribute('client_id'))
                        ->where('project_id', $convertedProject->getKey())->selectRaw('COUNT(*)'), 'project_docs_count');
                }
            }
        }
        $requestedTab = $filters['tab'] ?? ($request->session()->has('questionnaire_url') ? 'requirements' : 'overview');
        if ((in_array($requestedTab, ['client', 'project'], true) && $convertedClient === null) || ($requestedTab === 'whatsapp' && ! WhatsAppModule::enabled())) {
            $requestedTab = 'overview';
        }
        $tabCounts = $countsQuery->firstOrFail();

        $emptyPaginator = fn (int $total, int $perPage, string $pageName) => new LengthAwarePaginator([], $total, $perPage, 1, [
            'path' => $request->url(),
            'pageName' => $pageName,
        ]);

        $history = $requestedTab === 'overview'
            ? $this->leads->history($record)->latest('id')->paginate(PerPage::resolve(20, $request, 'activity_page_per_page'), ['kind', 'body', 'details', 'created_at'], 'activity_page')->withQueryString()
            : $emptyPaginator(0, 20, 'activity_page');
        $tasks = $requestedTab === 'overview'
            ? $work->detailedListing(includeArchived: true)->where('task.lead_id', $record->id)->orderBy('task.starts_at')->orderBy('task.id')->paginate(PerPage::resolve(20, $request, 'tasks_page_per_page'), pageName: 'tasks_page')->withQueryString()
            : $emptyPaginator(0, 20, 'tasks_page');
        $leadSiteVisits = $requestedTab === 'overview'
            ? ($tasks->total() <= 20
                ? collect($tasks->items())->where('kind', 'site_visit')->values()
                : $work->detailedListing(includeArchived: true)->where('task.lead_id', $record->id)->where('task.kind', 'site_visit')->orderBy('task.starts_at')->orderBy('task.id')->limit(25)->get())
            : collect();
        $notes = ($requestedTab === 'conversation' || isset($filters['notes_page']))
            ? $this->leads->history($record)->whereIn('kind', ['lead.conversation', 'lead.call'])->latest('id')->paginate(PerPage::resolve(20, $request, 'notes_page_per_page'), ['kind', 'body', 'details', 'created_at'], 'notes_page')->withQueryString()
            : $emptyPaginator((int) $tabCounts->notes_count, 20, 'notes_page');
        $syncedCalls = $requestedTab === 'conversation'
            ? DB::table('call_logs as cl')
                ->leftJoin('users as u', 'u.id', '=', 'cl.user_id')
                ->where('cl.tenant_id', $record->tenant_id)
                ->where('cl.lead_id', $record->id)
                ->orderByDesc('cl.started_at')
                ->orderByDesc('cl.id')
                ->limit(50)
                ->get(['cl.public_id', 'cl.phone_raw', 'cl.direction', 'cl.duration_sec', 'cl.started_at', 'cl.sim_slot', 'cl.device_id', 'u.name as user_name'])
            : collect();
        $responses = ($requestedTab === 'requirements' || $requestedTab === 'overview' || isset($filters['responses_page']))
            ? DB::table('lead_form_responses as response')->join('lead_form_versions as version', function ($join) {
                $join->on('version.id', '=', 'response.version_id')->on('version.tenant_id', '=', 'response.tenant_id');
            })->leftJoin('lead_questionnaire_shares as share', fn ($join) => $join->on('share.id', '=', 'response.share_id')->on('share.tenant_id', '=', 'response.tenant_id'))
                ->where('response.tenant_id', $record->tenant_id)->where('response.lead_id', $record->id)->latest('response.id')
                ->paginate(PerPage::resolve(15, $request, 'responses_page_per_page'), ['response.answers', 'response.created_at', 'share.public_id as share_id', 'version.title', 'version.fields'], 'responses_page')->withQueryString()
            : $emptyPaginator((int) $tabCounts->responses_count, 15, 'responses_page');
        $inboundReceipts = $requestedTab === 'overview'
            ? DB::table('integration_webhook_receipts')
                ->where('tenant_id', $record->tenant_id)
                ->where('lead_id', $record->id)
                ->orderByDesc('id')
                ->limit(15)
                ->get(['public_id', 'provider', 'external_event_id', 'page_url', 'attribution', 'payload_snapshot', 'received_at'])
            : collect();
        $resolvedFormTitle = null;
        if ($requestedTab === 'overview' && ! empty($record->form_id)) {
            $resolvedFormTitle = DB::table('lead_forms as lf')
                ->join('lead_form_versions as lfv', function ($join): void {
                    $join->on('lfv.form_id', '=', 'lf.id')
                        ->on('lfv.tenant_id', '=', 'lf.tenant_id')
                        ->on('lfv.revision', '=', 'lf.revision');
                })
                ->where('lf.tenant_id', $record->tenant_id)
                ->where('lf.public_id', $record->form_id)
                ->value('lfv.title');
        }
        $visitReport = $requestedTab === 'site_visit' ? app(LeadVisitReport::class)->forLead($record, $filters['visit'] ?? null) : null;
        $shares = $requestedTab === 'requirements'
            ? $forms->sent($record)
            : collect();
        $templates = $forms->owned()->where('form.kind', 'questionnaire')->where('form.questionnaire_for_leads', true)->orderBy('version.title')->limit(100)->get();
        abort_if($requestedTab === 'commercial' && ! $canSeeBoq, 403, 'Your role does not have access to BOQ & Quotations.');
        $showCommercialLinks = $canSeeBoq && in_array($requestedTab, ['commercial', 'project'], true);
        $scopes = $showCommercialLinks
            ? app(BoqWorkspace::class)->scopes()->where('lead_id', $record->id)->latest('id')->limit(10)->get(['public_id', 'url_reference', 'name', 'status'])
            : collect();
        $quotations = $showCommercialLinks
            ? app(BoqQuotations::class)->query()->where('lead_id', $record->id)->latest('id')->limit(10)->get(['public_id', 'number', 'status', 'is_final', 'sent_at'])
            : collect();
        $clientProjects = ($convertedClient !== null && $requestedTab === 'client')
            ? $recordScope->limitProjects(Project::query())->where('projects.client_id', $convertedClient->getKey())
                ->leftJoin('leads as p_lead', fn ($j) => $j->on('p_lead.id', '=', 'projects.lead_id')->on('p_lead.tenant_id', '=', 'projects.tenant_id'))
                ->latest('projects.id')
                ->limit(25)
                ->get(['projects.public_id', 'projects.url_reference', 'projects.name', 'projects.status', 'projects.city', 'projects.project_type', 'projects.property_type', 'p_lead.url_reference as lead_ref', 'p_lead.public_id as lead_public_id'])
            : collect();
        $docCols = ['public_id', 'label', 'category', 'remarks', 'state', 'scanned_at', 'archived_at', 'mime', 'created_at'];
        $clientDocuments = ($readsDocuments && $convertedClient !== null && $requestedTab === 'client')
            ? app(ClientDocuments::class)->readable()->where('client_id', $convertedClient->getKey())->latest('id')->paginate(PerPage::resolve(15, $request, 'client_files_page_per_page'), $docCols, 'client_files_page')->withQueryString()
            : null;
        $projectDocuments = ($readsDocuments && $convertedProject !== null && $requestedTab === 'project')
            ? app(ClientDocuments::class)->readable()->where('client_id', $convertedProject->getAttribute('client_id'))->where('project_id', $convertedProject->getKey())->latest('id')->paginate(PerPage::resolve(15, $request, 'files_page_per_page'), $docCols, 'files_page')->withQueryString()
            : null;

        $tenantId = app(TenantContext::class)->id();
        $leadRule = ! empty($record->distribution_rule_id)
            ? DB::table('lead_distribution_rules')
                ->where('tenant_id', $tenantId)
                ->where('id', $record->distribution_rule_id)
                ->first(['name', 'method', 'sla_minutes'])
            : null;
        $slaSeconds = $leadRule?->sla_minutes !== null ? ((int) $leadRule->sla_minutes * 60) : null;
        $handlingSecs = $record->completed_at !== null && $record->handling_seconds !== null ? (int) $record->handling_seconds : null;
        $distributionMeta = [
            'rule_name' => $leadRule?->name,
            'method_label' => $leadRule?->method ? (LeadDistributor::METHOD_SHORT_LABELS[$leadRule->method] ?? $leadRule->method) : null,
            'sla_minutes' => $leadRule?->sla_minutes,
            'queued' => $record->assignee_id === null && ! empty($record->distribution_queued_at),
            'queued_at' => $record->distribution_queued_at,
            'assigned_at' => $record->assigned_at,
            'completed_at' => $record->completed_at,
            'handling_seconds' => $handlingSecs,
            'handling_label' => LeadDistributor::formatDuration($handlingSecs),
            'sla_delayed' => $slaSeconds !== null && $handlingSecs !== null && $handlingSecs > $slaSeconds,
            'sla_over_label' => ($slaSeconds !== null && $handlingSecs !== null && $handlingSecs > $slaSeconds)
                ? LeadDistributor::formatDuration($handlingSecs - $slaSeconds)
                : null,
            'delay_reason' => $record->closing_delay_reason,
            'delay_reason_label' => $record->closing_delay_reason
                ? (LeadDistributor::DELAY_REASONS[$record->closing_delay_reason] ?? $record->closing_delay_reason)
                : null,
            'closing_notes' => $record->closing_notes,
            'delay_reasons' => LeadDistributor::DELAY_REASONS,
        ];

        $convConnections = $requestedTab === 'overview'
            ? DB::table('integration_connections')
                ->where('tenant_id', $tenantId)
                ->whereIn('provider', ['meta_capi', 'google_oci'])
                ->get(['id', 'public_id', 'provider', 'status', 'settings'])
                ->keyBy('provider')
            : collect();
        $adConversionHistory = $requestedTab === 'overview'
            ? DB::table('integration_conversion_deliveries')
                ->where('tenant_id', $tenantId)
                ->where('lead_id', $record->id)
                ->orderByDesc('id')
                ->limit(25)
                ->get(['public_id', 'provider', 'stage_name', 'destination_action', 'status', 'diagnostics', 'occurred_at', 'sent_at'])
            : collect();
        $adConversions = [];
        if ($requestedTab === 'overview') {
            $leadIntake = json_decode((string) ($record->intake ?? '{}'), true) ?: [];
            $isMetaLead = in_array((string) ($record->source ?? ''), ['meta', 'facebook', 'instagram'], true)
                || strtoupper((string) ($leadIntake['source_platform'] ?? '')) === 'META'
                || ! empty($leadIntake['external_lead_id'])
                || ! empty($leadIntake['fbclid'])
                || ! empty($leadIntake['fbc']);
            $isGoogleLead = (string) ($record->source ?? '') === 'google_ads'
                || strtoupper((string) ($leadIntake['source_platform'] ?? '')) === 'GOOGLE'
                || ! empty($leadIntake['gclid'])
                || ! empty($leadIntake['gbraid'])
                || ! empty($leadIntake['wbraid']);
            foreach (['meta_capi' => ['label' => 'Meta', 'api_label' => 'Meta Conversions API', 'relevant' => $isMetaLead], 'google_oci' => ['label' => 'Google', 'api_label' => 'Google Ads Conversions', 'relevant' => $isGoogleLead]] as $provKey => $provInfo) {
                $conn = $convConnections->get($provKey);
                $hasHist = $adConversionHistory->contains(fn ($d) => $d->provider === $provKey);
                if (! $provInfo['relevant'] && ! $hasHist && ($conn === null || $conn->status !== 'connected')) {
                    continue;
                }
                $cSettings = $conn ? (json_decode((string) ($conn->settings ?? '{}'), true) ?: []) : [];
                $stageMaps = is_array($cSettings['stage_mappings'] ?? null) ? $cSettings['stage_mappings'] : [];
                $statusPubId = (string) ($status->public_id ?? '');
                $statusName = (string) ($status->name ?? 'New');
                $statusStage = (string) ($status->stage ?? 'new');
                $mappedEvent = null;
                if ($statusPubId !== '' && ! empty($stageMaps[$statusPubId])) {
                    $mappedEvent = trim((string) $stageMaps[$statusPubId]);
                } else {
                    foreach ($stageMaps as $mk => $mv) {
                        if (is_string($mv) && trim($mv) !== '' && (strcasecmp((string) $mk, $statusName) === 0 || strcasecmp((string) $mk, $statusStage) === 0)) {
                            $mappedEvent = trim($mv);
                            break;
                        }
                    }
                }
                $latestForEvent = $mappedEvent !== null
                    ? $adConversionHistory->first(fn ($d) => $d->provider === $provKey && $d->destination_action === $mappedEvent)
                    : null;
                $reasons = [];
                if ($conn === null || $conn->status !== 'connected') {
                    $reasons[] = $provInfo['api_label'].' is not switched on';
                }
                if ($mappedEvent === null) {
                    $reasons[] = 'Stage '.strtoupper($statusName).' is not mapped to an event';
                }
                $adConversions[] = [
                    'provider' => $provKey,
                    'label' => $provInfo['label'],
                    'connected' => $conn !== null && $conn->status === 'connected',
                    'status_name' => $statusName,
                    'mapped_event' => $mappedEvent,
                    'latest_delivery' => $latestForEvent,
                    'reasons' => $reasons,
                ];
            }
        }

        // A new enquiry of someone who is already a client: the client, which enquiry of theirs it is, and their earlier projects.
        $returningClient = app(ReturningClients::class)->forLead($record);

        return view('workspace.leads.show', ['panel' => Panel::Workspace, 'account' => $request->user(), 'lead' => $record,
            'journey' => $journey, 'conversion' => $conversion, 'convertibleQuotation' => $convertibleQuotation,
            'convertedClient' => $convertedClient, 'convertedProject' => $convertedProject,
            'returningClient' => $returningClient, 'clientEnquiryNumber' => $returningClient?->enquiry_number,
            // A lead taken off a client by mistake can be put back until a project is made from it.
            'detachedClient' => $returningClient === null && $conversion === null && Gate::allows(Permission::ViewAllLeads->value) ? $this->leads->detachedClient($record) : null,
            'otherNames' => $this->leads->otherNames($record),
            'adConversions' => $adConversions, 'adConversionHistory' => $adConversionHistory,
            'clientProjects' => $clientProjects, 'clientDocuments' => $clientDocuments, 'projectDocuments' => $projectDocuments,
            'clientProjectsCount' => (int) ($tabCounts->client_projects_count ?? 0),
            'projectDocsCount' => (int) ($tabCounts->project_docs_count ?? 0),
            'workspaceTypes' => in_array($requestedTab, ['client', 'project'], true) ? app(WorkspaceSettings::class)->read()['values'] : ['project_types' => [], 'property_types' => []],
            'editRecord' => $filters['edit_record'] ?? null,
            'canConvert' => Gate::allows('create', LeadConversion::class),
            'canAssignVisit' => Gate::allows(Permission::ManageTeam->value) || Gate::allows(Permission::ManageCompany->value),
            'tab' => $requestedTab,
            'whatsapp' => WhatsAppModule::enabled() ? app(LeadChat::class)->forPage($record, $this->whatsAppViewer($request), $requestedTab === 'whatsapp') : null,
            // The client and project pages show the same record, but there nobody walks through leads.
            'neighbours' => $request->routeIs('workspace.leads.*') ? $this->neighbours($request, $record) : null,
            'openVisit' => isset($filters['schedule_visit']),
            'intakeAssignees' => $assignees,
            'ownerChoices' => $work->leadHandlers()->orderBy('user.name')->limit(200)->get(),
            'canReassignLead' => Gate::allows(Permission::ViewAllLeads->value),
            'distributionMeta' => $distributionMeta,
            'scopes' => $scopes,
            'quotations' => $quotations,
            // What the client received, for whoever handles the lead; the BOQ team's drafts are not part of it.
            'sentQuotations' => $requestedTab === 'overview' && Gate::allows(Permission::EditLeads->value) ? app(BoqQuotations::class)->sentToClient((int) $record->id) : collect(),
            // Where the lead stands on its hand-over to BOQ work; shown on the Overview and the BOQ tab.
            'boqRequest' => in_array($requestedTab, ['overview', 'commercial'], true) ? app(BoqRequests::class)->stateOf($record) : null,
            'status' => $status, 'statuses' => $statuses, 'history' => $history, 'notes' => $notes, 'syncedCalls' => $syncedCalls, 'tasks' => $tasks,
            'leadSiteVisits' => $leadSiteVisits,
            'siteVisitsCount' => (int) $tabCounts->site_visits_count, 'visitReport' => $visitReport,
            'inboundReceipts' => $inboundReceipts,
            'resolvedFormTitle' => is_string($resolvedFormTitle) ? $resolvedFormTitle : null,
            'assignees' => $assignees, 'responses' => $responses,
            'currentMemberPublicId' => $request->attributes->get('membership')->membership_public_id ?? null,
            'assignedMember' => $record->assignee_id ? $assignees->firstWhere('id', $record->assignee_id) : null,
            'templates' => $templates,
            'questionnaireChoices' => $requestedTab === 'requirements' ? $forms->choices($templates) : ['ready' => [], 'own' => []],
            'shares' => $shares]);
    }

    public function update(Request $request, string $lead): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        $input = $request->validate([
            'revision' => ['required', 'integer', 'min:1'], 'status' => ['required', 'ulid'],
            'callback_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'assignee' => ['nullable', 'ulid'],
            'tenant_id' => ['prohibited'], 'client_id' => ['prohibited'], 'project_id' => ['prohibited'], 'converted_at' => ['prohibited'],
        ]);
        $input['callback_at'] = $this->timestamp($input['callback_at'] ?? null);
        $currentLead = $this->leads->find($lead);
        $this->authorizeLeadAccess($request, $currentLead);
        if ($request->has('assignee')) {
            if (! Gate::allows(Permission::ViewAllLeads->value)) {
                $assigneePublicId = $input['assignee'] ?? null;
                $currentAssigneePub = ! empty($currentLead->assignee_id)
                    ? app(LeadWork::class)->members()->where('member.id', $currentLead->assignee_id)->value('member.public_id')
                    : null;
                if (($assigneePublicId ?? '') !== ($currentAssigneePub ?? '')) {
                    abort(403, 'You do not have permission to reassign leads.');
                }
            } else {
                $input['assignee_id'] = filled($input['assignee'] ?? null) ? $this->leadHandlerId($input['assignee']) : null;
            }
        }
        unset($input['assignee']);
        $this->leads->change($lead, $input, $request->user()->id);
        $resolved = $this->leads->find($lead);

        return $this->json($request) ? response()->json(['data' => ['id' => $resolved->public_id, 'revision' => (int) $input['revision'] + 1]])
            : redirect()->route('workspace.leads.show', $resolved->url_reference ?? $resolved->public_id)->with('status', 'Lead status saved.');
    }

    public function assign(Request $request, string $lead, LeadWork $work): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::ViewAllLeads->value);
        $input = $request->validate([
            'assignee' => ['nullable', 'ulid'],
            'from_list' => ['nullable', 'boolean'],
            'tenant_id' => ['prohibited'],
        ]);
        $member = empty($input['assignee']) ? null : $work->leadHandlers()->where('member.public_id', $input['assignee'])->first();
        if (! empty($input['assignee']) && $member === null) {
            throw ValidationException::withMessages(['assignee' => LeadHandlers::REFUSAL]);
        }
        $updated = $this->leads->assign(
            $lead,
            $member !== null ? (int) $member->id : null,
            $member !== null ? (string) $member->name : null,
            $request->user()->id
        );

        if ($this->json($request)) {
            return response()->json([
                'data' => [
                    'id' => $updated->public_id,
                    'assignee' => $member?->public_id,
                    'assignee_name' => $member?->name,
                    'revision' => (int) $updated->revision,
                ],
            ]);
        }

        $notice = $member !== null ? 'Lead assigned to '.$member->name.'.' : 'Lead unassigned.';

        return $request->boolean('from_list')
            ? redirect()->route('workspace.leads.index')->with('status', $notice)
            : redirect()->route('workspace.leads.show', $updated->url_reference ?? $updated->public_id)->with('status', $notice);
    }

    public function complete(Request $request, string $lead, LeadDistributor $distributor): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        $input = $request->validate([
            'delay_reason' => ['nullable', 'string', 'max:120'],
            'closing_notes' => ['nullable', 'string', 'max:4000'],
            'close_status' => ['nullable', 'ulid'],
            'tenant_id' => ['prohibited'],
        ]);

        $tenantId = app(TenantContext::class)->id();
        $this->authorizeLeadAccess($request, $this->leads->find($lead));
        $result = $distributor->completeLead(
            $tenantId,
            $lead,
            (int) $request->user()->id,
            $input['delay_reason'] ?? null,
            $input['closing_notes'] ?? null,
            $input['close_status'] ?? null,
        );

        $updated = $result['lead'];
        $nextLead = $result['next_assigned_lead'];
        $durationLabel = LeadDistributor::formatDuration($updated->handling_seconds !== null ? (int) $updated->handling_seconds : null);

        if ($this->json($request)) {
            return response()->json([
                'data' => [
                    'id' => $updated->public_id,
                    'completed_at' => $updated->completed_at,
                    'handling_seconds' => $updated->handling_seconds,
                    'handling_label' => $durationLabel,
                    'next_assigned_lead' => $nextLead?->public_id,
                ],
            ]);
        }

        $notice = "Lead work marked complete (total time: {$durationLabel}).";
        if ($nextLead !== null) {
            $notice .= ' Next FIFS queued lead ('.$nextLead->name.') has been automatically assigned.';
        }

        return redirect()->route('workspace.leads.show', $updated->url_reference ?? $updated->public_id)->with('status', $notice);
    }

    public function quickStatus(Request $request, string $lead): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        $input = $request->validate([
            'status' => ['required', 'ulid'],
            'from_list' => ['nullable', 'boolean'],
            'tenant_id' => ['prohibited'],
        ]);
        $this->authorizeLeadAccess($request, $this->leads->find($lead));
        $updated = $this->leads->quickStatus($lead, $input['status'], (int) $request->user()->id);
        $statusRow = $this->leads->statuses()->where('id', $updated->status_id)->first(['public_id', 'name', 'stage']);

        if ($this->json($request)) {
            return response()->json([
                'data' => [
                    'id' => $updated->public_id,
                    'status' => $statusRow?->public_id,
                    'status_name' => $statusRow?->name,
                    'stage' => $statusRow?->stage,
                    'revision' => (int) $updated->revision,
                ],
            ]);
        }

        return $request->boolean('from_list')
            ? redirect()->route('workspace.leads.index')->with('status', 'Lead stage updated.')
            : redirect()->route('workspace.leads.show', $updated->url_reference ?? $updated->public_id)->with('status', 'Lead stage updated.');
    }

    /** The list an action was taken on, by the name its form sends. */
    private function listToReturnTo(Request $request): ?string
    {
        return match ($request->input('return_to')) {
            'leads' => 'workspace.leads.index',
            'archive' => 'workspace.archive.index',
            'worked' => 'workspace.worked-leads.index',
            default => null,
        };
    }

    public function archive(Request $request, string $lead): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::DeleteLeads->value);
        $this->authorizeLeadAccess($request, $this->leads->find($lead));
        $updated = $this->leads->setArchived($lead, true, (int) $request->user()->id);

        if ($this->json($request)) {
            return response()->json([
                'data' => [
                    'id' => $updated->public_id,
                    'archived_at' => $updated->archived_at,
                    'revision' => (int) $updated->revision,
                ],
            ]);
        }

        $list = $this->listToReturnTo($request);
        if ($list !== null) {
            return redirect()->route($list)
                ->with('status', 'Lead moved to Archived.');
        }

        return redirect()->route('workspace.leads.show', $updated->url_reference ?? $updated->public_id)
            ->with('status', 'Lead moved to Archived.');
    }

    /** A lead linked to the wrong client by a shared phone or email is taken off it, or put back. For whoever sees every lead. */
    public function clientLink(Request $request, string $lead, string $operation): RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        Gate::authorize(Permission::ViewAllLeads->value);
        $record = FriendlyUrl::isRawUlid($lead) ? $this->leads->find($lead) : $this->leads->findByUrlReference($lead);
        $undo = $operation === 'relink';
        $undo ? $this->leads->reattachClient($record->public_id, (int) $request->user()->id)
            : $this->leads->detachClient($record->public_id, (int) $request->user()->id);

        return redirect()->route('workspace.leads.show', $record->url_reference ?? $record->public_id)
            ->with('status', $undo ? 'Lead linked to the client again.' : 'Lead taken off that client. It is now a new person\'s lead.');
    }

    public function restore(Request $request, string $lead): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::DeleteLeads->value);
        $this->authorizeLeadAccess($request, $this->leads->find($lead));
        $updated = $this->leads->setArchived($lead, false, (int) $request->user()->id);

        if ($this->json($request)) {
            return response()->json([
                'data' => [
                    'id' => $updated->public_id,
                    'archived_at' => $updated->archived_at,
                    'revision' => (int) $updated->revision,
                ],
            ]);
        }

        $list = $this->listToReturnTo($request);
        if ($list !== null) {
            return redirect()->route($list)
                ->with('status', 'Lead restored to active list.');
        }

        return redirect()->route('workspace.leads.show', $updated->url_reference ?? $updated->public_id)
            ->with('status', 'Lead restored to active list.');
    }

    public function destroy(Request $request, string $lead): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::DeleteLeads->value);
        $this->authorizeLeadAccess($request, $this->leads->find($lead));
        $this->leads->deleteWithoutBoq($lead);

        if ($this->json($request)) {
            return response()->json(['deleted' => true]);
        }

        return redirect()->route($this->listToReturnTo($request) ?? 'workspace.leads.index')
            ->with('status', 'Lead deleted permanently.');
    }

    public function bulkArchive(Request $request): JsonResponse|RedirectResponse
    {
        return $this->handleBulkArchive($request, true);
    }

    public function bulkRestore(Request $request): JsonResponse|RedirectResponse
    {
        return $this->handleBulkArchive($request, false);
    }

    public function bulkDelete(Request $request): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::DeleteLeads->value);
        $leadIds = $this->validatedBulkLeadIds($request);
        $deleted = 0;
        $skipped = 0;

        foreach ($leadIds as $publicId) {
            $record = $this->leads->find($publicId);
            $this->authorizeLeadAccess($request, $record);
            try {
                $this->leads->deleteWithoutBoq($record->public_id);
                $deleted++;
            } catch (PlanConflict) {
                $skipped++;
            }
        }

        if ($this->json($request)) {
            return response()->json(['deleted' => $deleted, 'skipped' => $skipped]);
        }

        $targetRoute = $request->input('return_to') === 'archive' ? 'workspace.archive.index' : 'workspace.leads.index';
        if ($deleted === 0 && $skipped > 0) {
            return redirect()->route($targetRoute)
                ->withErrors(['bulk' => 'Selected leads already have a BOQ, quotation, or project and cannot be deleted. Archive them instead.']);
        }

        $message = $skipped > 0
            ? sprintf('%d lead(s) deleted permanently. %d skipped (already linked to a BOQ, quotation, or project).', $deleted, $skipped)
            : sprintf('%d lead(s) deleted permanently.', $deleted);

        return redirect()->route($targetRoute)->with('status', $message);
    }

    private function handleBulkArchive(Request $request, bool $archive): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::DeleteLeads->value);
        $leadIds = $this->validatedBulkLeadIds($request);
        $actorId = (int) $request->user()->id;
        // Check every lead first, then move them together: a refusal part-way leaves nothing half done.
        $records = [];
        foreach ($leadIds as $publicId) {
            $record = $this->leads->find($publicId);
            $this->authorizeLeadAccess($request, $record);
            $records[] = (string) $record->public_id;
        }
        DB::transaction(function () use ($records, $archive, $actorId): void {
            foreach ($records as $recordId) {
                $this->leads->setArchived($recordId, $archive, $actorId);
            }
        });
        $updatedCount = count($records);

        if ($this->json($request)) {
            return response()->json(['updated' => $updatedCount, 'archived' => $archive]);
        }

        $targetRoute = $request->input('return_to') === 'archive' ? 'workspace.archive.index' : 'workspace.leads.index';
        $message = $archive
            ? sprintf('%d lead(s) moved to Archived.', $updatedCount)
            : sprintf('%d lead(s) restored to active list.', $updatedCount);

        return redirect()->route($targetRoute)->with('status', $message);
    }

    /**
     * @return list<string>
     */
    private function validatedBulkLeadIds(Request $request): array
    {
        $validated = $request->validate([
            'lead_ids' => ['required', 'array', 'min:1', 'max:200'],
            'lead_ids.*' => ['required', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
            'return_to' => ['nullable', 'in:leads,archive'],
            'tenant_id' => ['prohibited'],
        ]);

        return array_values(array_unique($validated['lead_ids']));
    }

    public function status(Request $request): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::ManageCompany->value);
        $input = $request->validate(['status_name' => ['required', 'string', 'max:64'], 'stage' => ['required', 'in:active,qualified,closed'], 'tenant_id' => ['prohibited']]);
        try {
            $this->leads->createStatus(['name' => trim($input['status_name']), 'stage' => $input['stage']]);
        } catch (PlanConflict $conflict) {
            if ($this->json($request)) {
                throw $conflict;
            }
            throw ValidationException::withMessages(['status_name' => $conflict->getMessage()]);
        }

        return $this->json($request) ? response()->json(['created' => true], 201)
            : redirect()->route(match (true) {
                $request->boolean('from_statuses') => 'workspace.lead-statuses.index',
                $request->boolean('from_archive') => 'workspace.archive.index',
                default => 'workspace.leads.index',
            })->with('status', 'Lead status added.');
    }

    public function destroyStatus(Request $request, string $status): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::ManageCompany->value);
        $this->leads->deleteStatus($status);

        return $this->json($request)
            ? response()->json(['deleted' => true])
            : redirect()->route('workspace.lead-statuses.index')->with('status', 'Lead status removed.');
    }

    public function attribution(Request $request): JsonResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        $filters = $request->validate(['source' => ['nullable', Rule::enum(LeadSource::class)]] + $this->attributionRules());
        $this->validateAttribution($filters);
        $canViewAllLeads = Gate::allows(Permission::ViewAllLeads->value);
        $activeMembership = $request->attributes->get('membership');
        $currentMemberId = isset($activeMembership->membership_id)
            ? (int) $activeMembership->membership_id
            : (isset($activeMembership->id) ? (int) $activeMembership->id : 0);

        return response()->json((object) $this->leads->attributionOptions($filters, $canViewAllLeads ? null : $currentMemberId));
    }

    private function attributionRules(): array
    {
        return array_fill_keys(LeadSource::ATTRIBUTION, ['nullable', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,79}\z/']);
    }

    private function validateAttribution(array $data): void
    {
        $source = isset($data['source']) ? LeadSource::from($data['source']) : null;
        foreach (LeadSource::ATTRIBUTION as $field) {
            if (isset($data[$field]) && $source?->supports($field) !== true) {
                throw ValidationException::withMessages([$field => 'This attribution field does not apply to the selected lead source.']);
            }
        }
    }

    private function timestamp(?string $date): ?string
    {
        if ($date === null || trim($date) === '') {
            return null;
        }
        $trimmed = trim($date);
        if (preg_match('/(?:Z|[+-]\d{2}:?\d{2})\z/i', $trimmed) === 1) {
            return CarbonImmutable::parse($trimmed)->setTimezone('UTC')->toDateTimeString();
        }

        return CarbonImmutable::parse($trimmed, DisplayTime::timezone())->setTimezone('UTC')->toDateTimeString();
    }

    /** The membership id of the co-worker a lead is being given to; refuses anyone who cannot open a lead. */
    private function leadHandlerId(string $memberPublicId): int
    {
        $memberId = app(LeadWork::class)->leadHandlers()->where('member.public_id', $memberPublicId)->value('member.id');
        if ($memberId === null) {
            throw ValidationException::withMessages(['assignee' => LeadHandlers::REFUSAL]);
        }

        return (int) $memberId;
    }

    private function json(Request $request): bool
    {
        return $request->expectsJson() || $request->is('api/*');
    }

    private function whatsAppViewer(Request $request): Viewer
    {
        $member = $request->attributes->get('membership');

        return new Viewer((int) $request->user()->getAuthIdentifier(), (int) ($member->membership_id ?? $member->id ?? 0), Gate::allows(Permission::ViewAllLeads->value));
    }

    private function authorizeLeadAccess(Request $request, object $lead): void
    {
        if (Gate::allows(Permission::ViewAllLeads->value)) {
            return;
        }
        $active = $request->attributes->get('membership');
        $memberId = isset($active->membership_id)
            ? (int) $active->membership_id
            : (isset($active->id) ? (int) $active->id : 0);
        abort_unless($memberId > 0 && (int) ($lead->assignee_id ?? 0) === $memberId, 403, 'You can only access leads assigned to you.');
    }
}
