<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Boq\BoqLeadScope;
use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\BoqWorkspace;
use App\Domain\Boq\CostingEngine;
use App\Domain\Boq\SmtpQuotationTransport;
use App\Domain\Crm\LeadAccess;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadWork;
use App\Domain\Crm\SiteVisitStatuses;
use App\Domain\Crm\SiteVisitWorkflow;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Actions\VerifyLoginCaptcha;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Integrations\IntegrationPlan;
use App\Domain\Tenancy\TenantContext;
use App\Support\DisplayTime;
use App\Support\FriendlyUrl;
use App\Support\KnowledgeBase;
use App\Support\PerPage;
use App\Support\UiCatalogue;
use App\Support\WorkScheduleClock;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class LiveWorkspaceController
{
    public function workForLead(Request $request, string $lead, LeadWork $work, LeadDirectory $leads): View
    {
        $request->merge(['new_task' => '1', 'schedule_for' => $lead]);

        return $this->work($request, $work, $leads);
    }

    public function work(Request $request, LeadWork $work, LeadDirectory $leads): View
    {
        Gate::authorize(Permission::EditLeads->value);
        $hub = $request->routeIs('workspace.follow-ups.index');
        $filters = $request->validate(['due' => ['nullable', 'in:today,overdue,upcoming,completed,all,open,tomorrow,snoozed,completed_today'],
            'priority' => ['nullable', Rule::in(array_keys(LeadWork::PRIORITIES))],
            'assignee' => ['nullable', 'ulid'], 'view' => ['nullable', 'in:list,agenda'],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
            'scope' => ['nullable', 'in:all,mine'], 'kind' => ['nullable', 'in:follow_up,site_visit'],
            'task_type' => ['nullable', Rule::in(array_keys(LeadWork::TASK_TYPES))],
            'search' => ['nullable', 'string', 'max:120'], 'page' => ['nullable', 'integer', 'between:1,10000'],
            'new_task' => ['nullable', 'in:1'], 'schedule_for' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
            'purpose' => ['nullable', 'in:quotation'], 'lead_search' => ['nullable', 'string', 'max:120']]);
        $membership = $request->attributes->get('membership');
        $canViewAllLeads = Gate::allows(Permission::ViewAllLeads->value);
        $currentMemberId = (int) ($membership->membership_id ?? 0);
        $scheduleLead = isset($filters['schedule_for']) ? $leads->find($filters['schedule_for']) : null;
        if ($scheduleLead !== null && ! $canViewAllLeads) {
            abort_unless($currentMemberId > 0 && (int) ($scheduleLead->assignee_id ?? 0) === $currentMemberId, 403, 'You can only schedule work for leads assigned to you.');
        }
        $openTask = isset($filters['new_task']);
        $schedulePurpose = $filters['purpose'] ?? null;
        $leadSearch = $filters['lead_search'] ?? '';
        unset($filters['new_task'], $filters['schedule_for'], $filters['purpose'], $filters['lead_search']);
        $due = $filters['due'] ?? ($hub ? 'open' : 'today');
        if (! $canViewAllLeads) {
            $filters['scope'] = 'mine';
        }
        $clock = WorkScheduleClock::current();
        $start = $clock->today;
        $end = $clock->tomorrow;
        $tasks = $work->listing()->leftJoin('projects as project', function ($join) {
            $join->on('project.lead_id', '=', 'lead.id')->on('project.tenant_id', '=', 'lead.tenant_id');
        })->leftJoin('clients as client', function ($join) {
            $join->on('client.id', '=', 'project.client_id')->on('client.tenant_id', '=', 'project.tenant_id');
        })->addSelect(['client.name as client_name', 'project.name as project_name', 'lead.url_reference as lead_url_reference', 'lead.phone as lead_phone', 'lead.email as lead_email', 'lead.intake->whatsapp as lead_whatsapp', 'lead.assignee_id as lead_assignee_id', 'task.title', 'task.task_type', 'task.priority', 'task.snoozed_until', 'task.finished_at'])
            ->when(($filters['scope'] ?? null) === 'mine', fn ($query) => $query->where('task.assignee_id', $request->attributes->get('membership')->membership_id))
            ->when($filters['kind'] ?? null, fn ($query, $kind) => $query->where('task.kind', $kind));
        $now = $clock->now;
        $dayAfterTomorrow = $clock->dayAfterTomorrow;
        if ($hub) {
            $tasks->when($filters['priority'] ?? null, fn ($query, $priority) => $query->where('task.priority', $priority))
                ->when($filters['assignee'] ?? null, fn ($query, $assignee) => $query->where('member.public_id', $assignee))
                ->when($filters['from'] ?? null, fn ($query, $from) => $query->where('task.starts_at', '>=', CarbonImmutable::parse($from, 'Asia/Kolkata')->utc()))
                ->when($filters['to'] ?? null, fn ($query, $to) => $query->where('task.starts_at', '<', CarbonImmutable::parse($to, 'Asia/Kolkata')->addDay()->utc()));
        }
        if (isset($filters['task_type'])) {
            $tasks->where(function ($rows) use ($filters): void {
                $rows->where('task.task_type', $filters['task_type']);
                if (in_array($filters['task_type'], ['lead_follow_up', 'site_visit'], true)) {
                    $rows->orWhere(fn ($legacy) => $legacy->whereNull('task.task_type')
                        ->where('task.kind', $filters['task_type'] === 'site_visit' ? 'site_visit' : 'follow_up'));
                }
            });
        }
        if (isset($filters['search'])) {
            $term = '%'.addcslashes($filters['search'], '\\%_').'%';
            $tasks->where(function ($query) use ($term) {
                $query->where('lead.name', 'like', $term)->orWhere('client.name', 'like', $term)
                    ->orWhere('project.name', 'like', $term)->orWhere('task.title', 'like', $term)->orWhere('task.notes', 'like', $term)->orWhere('task.location', 'like', $term)->orWhere('lead.phone', 'like', $term);
            });
        }
        $open = $clock->active(clone $tasks);
        $counts = (clone $open)->select([])->selectRaw(
            'SUM(task.starts_at >= ? AND task.starts_at < ?) AS today, SUM(task.starts_at < ?) AS overdue, SUM(task.starts_at >= ?) AS upcoming',
            [$start, $end, $start, $end]
        )->firstOrFail();
        $every = (clone $tasks)->select([])->selectRaw("COUNT(*) AS total, SUM(task.state = 'complete') AS completed")->firstOrFail();
        $counts->completed = $every->completed;
        $counts->all = $every->total;
        $bucketCounts = [];
        if ($hub) {
            $bucketCounts = (array) (clone $open)->select([])->selectRaw(
                'COUNT(*) AS open, SUM(task.starts_at < ?) AS overdue, SUM(task.starts_at >= ? AND task.starts_at < ?) AS today,
                SUM(task.starts_at >= ? AND task.starts_at < ?) AS tomorrow, SUM(task.starts_at >= ?) AS upcoming',
                [$start, $start, $end, $end, $dayAfterTomorrow, $dayAfterTomorrow]
            )->first();
            $bucketCounts['snoozed'] = (clone $tasks)->where('task.state', 'open')->where('task.snoozed_until', '>', $now)->count();
            $bucketCounts['completed_today'] = (clone $tasks)->where('task.state', 'complete')->where('task.finished_at', '>=', $start)->where('task.finished_at', '<', $end)->count();
        }
        if (in_array($due, ['open', 'overdue', 'today', 'tomorrow', 'upcoming'], true)) {
            $tasks = $open;
        }
        match ($due) {
            'open' => $tasks,
            'tomorrow' => $tasks->where('task.starts_at', '>=', $end)->where('task.starts_at', '<', $dayAfterTomorrow),
            'snoozed' => $tasks->where('task.state', 'open')->where('task.snoozed_until', '>', $now),
            'completed_today' => $tasks->where('task.state', 'complete')->where('task.finished_at', '>=', $start)->where('task.finished_at', '<', $end),
            'today' => $tasks->where('task.starts_at', '>=', $start)->where('task.starts_at', '<', $end),
            'overdue' => $tasks->where('task.state', 'open')->where('task.starts_at', '<', $start),
            'upcoming' => $tasks->where('task.state', 'open')->where('task.starts_at', '>=', $hub ? $dayAfterTomorrow : $end),
            'completed' => $tasks->where('task.state', 'complete'),
            default => $tasks,
        };

        return view('workspace.live.work', $this->panel($request) + ['filters' => $filters + ['due' => $due], 'counts' => $counts,
            'opensVisits' => app(SiteVisitWorkflow::class)->canAccessSiteVisits($request->attributes->get('membership')),
            'hub' => $hub, 'leadAccess' => LeadAccess::of($membership), 'bucketCounts' => $bucketCounts, 'canViewAllLeads' => $canViewAllLeads, 'nowUtc' => $now,
            'today' => $start->copy()->setTimezone('Asia/Kolkata'), 'endOfToday' => $end, 'tasks' => $tasks->orderBy('task.starts_at')->orderBy('task.id')->paginate(PerPage::resolve(20, $request))->withQueryString(),
            'leadSearch' => $leadSearch,
            'leads' => $leads->list($leadSearch === '' ? [] : ['search' => $leadSearch])
                ->where(fn ($query) => $query->where('status.stage', '<>', 'closed')->orWhereExists(fn ($conversion) => $conversion
                    ->selectRaw('1')->from('lead_conversions as conversion')
                    ->whereColumn('conversion.tenant_id', 'lead.tenant_id')->whereColumn('conversion.lead_id', 'lead.id')))
                ->when(! $canViewAllLeads, fn ($q) => $q->where('lead.assignee_id', $currentMemberId))
                ->reorder('lead.id', 'desc')->limit(100)->get(['lead.public_id', 'lead.name']),
            'openTask' => $openTask, 'scheduleLead' => $scheduleLead, 'schedulePurpose' => $schedulePurpose,
            'assignees' => $work->members()
                ->when(! $canViewAllLeads, fn ($q) => $q->where('member.id', $currentMemberId))
                ->orderBy('user.name')->limit(200)->get()]);
    }

    public function statuses(Request $request, LeadDirectory $leads, TenantContext $context, SiteVisitStatuses $visitStatuses): View
    {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();
        $statuses = $leads->statuses()
            ->select(['lead_statuses.*'])
            ->selectSub(
                DB::table('leads')->whereColumn('leads.status_id', 'lead_statuses.id')->where('leads.tenant_id', $tenantId)->selectRaw('COUNT(*)'),
                'leads_count'
            )
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $nowUtc = now('UTC')->toDateTimeString();
        $visitStats = DB::table('lead_tasks')
            ->where('tenant_id', $tenantId)
            ->where('kind', 'site_visit')
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN state = 'open' AND starts_at >= ? THEN 1 ELSE 0 END), 0) AS upcoming,
                 COALESCE(SUM(CASE WHEN state = 'open' AND starts_at < ? THEN 1 ELSE 0 END), 0) AS overdue,
                 COALESCE(SUM(CASE WHEN reschedule_count > 0 THEN 1 ELSE 0 END), 0) AS rescheduled,
                 COALESCE(SUM(CASE WHEN state = 'complete' THEN 1 ELSE 0 END), 0) AS completed,
                 COALESCE(SUM(CASE WHEN state = 'cancelled' THEN 1 ELSE 0 END), 0) AS cancelled",
                [$nowUtc, $nowUtc]
            )
            ->first();

        $siteVisitStatuses = [
            ['label' => 'Upcoming', 'tone' => 'info', 'count' => (int) ($visitStats->upcoming ?? 0), 'state' => 'upcoming'],
            ['label' => 'Overdue', 'tone' => 'danger', 'count' => (int) ($visitStats->overdue ?? 0), 'state' => 'overdue'],
            ['label' => 'Rescheduled', 'tone' => 'warning', 'count' => (int) ($visitStats->rescheduled ?? 0), 'state' => 'rescheduled'],
            ['label' => 'Completed', 'tone' => 'success', 'count' => (int) ($visitStats->completed ?? 0), 'state' => 'complete'],
            ['label' => 'Cancelled', 'tone' => 'neutral', 'count' => (int) ($visitStats->cancelled ?? 0), 'state' => 'cancelled'],
        ];

        return view('workspace.live.statuses', $this->panel($request) + [
            'statuses' => $statuses,
            'siteVisitStatuses' => $siteVisitStatuses,
            'customVisitStatuses' => $visitStatuses->withVisitCounts(),
        ]);
    }

    public function storeVisitStatus(Request $request, SiteVisitStatuses $visitStatuses): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::ManageCompany->value);
        $input = $request->validate([
            'visit_status_name' => ['required', 'string', 'max:64'],
            'counts_as' => ['required', Rule::in(array_keys(SiteVisitStatuses::STATES))],
            'tenant_id' => ['prohibited'],
        ]);
        try {
            $visitStatuses->create($input['visit_status_name'], $input['counts_as']);
        } catch (PlanConflict $conflict) {
            if ($request->expectsJson() || $request->is('api/*')) {
                throw $conflict;
            }
            throw ValidationException::withMessages(['visit_status_name' => $conflict->getMessage()]);
        }

        return $request->expectsJson() || $request->is('api/*')
            ? response()->json(['created' => true], 201)
            : redirect()->route('workspace.lead-statuses.index')->with('status', 'Site visit status added.');
    }

    public function destroyVisitStatus(Request $request, string $status, SiteVisitStatuses $visitStatuses): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::ManageCompany->value);
        $visitStatuses->delete($status);

        return $request->expectsJson() || $request->is('api/*')
            ? response()->json(['deleted' => true])
            : redirect()->route('workspace.lead-statuses.index')->with('status', 'Site visit status removed.');
    }

    public function integrations(Request $request, string $section, LeadForms $forms, SmtpQuotationTransport $mail, VerifyLoginCaptcha $captcha): View
    {
        Gate::authorize(Permission::ManageCompany->value);
        $normalized = match ($section) {
            'widgets' => 'marketing',
            'smtp-email' => 'email-settings',
            'captcha-security' => 'captcha-settings',
            default => $section,
        };
        $data = match ($normalized) {
            'marketing' => ['title' => 'Widget integrations', 'forms' => $forms->owned()->where('form.kind', 'lead')->orderBy('version.title')->paginate(PerPage::resolve(20, $request))->withQueryString()],
            'email-settings' => ['title' => 'SMTP & Transactional Email', 'mailReady' => $mail->ready()],
            'captcha-settings' => ['title' => 'reCAPTCHA & Security', 'captchaProvider' => $captcha->forPanel(Panel::Workspace)['captcha_provider'] ?? null],
            default => abort(404),
        };

        return view('workspace.live.integrations', $this->panel($request) + $data + ['section' => $normalized]);
    }

    public function reports(Request $request, BoqWorkspace $workspace, CostingEngine $engine, TenantContext $context): View
    {
        Gate::authorize(Permission::EditBoq->value);
        $filters = $request->validate([
            'page' => ['nullable', 'integer', 'between:1,10000'],
            'scope' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
            'quotation' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
            'quotation_page' => ['nullable', 'integer', 'between:1,10000'],
        ]);
        $tenantId = $context->id();
        $selectedQuoteRow = null;
        if (isset($filters['quotation'])) {
            // A BOQ Maker reads the cost report only of the leads given to them.
            $selectedQuoteRow = FriendlyUrl::where(app(BoqQuotations::class)->query(), $filters['quotation'])->firstOrFail();
        }

        $selectedScopeRow = null;
        if ($selectedQuoteRow !== null) {
            $selectedScopeRow = $workspace->scopes()->where('boq_templates.id', $selectedQuoteRow->template_id)->first();
        } elseif (isset($filters['scope'])) {
            $selectedScopeRow = FriendlyUrl::where($workspace->scopes(), $filters['scope'], 'boq_templates')->firstOrFail();
        }

        $selectedScope = ($selectedQuoteRow === null && $selectedScopeRow !== null)
            ? FriendlyUrl::ref($selectedScopeRow->url_reference ?? null, $selectedScopeRow->public_id, $selectedScopeRow->name)
            : null;
        $selectedQuotation = $selectedQuoteRow === null
            ? null
            : FriendlyUrl::quote($selectedQuoteRow->public_id, $selectedQuoteRow->number);

        $allScopes = $workspace->scopes()
            ->leftJoin('leads as lead', fn ($j) => $j->on('lead.id', '=', 'boq_templates.lead_id')->on('lead.tenant_id', '=', 'boq_templates.tenant_id'))
            ->when($selectedScopeRow !== null, fn ($q) => $q->orderByRaw('boq_templates.id = ? DESC', [$selectedScopeRow->id]))
            ->latest('boq_templates.id')
            ->limit(100)
            ->get([
                'boq_templates.id',
                'boq_templates.public_id',
                'boq_templates.url_reference',
                'boq_templates.name',
                'lead.name as lead_name',
            ])
            ->map(function (object $s): object {
                $s->friendly_id = FriendlyUrl::ref($s->url_reference ?? null, $s->public_id, $s->name);

                return $s;
            });

        $quoteQuery = app(BoqLeadScope::class)->limit(DB::table('boq_quotations as q'), 'q.lead_id')
            ->join('boq_templates as tpl', fn ($j) => $j->on('tpl.id', '=', 'q.template_id')->on('tpl.tenant_id', '=', 'q.tenant_id'))
            ->leftJoin('leads as lead', fn ($j) => $j->on('lead.id', '=', 'tpl.lead_id')->on('lead.tenant_id', '=', 'tpl.tenant_id'))
            ->where('q.tenant_id', $tenantId);
        $quotePage = (clone $quoteQuery)
            ->leftJoin('boq_workspace_versions as saved', fn ($j) => $j->on('saved.id', '=', 'q.workspace_version_id')
                ->on('saved.tenant_id', '=', 'q.tenant_id')->on('saved.template_id', '=', 'q.template_id'))
            ->when($selectedQuoteRow !== null, fn ($q) => $q->where('q.id', $selectedQuoteRow->id))
            ->when($selectedQuoteRow === null && $selectedScopeRow !== null, fn ($q) => $q->where('q.template_id', $selectedScopeRow->id))
            ->orderByDesc('q.id')
            ->paginate(25, [
                'q.id', 'q.template_id', 'q.public_id', 'q.number', 'q.edition', 'q.status', 'q.is_final',
                'q.grand_total_minor', 'q.snapshot', 'q.created_at', 'saved.snapshot as internal_snapshot',
                'tpl.public_id as scope_public_id', 'tpl.url_reference as scope_url_reference', 'tpl.name as boq_name', 'lead.name as lead_name',
            ], 'quotation_page', $selectedQuoteRow === null ? null : 1)
            ->withQueryString();

        $allQuotationsDropdown = (clone $quoteQuery)
            ->when($selectedQuoteRow !== null, fn ($q) => $q->orderByRaw('q.id = ? DESC', [$selectedQuoteRow->id]))
            ->orderByDesc('q.id')->limit(100)
            ->get(['q.public_id', 'q.number', 'q.edition', 'q.status', 'tpl.name as boq_name', 'lead.name as lead_name'])
            ->map(function (object $quote): object {
                $quote->dropdown_id = FriendlyUrl::quote($quote->public_id, $quote->number);

                return $quote;
            });

        $baseScopes = $workspace->scopes()
            ->leftJoin('leads as lead', fn ($j) => $j->on('lead.id', '=', 'boq_templates.lead_id')->on('lead.tenant_id', '=', 'boq_templates.tenant_id'))
            ->when($selectedScopeRow !== null, fn ($q) => $q->where('boq_templates.id', $selectedScopeRow->id));

        $rows = (clone $baseScopes)
            ->select([
                'boq_templates.id',
                'boq_templates.public_id',
                'boq_templates.url_reference',
                'boq_templates.name',
                'boq_templates.status',
                'boq_templates.budget_minor',
                'boq_templates.additional_charge_minor',
                'boq_templates.charge_tax_bps',
                'boq_templates.revision',
                'boq_templates.updated_at',
                'lead.public_id as lead_public_id',
                'lead.url_reference as lead_url_reference',
                'lead.name as lead_name',
            ])
            ->latest('boq_templates.id')
            ->paginate(PerPage::resolve(25, $request))
            ->withQueryString();

        $evaluatedScopes = $rows->getCollection()->keyBy('id');
        $scopeIds = $selectedQuoteRow === null ? $evaluatedScopes->keys()->all() : [];

        $groupsByScope = $scopeIds === [] ? collect() : DB::table('boq_template_groups')
            ->where('tenant_id', $tenantId)
            ->whereIn('template_id', $scopeIds)
            ->orderByRaw('parent_id IS NOT NULL')
            ->orderBy('position')
            ->orderBy('id')
            ->get(['id', 'template_id', 'parent_id', 'name'])
            ->groupBy('template_id');

        $linesByScope = $scopeIds === [] ? collect() : DB::table('boq_template_lines as line')
            ->leftJoin('boq_line_calculations as calc', function ($j): void {
                $j->on('calc.id', '=', 'line.current_calculation_id')
                    ->on('calc.tenant_id', '=', 'line.tenant_id');
            })
            ->leftJoin('boq_catalogue_item_versions as rate', function ($j): void {
                $j->on('rate.id', '=', 'line.catalogue_version_id')
                    ->on('rate.tenant_id', '=', 'line.tenant_id');
            })
            ->leftJoin('boq_catalogue_items as item', function ($j): void {
                $j->on('item.id', '=', 'rate.catalogue_item_id')
                    ->on('item.tenant_id', '=', 'rate.tenant_id');
            })
            ->leftJoin('boq_categories as trade', function ($j): void {
                $j->on('trade.id', '=', 'item.category_id')
                    ->on('trade.tenant_id', '=', 'item.tenant_id');
            })
            ->where('line.tenant_id', $tenantId)
            ->whereIn('line.template_id', $scopeIds)
            ->whereNull('line.archived_at')
            ->where('line.included', true)
            ->get([
                'line.template_id',
                'line.group_id',
                'line.details',
                'calc.result',
                'trade.name as trade_name',
            ])
            ->groupBy('template_id');

        $currentDate = DisplayTime::now()->toDateString();
        $quotationsByScope = $scopeIds === [] ? collect() : DB::table('boq_quotations')
            ->where('tenant_id', $tenantId)
            ->whereIn('template_id', $scopeIds)
            ->where(fn ($q) => $q->where('status', 'accepted')->orWhere(fn ($sent) => $sent->where('status', 'sent')
                ->where(fn ($expiry) => $expiry->whereNull('snapshot->quote_valid_until')->orWhere('snapshot->quote_valid_until', '')
                    ->orWhere('snapshot->quote_valid_until', '>=', $currentDate))))
            ->select(['template_id', 'grand_total_minor'])
            ->selectRaw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(snapshot, '$.totals.tax_minor')), 0) + COALESCE(JSON_UNQUOTE(JSON_EXTRACT(snapshot, '$.totals.charge_tax_minor')), 0) AS tax_minor")
            ->orderByRaw("status = 'accepted' DESC")->orderByDesc('sent_at')->orderByDesc('id')
            ->get()->groupBy('template_id');

        $scopeMetrics = [];
        $tradeTotals = [];
        $roomInvestment = [];

        $budgetHealth = [
            'material_minor' => 0,
            'labour_minor' => 0,
            'cost_minor' => 0,
            'boq_pretax_minor' => 0,
            'subtotal_minor' => 0,
            'taxable_minor' => 0,
            'tax_minor' => 0,
            'quoted_minor' => 0,
            'quotation_taxable_minor' => 0,
            'quotation_tax_minor' => 0,
            'quotation_total_minor' => 0,
            'margin_minor' => 0,
            'margin_pct' => 0.0,
            'budget_minor' => 0,
            'within_budget' => 0,
            'over_budget' => 0,
            'saved_count' => $evaluatedScopes->count(),
            'budget_comparison_minor' => 0,
            'budget_provisional' => 0,
            'cost_available' => true,
            'active_quotes_count' => 0,
            'accepted_quotes_minor' => 0,
        ];

        foreach ($selectedQuoteRow === null ? $evaluatedScopes : [] as $scopeId => $scope) {

            $scopeGroups = $groupsByScope->get($scopeId, collect());
            $groupsById = $scopeGroups->keyBy('id');
            $roomStats = [];
            foreach ($scopeGroups as $grp) {
                if ($grp->parent_id === null) {
                    $roomStats[$grp->id] = [
                        'name' => (string) $grp->name,
                        'items_count' => 0,
                        'cost_minor' => 0,
                        'taxable_minor' => 0,
                        'total_minor' => 0,
                    ];
                }
            }

            $totals = [
                'items_count' => 0,
                'calculated_count' => 0,
                'material_minor' => 0,
                'labour_minor' => 0,
                'cost_minor' => 0,
                'subtotal_minor' => 0,
                'taxable_minor' => 0,
                'tax_minor' => 0,
                'total_minor' => 0,
                'margin_minor' => 0,
            ];

            foreach ($linesByScope->get($scopeId, collect()) as $line) {
                $totals['items_count']++;
                $res = is_string($line->result ?? null) && $line->result !== ''
                    ? json_decode($line->result, true)
                    : null;
                if (! is_array($res)) {
                    continue;
                }
                $totals['calculated_count']++;
                $mat = (int) ($res['material_cost_minor'] ?? 0);
                $lab = (int) ($res['labour_cost_minor'] ?? 0);
                $cost = (int) ($res['cost_minor'] ?? ($mat + $lab));
                $sub = (int) ($res['subtotal_minor'] ?? 0);
                $taxable = (int) ($res['taxable_minor'] ?? $sub);
                $tax = (int) ($res['tax_minor'] ?? 0);
                $tot = (int) ($res['total_minor'] ?? ($taxable + $tax));
                $margin = (int) ($res['margin_minor'] ?? ($taxable - $cost));

                $totals['material_minor'] += $mat;
                $totals['labour_minor'] += $lab;
                $totals['cost_minor'] += $cost;
                $totals['subtotal_minor'] += $sub;
                $totals['taxable_minor'] += $taxable;
                $totals['tax_minor'] += $tax;
                $totals['total_minor'] += $tot;
                $totals['margin_minor'] += $margin;

                // Roll up to top-level room (parent_id === null)
                $cursor = $groupsById->get($line->group_id);
                $guard = 0;
                while ($cursor !== null && $cursor->parent_id !== null && $guard < 10) {
                    $cursor = $groupsById->get($cursor->parent_id);
                    $guard++;
                }
                if ($cursor !== null && isset($roomStats[$cursor->id])) {
                    $roomStats[$cursor->id]['items_count']++;
                    $roomStats[$cursor->id]['cost_minor'] += $cost;
                    $roomStats[$cursor->id]['taxable_minor'] += $taxable;
                    $roomStats[$cursor->id]['total_minor'] += $tot;
                }

                $details = is_string($line->details ?? null) && $line->details !== ''
                    ? (json_decode($line->details, true) ?: [])
                    : [];
                $tradeLabel = trim((string) (($details['classification']['trade'] ?? null) ?: ($line->trade_name ?? 'General Interior Works')));
                if ($tradeLabel === '') {
                    $tradeLabel = 'General Interior Works';
                }
                if (! isset($tradeTotals[$tradeLabel])) {
                    $tradeTotals[$tradeLabel] = [
                        'trade' => $tradeLabel,
                        'items_count' => 0,
                        'material_minor' => 0,
                        'labour_minor' => 0,
                        'cost_minor' => 0,
                        'total_minor' => 0,
                    ];
                }
                $tradeTotals[$tradeLabel]['items_count']++;
                $tradeTotals[$tradeLabel]['material_minor'] += $mat;
                $tradeTotals[$tradeLabel]['labour_minor'] += $lab;
                $tradeTotals[$tradeLabel]['cost_minor'] += $cost;
                $tradeTotals[$tradeLabel]['total_minor'] += $sub;
            }

            $addCharge = (int) ($scope->additional_charge_minor ?? 0);
            $chargeTax = 0;
            if ($addCharge > 0) {
                $chargeRes = $engine->calculate(
                    ['method' => 'manual', 'rows' => [['Q' => '1']], 'tax_percent' => bcdiv((string) ($scope->charge_tax_bps ?? 0), '100', 2)],
                    ['code' => 'nos', 'name' => 'Charge', 'measurement_type' => 'count'],
                    ['material_rate_minor' => $addCharge, 'labour_rate_minor' => 0]
                );
                $chargeTax = (int) $chargeRes['tax_minor'];
            }
            $grandTotal = $totals['total_minor'] + $addCharge + $chargeTax;
            $taxTotal = $totals['tax_minor'] + $chargeTax;
            $revenueBase = $totals['taxable_minor'] + $addCharge;
            $margin = $revenueBase - $totals['cost_minor'];
            $marginPct = $revenueBase > 0 ? round(($margin / $revenueBase) * 100, 1) : 0.0;
            $budget = (int) ($scope->budget_minor ?? 0);

            $currentQuote = $quotationsByScope->get($scopeId)?->first();
            $friendlyScope = FriendlyUrl::ref($scope->url_reference ?? null, $scope->public_id, $scope->name);
            $friendlyLead = $scope->lead_url_reference ?: ($scope->lead_public_id ? FriendlyUrl::id($scope->lead_public_id, $scope->lead_name) : null);
            $incomplete = $totals['items_count'] === 0 || $totals['calculated_count'] < $totals['items_count'];

            $scopeMetrics[$scopeId] = [
                'friendly_scope' => $friendlyScope,
                'friendly_lead' => $friendlyLead,
                'lead_name' => (string) ($scope->lead_name ?? 'Workspace Lead'),
                'items_count' => $totals['items_count'],
                'calculated_count' => $totals['calculated_count'],
                'rooms_count' => count($roomStats),
                'material_minor' => $totals['material_minor'],
                'labour_minor' => $totals['labour_minor'],
                'cost_minor' => $totals['cost_minor'],
                'boq_pretax_minor' => $revenueBase,
                'taxable_minor' => $revenueBase,
                'tax_minor' => $taxTotal,
                'grand_total_minor' => $grandTotal,
                'margin_minor' => $margin,
                'margin_pct' => $marginPct,
                'budget_minor' => $budget,
                'provisional' => $incomplete,
            ];

            $budgetHealth['material_minor'] += $totals['material_minor'];
            $budgetHealth['labour_minor'] += $totals['labour_minor'];
            $budgetHealth['cost_minor'] += $totals['cost_minor'];
            $budgetHealth['boq_pretax_minor'] += $revenueBase;
            $budgetHealth['subtotal_minor'] += $totals['subtotal_minor'];
            $budgetHealth['taxable_minor'] += $revenueBase;
            $budgetHealth['tax_minor'] += $taxTotal;
            $budgetHealth['quoted_minor'] += $grandTotal;
            $budgetHealth['margin_minor'] += $margin;
            $budgetHealth['budget_minor'] += $budget;
            if ($currentQuote !== null) {
                $budgetHealth['active_quotes_count']++;
                $budgetHealth['quotation_total_minor'] += (int) $currentQuote->grand_total_minor;
                $budgetHealth['quotation_tax_minor'] += (int) $currentQuote->tax_minor;
            }

            if ($budget > 0) {
                $budgetHealth['budget_comparison_minor'] += $grandTotal;
                if ($incomplete) {
                    $budgetHealth['budget_provisional']++;
                } elseif ($grandTotal > $budget) {
                    $budgetHealth['over_budget']++;
                } else {
                    $budgetHealth['within_budget']++;
                }
            }

            $scopeRoomBase = max(1, array_sum(array_column($roomStats, 'taxable_minor')));
            foreach ($roomStats as $rStat) {
                if ($rStat['items_count'] === 0 && $rStat['total_minor'] === 0) {
                    continue;
                }
                $roomMargin = $rStat['taxable_minor'] - $rStat['cost_minor'];
                $roomMarginPct = $rStat['taxable_minor'] > 0 ? round(($roomMargin / $rStat['taxable_minor']) * 100, 1) : 0.0;
                $roomInvestment[] = [
                    'boq' => (string) $scope->name,
                    'lead' => (string) ($scope->lead_name ?? ''),
                    'scope' => $friendlyScope,
                    'room' => $rStat['name'],
                    'items_count' => $rStat['items_count'],
                    'cost_minor' => $rStat['cost_minor'],
                    'boq_minor' => $rStat['taxable_minor'],
                    'tax_minor' => max(0, $rStat['total_minor'] - $rStat['taxable_minor']),
                    'total_minor' => $rStat['total_minor'],
                    'margin_minor' => $roomMargin,
                    'margin_pct' => $roomMarginPct,
                    'share_pct' => $rStat['taxable_minor'] > 0 ? (int) round(($rStat['taxable_minor'] / $scopeRoomBase) * 100) : 0,
                ];
            }
        }

        $quotationRows = [];
        foreach ($quotePage as $qRow) {
            $snap = json_decode((string) $qRow->snapshot, true) ?: [];
            $saved = json_decode((string) $qRow->internal_snapshot, true) ?: [];
            $quoteTotals = $snap['totals'] ?? [];
            $savedTotals = $saved['totals'] ?? [];
            $costAvailable = array_key_exists('cost_minor', $savedTotals);
            $qMat = (int) ($savedTotals['material_cost_minor'] ?? 0);
            $qLab = (int) ($savedTotals['labour_cost_minor'] ?? 0);
            $qCost = (int) ($savedTotals['cost_minor'] ?? 0);
            $qTaxable = (int) ($quoteTotals['taxable_minor'] ?? $quoteTotals['subtotal_minor'] ?? 0) + (int) ($quoteTotals['additional_charge_minor'] ?? 0);
            $qTax = (int) ($quoteTotals['tax_minor'] ?? 0) + (int) ($quoteTotals['charge_tax_minor'] ?? 0);
            $qGrand = (int) ($quoteTotals['grand_total_minor'] ?? $qRow->grand_total_minor);
            $qMargin = $costAvailable ? $qTaxable - $qCost : 0;
            $friendlyScope = FriendlyUrl::ref($qRow->scope_url_reference ?? null, $qRow->scope_public_id, $qRow->boq_name);

            $quotationRows[] = [
                'number' => $qRow->number, 'edition' => (int) $qRow->edition, 'status' => $qRow->status,
                'boq_name' => $qRow->boq_name, 'lead_name' => $qRow->lead_name ?? 'Lead',
                'friendly_quote' => FriendlyUrl::quote($qRow->public_id, $qRow->number),
                'report_quote' => FriendlyUrl::quote($qRow->public_id, $qRow->number),
                'material_minor' => $qMat, 'labour_minor' => $qLab, 'cost_minor' => $qCost,
                'taxable_minor' => $qTaxable, 'tax_minor' => $qTax, 'grand_total_minor' => $qGrand,
                'margin_minor' => $qMargin, 'margin_pct' => $qTaxable > 0 ? round($qMargin * 100 / $qTaxable, 1) : 0.0,
                'cost_available' => $costAvailable,
            ];

            if ($selectedQuoteRow === null) {
                continue;
            }

            $budgetHealth = array_replace($budgetHealth, [
                'cost_available' => $costAvailable,
                'saved_count' => 1, 'material_minor' => $qMat, 'labour_minor' => $qLab, 'cost_minor' => $qCost,
                'boq_pretax_minor' => $qTaxable, 'taxable_minor' => $qTaxable, 'tax_minor' => $qTax,
                'quoted_minor' => $qGrand, 'margin_minor' => $qMargin, 'budget_minor' => (int) ($savedTotals['budget_minor'] ?? 0),
                'budget_comparison_minor' => $qGrand, 'budget_provisional' => $costAvailable ? 0 : 1,
                'active_quotes_count' => 1, 'quotation_tax_minor' => $qTax, 'quotation_total_minor' => $qGrand,
            ]);
            $groups = collect($saved['groups'] ?? [])->keyBy('group');
            $rooms = [];
            foreach ($saved['lines'] ?? [] as $line) {
                if (! ($line['included'] ?? false) || ! is_array($line['result'] ?? null)) {
                    continue;
                }
                $result = $line['result'];
                $trade = trim((string) ($line['trade'] ?? '')) ?: 'Unclassified on saved version';
                $tradeTotals[$trade] ??= ['trade' => $trade, 'items_count' => 0, 'material_minor' => 0,
                    'labour_minor' => 0, 'cost_minor' => 0, 'total_minor' => 0];
                $tradeTotals[$trade]['items_count']++;
                $tradeTotals[$trade]['material_minor'] += (int) ($result['material_cost_minor'] ?? 0);
                $tradeTotals[$trade]['labour_minor'] += (int) ($result['labour_cost_minor'] ?? 0);
                $tradeTotals[$trade]['cost_minor'] += (int) ($result['cost_minor'] ?? 0);
                $tradeTotals[$trade]['total_minor'] += (int) ($result['subtotal_minor'] ?? 0);

                $group = $groups->get($line['group'] ?? '');
                for ($depth = 0; $group !== null && ($group['parent'] ?? null) !== null && $depth < 10; $depth++) {
                    $group = $groups->get($group['parent']);
                }
                if ($group === null) {
                    continue;
                }
                $room = $group['group'];
                $rooms[$room] ??= ['boq' => $qRow->boq_name, 'lead' => $qRow->lead_name ?? '', 'scope' => $friendlyScope,
                    'room' => $group['name'], 'items_count' => 0, 'cost_minor' => 0, 'boq_minor' => 0, 'tax_minor' => 0, 'total_minor' => 0];
                $rooms[$room]['items_count']++;
                $rooms[$room]['cost_minor'] += (int) ($result['cost_minor'] ?? 0);
                $rooms[$room]['boq_minor'] += (int) ($result['taxable_minor'] ?? 0);
                $rooms[$room]['tax_minor'] += (int) ($result['tax_minor'] ?? 0);
                $rooms[$room]['total_minor'] += (int) ($result['total_minor'] ?? 0);
            }

            foreach ($rooms as $room) {
                $margin = $room['boq_minor'] - $room['cost_minor'];
                $roomInvestment[] = $room + [
                    'margin_minor' => $margin,
                    'margin_pct' => $room['boq_minor'] > 0 ? round($margin * 100 / $room['boq_minor'], 1) : 0.0,
                    'share_pct' => $qTaxable > 0 ? (int) round($room['boq_minor'] * 100 / $qTaxable) : 0,
                ];
            }
        }

        if ($budgetHealth['taxable_minor'] > 0) {
            $budgetHealth['margin_pct'] = round(($budgetHealth['margin_minor'] / $budgetHealth['taxable_minor']) * 100, 1);
        }

        usort($roomInvestment, fn (array $a, array $b) => $b['total_minor'] <=> $a['total_minor']);
        $roomInvestment = array_slice($roomInvestment, 0, 25);

        $tradeList = array_values($tradeTotals);
        usort($tradeList, fn (array $a, array $b) => $b['total_minor'] <=> $a['total_minor']);
        $tradeList = array_slice($tradeList, 0, 12);
        $tradeSum = max(1, array_sum(array_column($tradeList, 'total_minor')));
        $tradeDistribution = array_map(fn (array $r) => $r + [
            'share_pct' => $r['total_minor'] > 0 ? (int) round(($r['total_minor'] / $tradeSum) * 100) : 0,
        ], $tradeList);

        return view('workspace.live.reports', $this->panel($request) + [
            'rows' => $rows,
            'scopeMetrics' => $scopeMetrics,
            'quotationRows' => $quotationRows,
            'quotationPage' => $quotePage,
            'allScopes' => $allScopes,
            'allQuotations' => $allQuotationsDropdown,
            'selectedScope' => $selectedScope,
            'selectedQuotation' => $selectedQuotation,
            'selectedScopeName' => $selectedQuoteRow !== null
                ? ($selectedQuoteRow->number.' (V'.$selectedQuoteRow->edition.')')
                : $selectedScopeRow?->name,
            'budgetHealth' => $budgetHealth,
            'tradeDistribution' => $tradeDistribution,
            'roomInvestment' => $roomInvestment,
        ]);
    }

    public function help(Request $request, TenantContext $tenant): View
    {
        Gate::authorize(Permission::ReadWorkspace->value);
        $tenantId = $tenant->id();
        $canChat = Gate::allows(Permission::ManageCompany->value);
        $openChats = 0;
        $unreadReplies = 0;

        if ($canChat) {
            $actorId = (int) $request->user()->id;
            $openChats = DB::table('support_tickets')
                ->where('tenant_id', $tenantId)
                ->where('state', 'open')
                ->count();

            $unreadReplies = (int) DB::table('support_messages as m')
                ->join('support_tickets as t', function ($join): void {
                    $join->on('t.id', '=', 'm.ticket_id')
                        ->on('t.tenant_id', '=', 'm.tenant_id');
                })
                ->leftJoin('support_reads as r', function ($join) use ($actorId): void {
                    $join->on('r.ticket_id', '=', 'm.ticket_id')
                        ->where('r.panel', '=', Panel::Workspace->value)
                        ->where('r.actor_id', '=', $actorId);
                })
                ->where('m.tenant_id', $tenantId)
                ->whereNotNull('m.platform_user_id')
                ->whereRaw('m.id > COALESCE(r.last_message_id, 0)')
                ->count();
        }

        // Only the screens in this user's own sidebar, and only what the studio's plan includes.
        $role = (string) ($request->attributes->get('membership')->role ?? '');
        $knowledge = KnowledgeBase::for(
            app(UiCatalogue::class)->groups(Panel::Workspace, $role),
            IntegrationPlan::activePlanVersion($tenantId),
        );

        return view('workspace.live.help', $this->panel($request) + [
            'canChat' => $canChat,
            'openChats' => $openChats,
            'unreadReplies' => $unreadReplies,
            'guides' => $knowledge['guides'],
            'faqs' => $knowledge['faqs'],
        ]);
    }

    private function panel(Request $request): array
    {
        return ['panel' => Panel::Workspace, 'account' => $request->user()];
    }
}
