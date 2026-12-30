<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadSource;
use App\Domain\Crm\LeadWork;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Support\AnalyticsDemo;
use App\Support\AnalyticsSpreadsheet;
use App\Support\DisplayTime;
use App\Support\WorkScheduleClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class AnalyticsController extends Controller
{
    private const ZONE = 'Asia/Kolkata';

    public const PERIODS = [
        'today' => 'Today', 'yesterday' => 'Yesterday', '7d' => 'Last 7 days', '30d' => 'Last 30 days',
        '90d' => 'Last 90 days', 'month' => 'This month', 'previous' => 'Last month', 'all' => 'All time', 'custom' => 'Custom',
    ];

    public function index(Request $request, TenantContext $context, LeadDirectory $directory, LeadWork $work)
    {
        Gate::authorize(Permission::EditLeads->value);
        $member = $request->attributes->get('membership');
        $memberId = (int) ($member->membership_id ?? 0);
        abort_unless($memberId > 0, 403);
        $tenantId = $context->id();
        // Team-wide reports are for the owner only; everyone else sees their own numbers.
        $teamAllowed = $member->role === 'owner';
        $filters = $this->filters($request, $tenantId, $memberId);
        if ($request->boolean('demo')) {
            abort_unless(app()->isLocal() && $teamAllowed, 404);
            abort_if(isset($filters['export']), 404);
            $filters = array_intersect_key($filters, array_flip([
                'period', 'from', 'to', 'grain', 'view', 'stage', 'source', 'property',
                'stage_mode', 'outreach_mode', 'series', 'dimension', 'columns', 'measure',
            ]));
            $filters['view'] = $filters['view'] === 'export' ? 'executive' : $filters['view'];
            [$from, $to] = $this->period($filters);

            return view('workspace.analytics.index', [
                'panel' => Panel::Workspace, 'account' => $request->user(), 'workspace' => 'Large-data demo',
                'filters' => $filters + ['demo' => '1'], 'from' => $from, 'to' => $to,
                'teamAllowed' => true, 'team' => true, 'demo' => true,
            ] + AnalyticsDemo::data($filters, $from, $to));
        }

        $exporting = isset($filters['export']);
        $complete = $exporting && ($filters['export_scope'] ?? 'filtered') === 'complete';
        if ($complete) {
            $filters = array_intersect_key($filters, array_flip(['scope', 'export', 'export_scope', 'section', 'grain', 'dimension', 'columns', 'measure']));
            $filters['period'] = 'all';
        }
        $team = $teamAllowed && ($filters['scope'] ?? 'team') === 'team';
        $filters['scope'] = $team ? 'team' : 'mine';
        if (! $team) {
            unset($filters['user'], $filters['role'], $filters['member_status']);
        }

        [$from, $to] = $this->period($filters);
        $base = $directory->list(array_filter([
            'status' => $filters['stage'] ?? null,
            'source' => $filters['source'] ?? null,
            'search' => $filters['search'] ?? null,
        ]), includeArchived: true)->reorder()
            ->when(! $team, fn ($q) => $q->where('lead.assignee_id', $memberId))
            ->when($filters['user'] ?? null, fn ($q, $user) => $user === 'unassigned' ? $q->whereNull('lead.assignee_id') : $q->where('assigned_member.public_id', $user))
            ->when($filters['role'] ?? null, fn ($q, $role) => $q->where('assigned_member.role', $role))
            ->when($filters['member_status'] ?? null, fn ($q, $status) => $q->where('assigned_member.status', $status))
            ->when($filters['qualification'] ?? null, fn ($q, $stage) => $q->where('status.stage', $stage))
            ->when($filters['property'] ?? null, fn ($q, $property) => $q->where('lead.intake->property_type', $property))
            ->when($filters['product'] ?? null, fn ($q, $product) => $q->where('lead.intake->service', $product));
        if (! empty($filters['rule_value'])) {
            $column = match ($filters['rule_field'] ?? '') {
                'city' => 'lead.intake->city',
                'campaign' => 'lead.campaign_id',
                'service' => 'lead.intake->service',
                default => 'lead.name',
            };
            $base->where($column, $filters['rule_value']);
        }
        $visibleIds = (clone $base)->select('lead.id');
        $liveLeadIds = (clone $visibleIds)->whereNull('lead.archived_at');
        $now = CarbonImmutable::now(self::ZONE);
        $through = $to && $to->lt($now->startOfDay()) ? $to->addDay()->utc() : $now->addSecond()->utc();
        $cohort = $this->dateRange(clone $base, 'lead.created_at', $from, $to)->where('lead.created_at', '<', $through)
            ->leftJoin('lead_conversions as booking', function ($join) use ($through): void {
                $join->on('booking.tenant_id', '=', 'lead.tenant_id')->on('booking.lead_id', '=', 'lead.id')->where('booking.created_at', '<', $through);
            })
            ->leftJoin('boq_quotations as quote', function ($join): void {
                $join->on('quote.tenant_id', '=', 'booking.tenant_id')->on('quote.id', '=', 'booking.quotation_id');
            });
        $activeCohort = 'booking.id IS NULL AND lead.archived_at IS NULL';
        $metrics = "COUNT(*) AS total, SUM(status.stage = 'new' AND $activeCohort) AS new_count,
            SUM(status.stage = 'qualified' AND $activeCohort) AS qualified, SUM(booking.id IS NOT NULL) AS won,
            SUM(lead.archived_at IS NOT NULL AND status.stage <> 'closed' AND booking.id IS NULL) AS archived,
            SUM(status.stage = 'closed' AND booking.id IS NULL) AS closed,
            SUM(COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(quote.snapshot, '$.totals.grand_total_minor')) AS UNSIGNED), 0)) AS booked_minor";
        $pipeline = "SUM(CASE WHEN status.stage <> 'closed' AND $activeCohort THEN COALESCE(
            (SELECT CAST(JSON_UNQUOTE(JSON_EXTRACT(q.snapshot, '$.totals.grand_total_minor')) AS UNSIGNED)
             FROM boq_quotations q WHERE q.tenant_id = lead.tenant_id AND q.lead_id = lead.id AND q.status = 'sent'
             AND q.sent_at < ? AND (NULLIF(JSON_UNQUOTE(JSON_EXTRACT(q.snapshot, '$.quote_valid_until')), '') IS NULL OR JSON_UNQUOTE(JSON_EXTRACT(q.snapshot, '$.quote_valid_until')) >= ?)
             AND NOT EXISTS (SELECT 1 FROM boq_quotations pending WHERE pending.tenant_id = q.tenant_id AND pending.lead_id = q.lead_id
                 AND pending.status = 'accepted' AND pending.is_final = 1 AND pending.finalized_at < ?)
             ORDER BY q.sent_at DESC, q.id DESC LIMIT 1), 0) ELSE 0 END) AS pipeline_minor";
        $pending = "SUM(CASE WHEN booking.id IS NULL THEN COALESCE(
            (SELECT CAST(JSON_UNQUOTE(JSON_EXTRACT(q.snapshot, '$.totals.grand_total_minor')) AS UNSIGNED)
             FROM boq_quotations q WHERE q.tenant_id = lead.tenant_id AND q.lead_id = lead.id AND q.status = 'accepted'
             AND q.is_final = 1 AND q.finalized_at < ? ORDER BY q.finalized_at DESC, q.id DESC LIMIT 1), 0)
             ELSE 0 END) AS pending_minor";
        $metrics .= ', '.$pipeline.', '.$pending;
        $metricBindings = [$through, DisplayTime::now()->toDateString(), $through, $through];
        $totals = (clone $cohort)->select([])->selectRaw($metrics, $metricBindings)->first();
        $eventScope = ' AND e.created_at < ?'.($team ? '' : ' AND e.user_id = ?');
        $eventBindings = $team ? [$through] : [$through, $request->user()->id];
        $visitScope = $team ? '' : ' AND t.assignee_id = ?';
        $visitBindings = $team ? [$through] : [$through, $memberId];
        $milestones = (clone $cohort)->select([])->selectRaw(
            "SUM(EXISTS(SELECT 1 FROM lead_activity AS e WHERE e.tenant_id = lead.tenant_id AND e.lead_id = lead.id
                AND e.kind = 'lead.call'$eventScope AND (JSON_UNQUOTE(JSON_EXTRACT(e.details, '$.connection')) = 'Connected' OR
                (JSON_UNQUOTE(JSON_EXTRACT(e.details, '$.connection')) IS NULL AND JSON_UNQUOTE(JSON_EXTRACT(e.details, '$.outcome')) IN ('connected', 'callback_requested'))))) AS contacted,
             SUM(EXISTS(SELECT 1 FROM lead_tasks AS t WHERE t.tenant_id = lead.tenant_id AND t.lead_id = lead.id
                AND t.kind = 'site_visit' AND t.state = 'complete' AND t.finished_at < ?$visitScope)) AS visited,
             SUM(EXISTS(SELECT 1 FROM boq_quotations AS q WHERE q.tenant_id = lead.tenant_id AND q.lead_id = lead.id
                AND q.sent_at < ?)) AS proposal,
             SUM(NOT EXISTS(SELECT 1 FROM lead_activity AS e WHERE e.tenant_id = lead.tenant_id AND e.lead_id = lead.id
                AND e.kind = 'lead.call'$eventScope)) AS untouched",
            [...$eventBindings, ...$visitBindings, $through, ...$eventBindings]
        )->first();
        $source = (clone $cohort)->select('lead.source as key')->selectRaw('COUNT(*) AS total')
            ->groupBy('lead.source')->orderByDesc('total')->get();
        $stageKey = 'CASE WHEN booking.id IS NOT NULL THEN NULL ELSE status.public_id END';
        $stageLabel = "CASE WHEN booking.id IS NOT NULL THEN 'Booked' ELSE status.name END";
        $stage = (clone $cohort)->select([])->selectRaw("$stageKey AS `key`, $stageLabel AS label, COUNT(*) AS total")
            ->groupByRaw("$stageKey, $stageLabel")->orderByDesc('total')->get();
        $propertyExpr = "COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(lead.intake, '$.property_type')), ''), 'None')";
        $matrixField = match ($filters['dimension'] ?? 'property_type') {
            'city' => "JSON_UNQUOTE(JSON_EXTRACT(lead.intake, '$.city'))",
            'service' => "JSON_UNQUOTE(JSON_EXTRACT(lead.intake, '$.service'))",
            default => "JSON_UNQUOTE(JSON_EXTRACT(lead.intake, '$.property_type'))",
        };
        $matrixColumn = ($filters['columns'] ?? 'stage') === 'source' ? 'lead.source' : $stageLabel;
        $measure = match ($filters['measure'] ?? 'leads') {
            'won' => 'SUM(booking.id IS NOT NULL)',
            'closed' => "SUM(status.stage = 'closed' AND booking.id IS NULL)",
            'value' => "SUM(COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(quote.snapshot, '$.totals.grand_total_minor')) AS UNSIGNED), 0))",
            default => 'COUNT(*)',
        };
        $matrix = (clone $cohort)->select([])->selectRaw("$matrixColumn AS stage, COALESCE(NULLIF($matrixField, ''), 'None') AS property, $measure AS total")
            ->groupBy('property')->groupByRaw($matrixColumn)->orderByDesc('total')->when(! $exporting, fn ($query) => $query->limit(250))->get();
        $fieldBreakdown = DB::query()->fromSub((clone $cohort)->select([])->selectRaw(
            "COALESCE(NULLIF($matrixField, ''), 'None') AS label, booking.id IS NOT NULL AS won,
             status.stage = 'closed' AND booking.id IS NULL AS closed, COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(quote.snapshot, '$.totals.grand_total_minor')) AS UNSIGNED), 0) AS value"
        ), 'intake_values')->select('label')->selectRaw('COUNT(*) AS total, SUM(won) AS won, SUM(closed) AS closed, SUM(value) AS value')
            ->groupBy('label')->orderByDesc('total')->when(! $exporting, fn ($query) => $query->limit(50))->get();
        $property = DB::query()->fromSub((clone $cohort)->select([])->selectRaw($propertyExpr.' AS label'), 'properties')
            ->select('label')->selectRaw('COUNT(*) AS total')->groupBy('label')->orderByDesc('total')->when(! $exporting, fn ($query) => $query->limit(50))->get();
        $users = (clone $cohort)->select('assigned_user.name as name', 'assigned_member.role as role', 'lead.assignee_id', 'assigned_member.user_id')
            ->selectRaw($metrics, $metricBindings)->groupBy('lead.assignee_id', 'assigned_user.name', 'assigned_member.role', 'assigned_member.user_id')->orderByDesc('total')->get();

        $activity = $this->dateRange(DB::table('lead_activity as event')->where('event.tenant_id', $tenantId)
            ->whereIn('event.lead_id', clone $visibleIds)->where('event.created_at', '<', $through)
            ->when(! $team, fn ($q) => $q->where('event.user_id', $request->user()->id)), 'event.created_at', $from, $to);
        $connected = "(JSON_UNQUOTE(JSON_EXTRACT(event.details, '$.connection')) = 'Connected' OR
            (JSON_EXTRACT(event.details, '$.connection') IS NULL AND JSON_UNQUOTE(JSON_EXTRACT(event.details, '$.outcome')) IN ('connected', 'callback_requested')))";
        $calls = (clone $activity)->where('event.kind', 'lead.call');
        $callTotals = (clone $calls)->selectRaw("COUNT(*) AS total, SUM(CASE WHEN $connected THEN 1 ELSE 0 END) AS connected,
                SUM(JSON_UNQUOTE(JSON_EXTRACT(event.details, '$.connection')) = 'Not connected' OR JSON_UNQUOTE(JSON_EXTRACT(event.details, '$.attempt_status')) IN ('not_picked', 'busy') OR JSON_UNQUOTE(JSON_EXTRACT(event.details, '$.outcome')) = 'no_answer') AS unanswered")->first();
        $callsByUser = (clone $calls)->leftJoin('users as caller', 'caller.id', '=', 'event.user_id')
            ->select('event.user_id', 'caller.name')->selectRaw("COUNT(*) AS total, SUM(CASE WHEN $connected THEN 1 ELSE 0 END) AS connected")
            ->groupBy('event.user_id', 'caller.name')->orderByDesc('total')->get();
        $callsById = $callsByUser->keyBy('user_id');
        foreach ($users as $row) {
            $row->calls = (int) ($callsById->get($row->user_id)->total ?? 0);
            $row->connected = (int) ($callsById->get($row->user_id)->connected ?? 0);
        }
        $membersByUser = DB::table('memberships')->where('tenant_id', $tenantId)
            ->whereIn('user_id', $callsByUser->pluck('user_id')->filter())->pluck('role', 'user_id');
        foreach ($callsByUser->whereNotIn('user_id', $users->pluck('user_id')) as $caller) {
            $users->push((object) [
                'name' => $caller->name ?? 'Unknown caller', 'role' => $membersByUser->get($caller->user_id),
                'total' => 0, 'new_count' => 0, 'qualified' => 0, 'won' => 0, 'closed' => 0, 'booked_minor' => 0,
                'pipeline_minor' => 0, 'calls' => (int) $caller->total, 'connected' => (int) $caller->connected,
            ]);
        }
        $outcomes = (clone $calls)->selectRaw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(event.details, '$.attempt_status')), 'Unknown') AS label, COUNT(*) AS total")
            ->groupBy('label')->orderByDesc('total')->get();
        $whatsapp = (clone $activity)->where('event.kind', 'lead.conversation')->where('event.details->channel', 'whatsapp');
        $period = $filters['grain'] ?? 'day';
        $daily = $this->timeline($cohort, $calls, $whatsapp, $period, $from, $to, $exporting);
        $clock = WorkScheduleClock::current();
        $start = $clock->today;
        $end = $clock->tomorrow;
        $afterTomorrow = $clock->dayAfterTomorrow;
        $live = $work->listing()->where('task.state', 'open')->whereIn('task.lead_id', clone $liveLeadIds)
            ->when(! $team, fn ($q) => $q->where('task.assignee_id', $memberId))
            ->select('task.assignee_id', 'assignee.name', 'member.role')
            ->selectRaw(
                'SUM(task.snoozed_until IS NULL OR task.snoozed_until <= ?) AS total,
                SUM(CASE WHEN task.snoozed_until > ? THEN 1 ELSE 0 END) AS snoozed,
                SUM(CASE WHEN (task.snoozed_until IS NULL OR task.snoozed_until <= ?) AND task.starts_at < ? THEN 1 ELSE 0 END) AS overdue,
                SUM(CASE WHEN (task.snoozed_until IS NULL OR task.snoozed_until <= ?) AND task.starts_at >= ? AND task.starts_at < ? THEN 1 ELSE 0 END) AS today,
                SUM(CASE WHEN (task.snoozed_until IS NULL OR task.snoozed_until <= ?) AND task.starts_at >= ? AND task.starts_at < ? THEN 1 ELSE 0 END) AS tomorrow,
                SUM(CASE WHEN (task.snoozed_until IS NULL OR task.snoozed_until <= ?) AND task.starts_at >= ? THEN 1 ELSE 0 END) AS upcoming',
                [$now->utc(), $now->utc(), $now->utc(), $start, $now->utc(), $start, $end, $now->utc(), $end, $afterTomorrow, $now->utc(), $afterTomorrow]
            )->groupBy('task.assignee_id', 'assignee.name', 'member.role')->orderByDesc('total')->get();

        $priorities = $clock->active($work->listing())->whereIn('task.lead_id', clone $liveLeadIds)
            ->when(! $team, fn ($q) => $q->where('task.assignee_id', $memberId))
            ->select('task.priority as label')->selectRaw('COUNT(*) AS total')->groupBy('task.priority')->get();

        $whatsappCount = $whatsapp->count();
        if (filled($filters['person_search'] ?? null)) {
            $users = $users->filter(fn ($row) => Str::contains(
                ($row->name ?? 'Unassigned').' '.($row->role ?? 'Unassigned'), $filters['person_search'], ignoreCase: true
            ))->values();
        }
        if (isset($filters['export'])) {
            $rows = [['Reports and Analytics', $team ? 'Team' : 'My', self::ZONE],
                ['From', $from?->toDateString() ?? 'All time', 'To', $to?->toDateString() ?? ''],
                ['Lead cohort', 'Total', 'New', 'Qualified', 'Booked', 'Closed without booking', 'Booked value (INR)', 'Accepted pending conversion (INR)'],
                ['Total', (int) $totals->total, (int) $totals->new_count, (int) $totals->qualified, (int) $totals->won, (int) $totals->closed, ((int) $totals->booked_minor) / 100, ((int) $totals->pending_minor) / 100],
                ['Calls', (int) $callTotals->total, 'Connected', (int) $callTotals->connected, 'WhatsApp notes', $whatsappCount],
                ['Date', 'New leads', 'Booked cohort', 'Closed cohort', 'Calls logged', 'WhatsApp notes']];
            $sections = ['date' => [array_pop($rows)]];
            foreach ($daily as $day => $values) {
                $sections['date'][] = [$day, $values['leads'], $values['won'], $values['closed'], $values['calls'], $values['whatsapp']];
            }
            $sections['users'] = [['User', 'Role', 'Leads', 'Booked', 'Closed', 'Calls', 'Connected', 'Pipeline value (INR)']];
            foreach ($users as $user) {
                $sections['users'][] = [$user->name ?? 'Unassigned', $user->role ?? '', (int) $user->total, (int) $user->won, (int) $user->closed, $user->calls, $user->connected, $user->pipeline_minor / 100];
            }

            $rows[] = ['Live assignee', 'Role', 'Overdue', 'Today', 'Tomorrow', 'Upcoming', 'Snoozed', 'All open'];
            foreach ($live as $row) {
                $rows[] = [$row->name ?? 'Unassigned', $row->role ?? '', (int) $row->overdue, (int) $row->today, (int) $row->tomorrow, (int) $row->upcoming, (int) $row->snoozed, (int) $row->total];
            }
            $sections['matrix'] = [[str_replace('_', ' ', ucfirst($filters['dimension'] ?? 'property_type')), ucfirst($filters['columns'] ?? 'stage'), $filters['measure'] ?? 'leads']];
            foreach ($matrix as $row) {
                $sections['matrix'][] = [$row->property, $row->stage ?? '', ($filters['measure'] ?? '') === 'value' ? $row->total / 100 : (int) $row->total];
            }
            $rows[] = ['Source', 'Leads'];
            foreach ($source as $row) {
                $rows[] = [LeadSource::tryFrom((string) $row->key)?->label() ?? 'Unknown', (int) $row->total];
            }
            $rows[] = ['Call outcome', 'Count'];
            foreach ($outcomes as $row) {
                $rows[] = [$row->label, (int) $row->total];
            }

            $sections['fields'] = [['Field value', 'Leads', 'Booked', 'Closed', 'Booked value (INR)']];
            foreach ($fieldBreakdown as $row) {
                $sections['fields'][] = [$row->label, (int) $row->total, (int) $row->won, (int) $row->closed, $row->value / 100];
            }

            return AnalyticsSpreadsheet::download(isset($filters['section']) ? $sections[$filters['section']] : array_merge($rows, ...array_values($sections)), $filters['export'], $complete);
        }

        return view('workspace.analytics.index', [
            'panel' => Panel::Workspace, 'account' => $request->user(),
            'workspace' => DB::table('tenants')->where('id', $tenantId)->value('name'),
            'filters' => $filters, 'from' => $from, 'to' => $to, 'teamAllowed' => $teamAllowed, 'team' => $team,
            'totals' => $totals, 'milestones' => $milestones, 'callTotals' => $callTotals, 'callsByUser' => $callsByUser, 'outcomes' => $outcomes, 'whatsappCount' => $whatsappCount,
            'fieldBreakdown' => $fieldBreakdown, 'priorities' => $priorities, 'source' => $source, 'stage' => $stage, 'users' => $users, 'live' => $live, 'matrix' => $matrix, 'property' => $property, 'daily' => $daily,
            'statuses' => $directory->statuses()->orderBy('position')->get(['public_id', 'name']),
            'staff' => $team ? DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
                ->where('m.tenant_id', $tenantId)->orderBy('u.name')->get(['m.public_id', 'u.name']) : collect(),
        ]);
    }

    public function saveDefault(Request $request, TenantContext $context)
    {
        Gate::authorize(Permission::EditLeads->value);
        $memberId = (int) ($request->attributes->get('membership')->membership_id ?? 0);
        abort_unless($memberId > 0, 403);
        $filters = $this->filters($request, $context->id(), $memberId);
        unset($filters['export'], $filters['export_scope'], $filters['section']);
        if ($request->attributes->get('membership')->role !== 'owner' || ($filters['scope'] ?? 'team') === 'mine') {
            $filters['scope'] = 'mine';
            unset($filters['user'], $filters['role'], $filters['member_status']);
        }
        Cache::store('database')->forever($this->preferenceKey($context->id(), $memberId), $filters);

        return redirect()->route('workspace.analytics.index', $filters)->with('status', 'Report default saved.');
    }

    private function preferenceKey(int $tenantId, int $memberId): string
    {
        return 'analytics.defaults.'.$tenantId.'.'.$memberId;
    }

    private function filters(Request $request, int $tenantId, int $memberId): array
    {
        $values = $request->validate([
            'period' => ['nullable', Rule::in(array_keys(self::PERIODS))],
            'from' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', 'before_or_equal:'.CarbonImmutable::today(self::ZONE)->toDateString()],
            'to' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:'.CarbonImmutable::today(self::ZONE)->toDateString()],
            'scope' => ['nullable', 'in:team,mine'], 'grain' => ['nullable', 'in:day,week,month'],
            'user' => ['nullable', 'string', 'max:26', 'regex:/\A(?:unassigned|[0-9A-HJKMNP-TV-Z]{26})\z/i'],
            'role' => ['nullable', 'in:owner,manager,sales,estimator,viewer,custom'],
            'member_status' => ['nullable', 'in:active,invited,suspended'],
            'stage' => ['nullable', 'ulid'], 'source' => ['nullable', Rule::enum(LeadSource::class)],
            'qualification' => ['nullable', 'in:new,active,qualified,closed'], 'property' => ['nullable', 'string', 'max:120'],
            'product' => ['nullable', 'string', 'max:120'], 'dimension' => ['nullable', 'in:property_type,service,city'], 'columns' => ['nullable', 'in:stage,source'],
            'rule_field' => ['nullable', 'in:name,city,campaign,service'], 'rule_value' => ['nullable', 'string', 'max:120'],
            'person_search' => ['nullable', 'string', 'max:120'],
            'search' => ['nullable', 'string', 'max:120'], 'export' => ['nullable', 'in:csv,xlsx'],
            'section' => ['nullable', 'in:date,users,fields,matrix'], 'export_scope' => ['nullable', 'in:filtered,complete'],
            'measure' => ['nullable', 'in:leads,won,closed,value'], 'series' => ['nullable', 'in:leads,won,closed,calls,whatsapp'],
            'stage_mode' => ['nullable', 'in:stage,outcome,status'], 'outreach_mode' => ['nullable', 'in:priority,outcomes'],
            'view' => ['nullable', 'in:executive,calls,whatsapp,team,export'],
        ]);
        if ($request->isMethod('GET') && ! $request->boolean('demo') && array_diff(array_keys($values), ['export', 'export_scope', 'section']) === []) {
            $values += Cache::store('database')->get($this->preferenceKey($tenantId, $memberId), []);
        }

        return array_filter($values, fn ($value) => $value !== null) + ['period' => '30d', 'view' => 'executive', 'grain' => 'day'];
    }

    private function period(array $filters): array
    {
        $today = CarbonImmutable::today(self::ZONE);

        return match ($filters['period']) {
            'today' => [$today, $today],
            'yesterday' => [$today->subDay(), $today->subDay()],
            '7d' => [$today->subDays(6), $today],
            '90d' => [$today->subDays(89), $today],
            'month' => [$today->startOfMonth(), $today],
            'previous' => [$today->subMonthNoOverflow()->startOfMonth(), $today->startOfMonth()->subDay()],
            'custom' => [CarbonImmutable::parse($filters['from'], self::ZONE), CarbonImmutable::parse($filters['to'], self::ZONE)],
            'all' => [null, null],
            default => [$today->subDays(29), $today],
        };
    }

    private function dateRange(Builder $query, string $column, ?CarbonImmutable $from, ?CarbonImmutable $to): Builder
    {
        return $query->when($from, fn ($q) => $q->where($column, '>=', $from->utc()))
            ->when($to, fn ($q) => $q->where($column, '<', $to->addDay()->utc()));
    }

    private function timeline(Builder $cohort, Builder $calls, Builder $whatsapp, string $grain, ?CarbonImmutable $from, ?CarbonImmutable $to, bool $exporting): array
    {
        $result = [];
        $empty = ['leads' => 0, 'won' => 0, 'closed' => 0, 'calls' => 0, 'whatsapp' => 0];
        foreach ([
            ['leads', $cohort, 'lead.created_at', ", SUM(booking.id IS NOT NULL) AS won, SUM(status.stage = 'closed' AND booking.id IS NULL) AS closed"],
            ['calls', $calls, 'event.created_at', ''],
            ['whatsapp', $whatsapp, 'event.created_at', ''],
        ] as [$key, $query, $column, $extra]) {
            $date = "DATE(DATE_ADD($column, INTERVAL 330 MINUTE))";
            $bucket = match ($grain) {
                'week' => "DATE_SUB($date, INTERVAL WEEKDAY($date) DAY)",
                'month' => "DATE_FORMAT($date, '%Y-%m-01')",
                default => $date,
            };
            $rows = (clone $query)->select([])->selectRaw("$bucket AS bucket, COUNT(*) AS total$extra")->groupBy('bucket')->orderByDesc('bucket')->when(! $exporting, fn ($rows) => $rows->limit(366))->get();
            foreach ($rows as $row) {
                $result[$row->bucket] ??= $empty;
                $result[$row->bucket][$key] = (int) $row->total;
                if ($key === 'leads') {
                    $result[$row->bucket]['won'] = (int) $row->won;
                    $result[$row->bucket]['closed'] = (int) $row->closed;
                }
            }
        }
        if ($from && $to) {
            $bucketStart = fn (CarbonImmutable $date) => match ($grain) {
                'week' => $date->startOfWeek(),
                'month' => $date->startOfMonth(),
                default => $date,
            };
            $first = $bucketStart($from);
            $date = $bucketStart($to);
            for ($count = 0; $date >= $first && $count < 366; $count++) {
                $result[$date->toDateString()] ??= $empty;
                $date = match ($grain) {
                    'week' => $date->subWeek(),
                    'month' => $date->subMonthNoOverflow(),
                    default => $date->subDay(),
                };
            }
        }
        krsort($result);

        return $exporting ? $result : array_slice($result, 0, 366, preserve_keys: true);
    }
}
