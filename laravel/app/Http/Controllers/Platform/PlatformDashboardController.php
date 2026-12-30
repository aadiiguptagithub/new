<?php

namespace App\Http\Controllers\Platform;

use App\Console\Commands\RefreshRenewalWork;
use App\Domain\Billing\SaasFinanceReport;
use App\Domain\Entitlements\BillingCycle;
use App\Domain\Entitlements\Models\Subscription;
use App\Domain\Entitlements\PlanPrice;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Support\SupportTickets;
use App\Domain\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use App\Support\DisplayTime;
use App\Support\FriendlyUrl;
use App\Support\PerPage;
use App\Support\ReadableId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

class PlatformDashboardController extends Controller
{
    public function index(Request $request, SaasFinanceReport $finance): View|JsonResponse
    {
        $account = $request->user();
        $companyAccess = Gate::allows('viewAny', Tenant::class);
        $subscriptionAccess = Gate::allows('viewAny', Subscription::class);
        if (! $companyAccess && ! $subscriptionAccess) {
            abort_if($request->expectsJson(), 403);

            return view('platform.home', ['panel' => Panel::Platform, 'account' => $account]);
        }

        $financeAccess = Gate::allows(Permission::ManageFinance->value);
        $nowUtc = Carbon::now('UTC')->toImmutable();
        $counts = DB::query();
        $labels = [];
        if ($companyAccess) {
            $companies = DB::table('tenants')->selectRaw('count(*)');
            $counts->selectSub($companies, 'companies')
                ->selectSub((clone $companies)->where('status', 'active'), 'active_companies');
            $labels = ['companies' => 'Companies', 'active_companies' => 'Active companies'];
        }
        if ($subscriptionAccess) {
            $subscriptions = DB::table('tenant_subscriptions as s')->join('tenants as t', 't.id', '=', 's.tenant_id')
                ->where('t.status', 'active')->selectRaw('count(*)');
            // A free plan renews itself, so its period ending is nothing to act on.
            $ending = (clone $subscriptions)->join('plan_versions as sv', 'sv.id', '=', 's.plan_version_id')->whereIn('s.status', ['active', 'trial'])
                ->where(fn (Builder $due) => $due->where('s.status', 'trial')->orWhereRaw(BillingCycle::sqlAmountCase('s', 'sv').' > 0'));
            $counts->selectSub((clone $subscriptions)->where('s.status', 'trial')->where('s.starts_at', '<=', $nowUtc)->where('s.ends_at', '>', $nowUtc), 'trials')
                ->selectSub((clone $ending)->whereBetween('s.ends_at', [$nowUtc, $nowUtc->addDays(14)]), 'periods_ending')
                ->selectSub((clone $ending)->whereBetween('s.ends_at', [$nowUtc, $nowUtc->addDays(7)]), 'periods_ending_7d');
            $labels += ['trials' => 'Current trials', 'periods_ending' => 'Periods ending in 14 days'];
        }
        if ($financeAccess) {
            $thirtyDaysAgoUtc = $nowUtc->subDays(30);
            $mrrSub = DB::table('tenant_subscriptions as ms')
                ->join('tenants as mt', 'mt.id', '=', 'ms.tenant_id')
                ->join('plan_versions as mv', 'mv.id', '=', 'ms.plan_version_id')
                ->where('mt.status', 'active')
                ->whereIn('ms.status', ['active', 'grace'])
                ->where('mv.currency', 'INR')
                ->selectRaw('COALESCE(SUM('.BillingCycle::sqlMonthlyCase('ms', 'mv').'), 0)');
            $rec30Sub = DB::table('saas_invoices')
                ->whereNull('cancelled_at')
                ->where('currency', 'INR')
                ->where('issued_at', '>=', $thirtyDaysAgoUtc)
                ->selectRaw('COALESCE(SUM(amount_minor), 0)');
            $ref30Sub = DB::table('saas_refunds as rf')
                ->join('saas_invoices as inv', function ($join) {
                    $join->on('inv.id', '=', 'rf.invoice_id')->on('inv.tenant_id', '=', 'rf.tenant_id');
                })
                ->whereNull('inv.cancelled_at')
                ->where('inv.currency', 'INR')
                ->where('rf.state', 'approved')
                ->where('rf.reviewed_at', '>=', $thirtyDaysAgoUtc)
                ->selectRaw('COALESCE(SUM(rf.amount_minor), 0)');
            $archivedSub = fn (string $kind) => DB::table('saas_revenue_archive')->where('kind', $kind)->where('currency', 'INR')
                ->where('occurred_at', '>=', $thirtyDaysAgoUtc)->selectRaw('COALESCE(SUM(amount_minor), 0)');

            $pendingRefundsSub = DB::table('saas_refunds')->where('state', 'pending')->selectRaw('count(*)');
            $pendingPaymentsSub = DB::table('manual_subscription_payments')->where('state', 'pending')->selectRaw('count(*)');
            $counts->selectSub($mrrSub, 'mrr_minor')
                ->selectSub($rec30Sub, 'received_30d_minor')
                ->selectSub($ref30Sub, 'refunded_30d_minor')
                // The finance report shows this same figure as its total outstanding.
                ->selectSub($finance->outstanding()->selectRaw('COALESCE(SUM(amount_minor), 0)'), 'outstanding_minor')
                ->selectSub($archivedSub('paid'), 'archived_received_30d_minor')
                ->selectSub($archivedSub('refunded'), 'archived_refunded_30d_minor')
                ->selectSub($pendingRefundsSub, 'pending_refunds')
                ->selectSub($pendingPaymentsSub, 'pending_payments');
        }
        $canSupport = Gate::allows(Permission::ManageSupport->value);
        if ($canSupport) {
            $counts->selectSub(DB::table('support_tickets')->where('state', 'open')->selectRaw('count(*)'), 'open_tickets');
        }
        $renewalsDueSub = DB::table('renewal_work as rw')
            ->join('tenants as rwt', 'rwt.id', '=', 'rw.tenant_id')
            ->join('tenant_subscriptions as rws', 'rws.id', '=', 'rw.subscription_id')
            ->whereNull('rw.resolved_at')
            ->where('rwt.status', 'active')
            ->whereNotIn('rws.status', ['suspended', 'expired'])
            ->where('rw.due_at', '<=', $nowUtc->addDays(7))
            ->where(fn (Builder $due) => $due->where('rw.kind', 'trial-end')->orWhereRaw($this->paidPlan('rws')))
            ->selectRaw('count(*)');
        $counts->selectSub($renewalsDueSub, 'renewals_due_7d');
        $result = $counts->first();
        $metrics = [];
        foreach ($labels as $field => $label) {
            $metrics[$label] = (int) $result->{$field};
        }
        if ($request->expectsJson()) {
            return response()->json(['metrics' => $metrics]);
        }
        $htmlMetrics = $metrics;
        if (array_key_exists('Periods ending in 14 days', $htmlMetrics)) {
            unset($htmlMetrics['Periods ending in 14 days']);
            $htmlMetrics['Periods ending in 7 days'] = (int) ($result->periods_ending_7d ?? 0);
        }
        $financeKpis = $financeAccess ? [
            'mrr_minor' => (int) ($result->mrr_minor ?? 0),
            'received_30d_minor' => max(0, (int) ($result->received_30d_minor ?? 0) + (int) ($result->archived_received_30d_minor ?? 0)
                - (int) ($result->refunded_30d_minor ?? 0) - (int) ($result->archived_refunded_30d_minor ?? 0)),
            'outstanding_minor' => (int) ($result->outstanding_minor ?? 0),
            'pending_payments' => (int) ($result->pending_payments ?? 0),
        ] : null;

        $nowIst = DisplayTime::now();
        $tzOffset = DisplayTime::mysqlOffset();
        $twelveMonthsUtc = $nowIst->subMonthsNoOverflow(11)->startOfMonth()->setTimezone('UTC');

        $recentCompanies = $companyAccess ? DB::table('tenants as t')
            ->leftJoin('tenant_subscriptions as s', 's.tenant_id', '=', 't.id')
            ->leftJoin('plan_versions as v', 'v.id', '=', 's.plan_version_id')
            ->latest('t.id')->limit(5)
            ->get(['t.public_id', 't.url_reference', 't.name', 't.slug', 't.status', 't.contact_name', 't.contact_email',
                'v.name as plan_name', 's.status as subscription_status', 's.ends_at']) : null;
        $activity = Gate::allows('manage', PlatformUser::class) ? DB::table('platform_audit_events')
            ->latest('created_at')->latest('id')->limit(5)->get(['action', 'created_at']) : null;

        $revenue = null;
        $revenueBars = [];
        $revenueTotalMinor = 0;
        if ($financeAccess) {
            $lastMonth = $nowIst->startOfMonth();
            $firstMonth = $lastMonth->subMonthsNoOverflow(5);
            // Invoices of current companies plus what deleted companies had paid.
            $collected = DB::table('saas_invoices')->whereNull('cancelled_at')->where('currency', 'INR')
                ->where('issued_at', '>=', $firstMonth->setTimezone('UTC'))
                ->where('issued_at', '<', $lastMonth->addMonthNoOverflow()->setTimezone('UTC'))
                ->selectRaw('issued_at as paid_at, amount_minor')
                ->unionAll(DB::table('saas_revenue_archive')->where('kind', 'paid')->where('currency', 'INR')
                    ->where('occurred_at', '>=', $firstMonth->setTimezone('UTC'))
                    ->where('occurred_at', '<', $lastMonth->addMonthNoOverflow()->setTimezone('UTC'))
                    ->selectRaw('occurred_at as paid_at, amount_minor'));
            $totals = DB::query()->fromSub($collected, 'collected')
                ->selectRaw("DATE_FORMAT(CONVERT_TZ(paid_at, '+00:00', ?), '%Y-%m') as period, SUM(amount_minor) as amount", [$tzOffset])
                ->groupBy('period')->pluck('amount', 'period');
            $revenue = [];
            for ($month = $firstMonth; $month <= $lastMonth; $month = $month->addMonthNoOverflow()) {
                $amt = (int) $totals->get($month->format('Y-m'), 0);
                $revenue[$month->format('M y')] = $amt;
                $revenueTotalMinor += $amt;
            }
            $maxRev = max(1, max($revenue ?: [0]));
            foreach ($revenue as $monthLabel => $amt) {
                $short = explode(' ', $monthLabel)[0];
                $pct = $amt > 0 ? max(16, (int) round(($amt / $maxRev) * 100)) : 12;
                $revenueBars[] = ['label' => $short, 'minor' => $amt, 'height_pct' => $pct];
            }
        }

        // 12-Month Studio Onboarding & Subscription Trend
        $studiosByMonth = [];
        if ($companyAccess) {
            $tenantRows = DB::table('tenants')
                ->where('created_at', '>=', $twelveMonthsUtc)
                ->selectRaw("DATE_FORMAT(CONVERT_TZ(created_at, '+00:00', ?), '%Y-%m') as ym, COUNT(*) as total", [$tzOffset])
                ->groupBy('ym')
                ->get();
            foreach ($tenantRows as $row) {
                $studiosByMonth[(string) $row->ym] = (int) $row->total;
            }
        }
        $subsByMonth = [];
        if ($subscriptionAccess) {
            $subRows = DB::table('tenant_subscriptions')
                ->where('created_at', '>=', $twelveMonthsUtc)
                ->selectRaw("DATE_FORMAT(CONVERT_TZ(created_at, '+00:00', ?), '%Y-%m') as ym, COUNT(*) as total", [$tzOffset])
                ->groupBy('ym')
                ->get();
            foreach ($subRows as $row) {
                $subsByMonth[(string) $row->ym] = (int) $row->total;
            }
        }
        $trendChart = $this->buildTrendChart($nowIst, $studiosByMonth, $subsByMonth);

        // Workspace Status Distribution Donut (single SQL aggregate checking effective trial expiry & paid vs free plans)
        $distBuckets = [
            'Active Paid' => 0,
            'Free Plan' => 0,
            'Free Trial' => 0,
            'Grace / Ending' => 0,
            'Unassigned' => 0,
            'Suspended' => 0,
        ];
        if ($companyAccess) {
            $nowUtc = now();
            $bucketRow = DB::table('tenants as t')
                ->leftJoin('tenant_subscriptions as s', 's.tenant_id', '=', 't.id')
                ->leftJoin('plan_versions as pv', 'pv.id', '=', 's.plan_version_id')
                ->selectRaw(
                    "COALESCE(SUM(CASE WHEN t.status = 'active' AND s.status = 'active' AND (COALESCE(pv.monthly_amount_minor, 0) > 0 OR COALESCE(pv.annual_amount_minor, 0) > 0) THEN 1 ELSE 0 END), 0) as active_paid,
                     COALESCE(SUM(CASE WHEN t.status = 'active' AND s.status = 'active' AND COALESCE(pv.monthly_amount_minor, 0) = 0 AND COALESCE(pv.annual_amount_minor, 0) = 0 THEN 1 ELSE 0 END), 0) as free_plan,
                     COALESCE(SUM(CASE WHEN t.status = 'active' AND s.status = 'trial' AND s.ends_at > ? THEN 1 ELSE 0 END), 0) as free_trial,
                     COALESCE(SUM(CASE WHEN t.status = 'active' AND (s.status IN ('grace', 'past_due') OR (s.status = 'trial' AND s.ends_at <= ?)) THEN 1 ELSE 0 END), 0) as grace_ending,
                     COALESCE(SUM(CASE WHEN t.status = 'active' AND s.id IS NULL THEN 1 ELSE 0 END), 0) as unassigned,
                     COALESCE(SUM(CASE WHEN t.status <> 'active' OR s.status IN ('suspended', 'cancelled', 'expired') THEN 1 ELSE 0 END), 0) as suspended_count",
                    [$nowUtc, $nowUtc],
                )
                ->first();
            if ($bucketRow !== null) {
                $distBuckets['Active Paid'] = (int) $bucketRow->active_paid;
                $distBuckets['Free Plan'] = (int) $bucketRow->free_plan;
                $distBuckets['Free Trial'] = (int) $bucketRow->free_trial;
                $distBuckets['Grace / Ending'] = (int) $bucketRow->grace_ending;
                $distBuckets['Unassigned'] = (int) $bucketRow->unassigned;
                $distBuckets['Suspended'] = (int) $bucketRow->suspended_count;
            }
        }
        $distribution = $this->buildDonutDistribution(
            $distBuckets,
            (int) ($metrics['Companies'] ?? array_sum($distBuckets)),
            'Studios',
        );

        // Actionable Operations Checklist
        $opsTasks = [];
        if ($canSupport) {
            $openTickets = (int) ($result->open_tickets ?? 0);
            $request->attributes->set('platform_open_tickets_count', $openTickets);
            $opsTasks[] = [
                'label' => $openTickets > 0 ? "Respond to open support tickets ({$openTickets})" : 'All studio support conversations resolved',
                'done' => $openTickets === 0,
                'href' => route('platform.tickets.index'),
            ];
        }
        if ($financeAccess) {
            $pendingPayments = (int) ($result->pending_payments ?? 0);
            $request->attributes->set('platform_pending_payments_count', $pendingPayments);
            $request->attributes->set('platform_pending_refunds_count', (int) ($result->pending_refunds ?? 0));
            $opsTasks[] = [
                'label' => $pendingPayments > 0 ? "Review pending manual payments ({$pendingPayments})" : 'No pending manual payment verifications',
                'done' => $pendingPayments === 0,
                'href' => route('platform.manual-payments.index'),
            ];
        }
        $request->attributes->set('platform_renewals_due_count', (int) ($result->renewals_due_7d ?? 0));
        if ($companyAccess) {
            $ending7d = (int) ($result->periods_ending_7d ?? 0);
            $opsTasks[] = [
                'label' => $ending7d > 0 ? "Follow up on renewals due in 7 days ({$ending7d})" : 'No urgent renewals expiring in the next 7 days',
                'done' => $ending7d === 0,
                'href' => route('platform.renewals.index'),
            ];
        }

        $hour = (int) $nowIst->format('G');
        $greetingPrefix = match (true) {
            $hour < 12 => 'Good morning',
            $hour < 17 => 'Good afternoon',
            default => 'Good evening',
        };
        $firstName = trim((string) strtok((string) ($account->name ?? 'Admin'), ' ')) ?: 'Admin';

        return view('platform.dashboard', [
            'panel' => Panel::Platform,
            'account' => $account,
            'greeting' => $greetingPrefix.', '.$firstName,
            'metrics' => $htmlMetrics,
            'financeKpis' => $financeKpis,
            'recentCompanies' => $recentCompanies,
            'activity' => $activity,
            'revenue' => $revenue,
            'revenueBars' => $revenueBars,
            'revenueTotalMinor' => $revenueTotalMinor,
            'trendChart' => $trendChart,
            'distribution' => $distribution,
            'opsTasks' => $opsTasks,
            'companyAccess' => $companyAccess,
            'subscriptionAccess' => $subscriptionAccess,
        ]);
    }

    public function work(Request $request, SaasFinanceReport $finance, SupportTickets $tickets, PlatformSettings $platformSettings): View|JsonResponse
    {
        Gate::authorize('viewAny', Tenant::class);
        $filters = $request->validate([
            'state' => ['nullable', 'in:open,resolved'],
            'kind' => ['nullable', 'in:trial-end,renewal'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['nullable', 'integer', 'between:1,10000'],
            'per_page' => PerPage::VALIDATION_RULE,
            'payments' => ['nullable', 'integer', 'between:1,10000'],
            'task_view' => ['nullable', 'in:today,overdue,upcoming,completed,all'],
        ]);
        $filters['state'] ??= 'open';
        $taskView = $filters['task_view'] ?? 'today';
        $base = DB::table('renewal_work as w')->join('tenants as t', 't.id', '=', 'w.tenant_id')->join('tenant_subscriptions as s', 's.id', '=', 'w.subscription_id');
        $open = $this->currentWork(clone $base);
        $query = $filters['state'] === 'open' ? clone $open : $base->whereNotNull('w.resolved_at');
        $isApi = $request->expectsJson();
        $columns = ['w.due_at', 'w.kind', 'w.resolved_at', 't.name', 't.public_id as company', 's.public_id as subscription'];
        if (! $isApi) {
            $query->join('plan_versions as v', 'v.id', '=', 's.plan_version_id');
            $columns[] = 't.url_reference as company_url_reference';
            $columns[] = 'v.name as plan';
            $columns[] = 's.cycle';
            $columns[] = 's.status as subscription_status';
        }
        $perPage = $isApi
            ? (is_numeric($filters['per_page'] ?? null) ? (int) $filters['per_page'] : 20)
            : PerPage::resolve(20, $request);
        $rows = $query
            ->when($filters['kind'] ?? null, fn ($query, $kind) => $query->where('w.kind', $kind))
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->where('w.due_at', '>=', DisplayTime::dayStartUtc($from)))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->where('w.due_at', '<', DisplayTime::dayEndUtc($to)))
            // What can still be renewed in time comes first; companies whose plan has ended follow.
            ->orderByRaw("s.status = 'expired'")->orderBy('w.due_at')->orderBy('w.id')->paginate($perPage, $columns)->appends($filters);

        if ($isApi) {
            return response()->json($rows);
        }

        $today = Carbon::now('UTC')->startOfDay()->toImmutable();
        $canManageFinance = Gate::allows(Permission::ManageFinance->value);
        $canManageSupport = Gate::allows(Permission::ManageSupport->value);
        $displayTz = DisplayTime::timezone();
        $todayLocal = DisplayTime::now()->toDateString();

        $summaryQuery = $open->where('w.due_at', '<', $today->addDays(8))
            ->selectRaw("count(case when w.kind = 'renewal' then 1 end) as renewals, count(case when w.kind = 'trial-end' then 1 end) as trials")
            ->selectSub(DB::table('platform_work_tasks')->selectRaw('count(*)'), 'tasks_total')
            ->selectSub(DB::table('platform_work_tasks')->where('status', 'open')->where('due_date', '<=', $todayLocal)->selectRaw('count(*)'), 'tasks_due_today')
            ->selectSub(DB::table('platform_work_tasks')->where('status', 'open')->where('due_date', '<', $todayLocal)->selectRaw('count(*)'), 'tasks_overdue')
            ->selectSub(DB::table('platform_work_tasks')->where('status', 'open')->where('due_date', '>', $todayLocal)->selectRaw('count(*)'), 'tasks_upcoming')
            ->selectSub(DB::table('platform_work_tasks')->where('status', 'completed')->selectRaw('count(*)'), 'tasks_completed');
        if ($canManageSupport) {
            $summaryQuery->selectSub($tickets->listing(Panel::Platform)->where('state', 'open')->selectRaw('count(*)'), 'open_tickets');
        }
        $summary = $summaryQuery->firstOrFail();
        $reportFilters = ['from' => $today->subDays(29)->toDateString(), 'to' => $today->toDateString(), 'timezone' => 'UTC', 'status' => 'unpaid'];
        $followUps = null;
        if ($canManageFinance) {
            $followUpsBase = $finance->activity($today->subDays(29), $today->addDay(), null, 'unpaid');
            $followUpsTotal = (clone $followUpsBase)->count();
            $followUpsPage = max(1, (int) $request->input('payments', 1));
            $followUpsItems = $followUpsTotal > 0
                ? $followUpsBase->orderByDesc('occurred_at')->orderBy('event_key')->forPage($followUpsPage, 5)->get()
                : collect();
            $followUps = (new LengthAwarePaginator(
                $followUpsItems,
                $followUpsTotal,
                5,
                $followUpsPage,
                ['path' => $request->url(), 'pageName' => 'payments'],
            ))->appends($filters);
        }
        $openTicketsCount = $canManageSupport ? (int) ($summary->open_tickets ?? 0) : null;
        if ($openTicketsCount !== null) {
            $request->attributes->set('platform_open_tickets_count', $openTicketsCount);
        }

        $taskCounts = [
            'today' => (int) ($summary->tasks_due_today ?? 0),
            'overdue' => (int) ($summary->tasks_overdue ?? 0),
            'upcoming' => (int) ($summary->tasks_upcoming ?? 0),
            'completed' => (int) ($summary->tasks_completed ?? 0),
            'all' => (int) ($summary->tasks_total ?? 0),
        ];

        $todayTasksQuery = DB::table('platform_work_tasks as task')
            ->leftJoin('tenants as company', 'company.id', '=', 'task.tenant_id')
            ->leftJoin('platform_users as assignee', 'assignee.id', '=', 'task.assigned_to')
            ->select([
                'task.public_id', 'task.title', 'task.category', 'task.priority', 'task.due_date',
                'task.due_time', 'task.notes', 'task.status', 'task.completed_at',
                'task.created_by', 'task.assigned_to',
                'company.name as company_name', 'company.public_id as company_public_id', 'company.url_reference as company_url_reference',
                'assignee.name as assignee_name',
            ]);
        match ($taskView) {
            'overdue' => $todayTasksQuery->where('task.status', 'open')->where('task.due_date', '<', $todayLocal),
            'upcoming' => $todayTasksQuery->where('task.status', 'open')->where('task.due_date', '>', $todayLocal),
            'completed' => $todayTasksQuery->where('task.status', 'completed'),
            'all' => $todayTasksQuery,
            default => $todayTasksQuery->where('task.status', 'open')->where('task.due_date', '<=', $todayLocal),
        };
        $todayTasks = $todayTasksQuery
            ->orderByRaw("case when task.status = 'open' then 0 else 1 end")
            ->orderBy('task.due_date')
            ->orderByRaw("case task.priority when 'high' then 0 when 'normal' then 1 else 2 end")
            ->orderByDesc('task.id')
            ->limit(30)
            ->get();

        // Live Needs Attention Today feed (single UNION ALL query, strictly role-gated)
        $attentionBranches = [];
        $unsubscribedBranch = DB::table('tenants as t')
            ->leftJoin('tenant_subscriptions as s', 's.tenant_id', '=', 't.id')
            ->where('t.status', 'active')
            ->whereNull('s.id')
            ->latest('t.id')
            ->limit(4)
            ->selectRaw("'onboarding' as item_kind, t.public_id as ref_id, t.name as primary_text, NULL as company_name, 0 as amount_minor, 'INR' as currency, NULL as method_or_num, t.created_at as sort_at, 0 as invoice_id");
        $attentionBranches[] = $unsubscribedBranch;

        if ($canManageSupport) {
            $attentionBranches[] = $tickets->listing(Panel::Platform)
                ->leftJoin('tenants as t', 't.id', '=', 'support_tickets.tenant_id')
                ->where('support_tickets.state', 'open')
                ->orderByDesc('support_tickets.updated_at')
                ->limit(4)
                ->selectRaw("'support' as item_kind, COALESCE(support_tickets.url_reference, support_tickets.public_id) as ref_id, support_tickets.subject as primary_text, t.name as company_name, 0 as amount_minor, 'INR' as currency, NULL as method_or_num, support_tickets.updated_at as sort_at, 0 as invoice_id");
        }
        if ($canManageFinance) {
            $attentionBranches[] = DB::table('manual_subscription_payments as p')
                ->join('tenants as t', 't.id', '=', 'p.tenant_id')
                ->where('p.state', 'pending')
                ->latest('p.id')
                ->limit(4)
                ->selectRaw("'payment' as item_kind, p.public_id as ref_id, t.name as primary_text, t.name as company_name, p.amount_minor, p.currency, p.method as method_or_num, p.created_at as sort_at, 0 as invoice_id");

            $attentionBranches[] = DB::table('saas_refunds as r')
                ->join('saas_invoices as i', function ($join) {
                    $join->on('i.id', '=', 'r.invoice_id')->on('i.tenant_id', '=', 'r.tenant_id');
                })
                ->where('r.state', 'pending')
                ->latest('r.id')
                ->limit(3)
                ->selectRaw("'refund' as item_kind, i.number as ref_id, i.company_name as primary_text, i.company_name, r.amount_minor, i.currency, i.number as method_or_num, i.issued_at as sort_at, i.id as invoice_id");
        }

        $attentionUnion = array_shift($attentionBranches);
        foreach ($attentionBranches as $branch) {
            $attentionUnion->unionAll($branch);
        }
        $liveAttention = [];
        foreach (DB::query()->fromSub($attentionUnion, 'attention_feed')->get() as $item) {
            if ($item->item_kind === 'support') {
                $liveAttention[] = [
                    'badge' => 'Support ticket',
                    'status_class' => 'company-status-pending',
                    'title' => (string) $item->primary_text,
                    'meta' => (string) ($item->company_name ?? 'Studio workspace').' · '.Carbon::parse($item->sort_at)->diffForHumans(),
                    'href' => route('platform.tickets.show', $item->ref_id),
                    'cta' => 'Open chat',
                ];
            } elseif ($item->item_kind === 'payment') {
                $methodLabel = match ($item->method_or_num) {
                    'bank_transfer' => 'Bank transfer',
                    'upi' => 'UPI',
                    default => 'Cash',
                };
                $prefix = $item->currency === 'INR' ? '₹' : $item->currency.' ';
                $liveAttention[] = [
                    'badge' => 'Payment review',
                    'status_class' => 'company-status-pending',
                    'title' => $item->company_name.' · '.$prefix.PlanPrice::format((int) $item->amount_minor),
                    'meta' => ReadableId::payment($item->ref_id).' · '.$methodLabel.' awaiting 2nd reviewer',
                    'href' => route('platform.manual-payments.index'),
                    'cta' => 'Review',
                ];
            } elseif ($item->item_kind === 'refund') {
                $prefix = $item->currency === 'INR' ? '₹' : $item->currency.' ';
                $liveAttention[] = [
                    'badge' => 'Refund review',
                    'status_class' => 'company-status-suspended',
                    'title' => $item->company_name.' · Refund '.$prefix.PlanPrice::format((int) $item->amount_minor),
                    'meta' => ReadableId::invoice($item->ref_id, $item->sort_at, (int) $item->invoice_id).' · Pending finance approval',
                    'href' => route('platform.saas-invoices.show', $item->ref_id),
                    'cta' => 'Inspect',
                ];
            } else {
                $liveAttention[] = [
                    'badge' => 'Onboarding',
                    'status_class' => 'company-status-neutral',
                    'title' => (string) $item->primary_text,
                    'meta' => ReadableId::company($item->ref_id).' · No subscription plan assigned yet',
                    'href' => route('platform.subscriptions.index'),
                    'cta' => 'Assign plan',
                ];
            }
        }

        // Picker options for Add Task drawer (single UNION ALL query)
        $companyPicker = DB::table('tenants')
            ->where('status', 'active')
            ->orderBy('name')
            ->limit(100)
            ->selectRaw("'company' as picker_kind, public_id, name, '' as role");
        $staffPicker = DB::table('platform_users')
            ->where('status', 'active')
            ->orderBy('name')
            ->limit(50)
            ->selectRaw("'staff' as picker_kind, public_id, name, role");
        $pickerRows = DB::query()->fromSub($companyPicker->unionAll($staffPicker), 'pickers')->get();
        $activeCompanies = $pickerRows->where('picker_kind', 'company')->values();
        $staffMembers = $pickerRows->where('picker_kind', 'staff')->values();

        return view('platform.renewals', [
            'panel' => Panel::Platform,
            'account' => $request->user(),
            'rows' => $rows,
            'filters' => $filters,
            'summary' => $summary,
            'followUps' => $followUps,
            'reportFilters' => $reportFilters,
            'openTickets' => $openTicketsCount,
            'todayLocal' => $todayLocal,
            'displayTz' => $displayTz,
            'taskView' => $taskView,
            'taskCounts' => $taskCounts,
            'todayTasks' => $todayTasks,
            'liveAttention' => $liveAttention,
            'activeCompanies' => $activeCompanies,
            'staffMembers' => $staffMembers,
        ]);
    }

    public function storeTask(Request $request, RecordPlatformAudit $audit): RedirectResponse
    {
        Gate::authorize('viewAny', Tenant::class);
        $actor = $request->user();
        abort_unless($actor instanceof PlatformUser, 403);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'category' => ['required', 'in:renewal,payment,onboarding,support,general'],
            'priority' => ['required', 'in:high,normal,low'],
            'due_date' => ['required', 'date_format:Y-m-d'],
            'due_time' => ['nullable', 'date_format:H:i'],
            'company' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
            'assignee' => ['nullable', 'ulid'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'task_view' => ['nullable', 'in:today,overdue,upcoming,completed,all'],
        ]);

        $tenantId = ! empty($data['company'])
            ? FriendlyUrl::where(DB::table('tenants'), $data['company'])->value('id')
            : null;
        $assigneeId = ! empty($data['assignee'])
            ? DB::table('platform_users')->where('public_id', $data['assignee'])->where('status', 'active')->value('id')
            : $actor->id;

        $publicId = (string) Str::ulid();
        $now = now();
        DB::table('platform_work_tasks')->insert([
            'public_id' => $publicId,
            'tenant_id' => $tenantId !== null ? (int) $tenantId : null,
            'created_by' => $actor->id,
            'assigned_to' => $assigneeId !== null ? (int) $assigneeId : $actor->id,
            'title' => trim($data['title']),
            'category' => $data['category'],
            'priority' => $data['priority'],
            'due_date' => $data['due_date'],
            'due_time' => $data['due_time'] ?? null,
            'notes' => isset($data['notes']) && trim($data['notes']) !== '' ? trim($data['notes']) : null,
            'status' => 'open',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $audit->handle($actor->id, 'platform.work_task.created', $publicId, $tenantId !== null ? (int) $tenantId : null, [
            'category' => $data['category'],
            'priority' => $data['priority'],
            'due_date' => $data['due_date'],
        ]);

        $params = ! empty($data['task_view']) ? ['task_view' => $data['task_view']] : [];

        return redirect()->route('platform.renewals.index', $params)->with('status', 'Task added to Today’s work.');
    }

    public function toggleTask(Request $request, string $task, RecordPlatformAudit $audit): RedirectResponse
    {
        Gate::authorize('viewAny', Tenant::class);
        $actor = $request->user();
        abort_unless($actor instanceof PlatformUser, 403);

        $row = DB::table('platform_work_tasks')->where('public_id', $task)->firstOrFail();
        abort_unless(
            $actor->role === 'owner'
            || (int) $row->created_by === $actor->id
            || (int) ($row->assigned_to ?? 0) === $actor->id,
            403,
            'Only the task creator, assignee, or a platform owner can modify this task.',
        );
        $data = $request->validate([
            'status' => ['nullable', 'in:open,completed'],
            'task_view' => ['nullable', 'in:today,overdue,upcoming,completed,all'],
        ]);
        $nextStatus = $data['status'] ?? ($row->status === 'completed' ? 'open' : 'completed');
        $isCompleted = $nextStatus === 'completed';

        DB::table('platform_work_tasks')->where('id', $row->id)->update([
            'status' => $nextStatus,
            'completed_at' => $isCompleted ? now() : null,
            'completed_by' => $isCompleted ? $actor->id : null,
            'updated_at' => now(),
        ]);

        $audit->handle($actor->id, 'platform.work_task.updated', $row->public_id, $row->tenant_id !== null ? (int) $row->tenant_id : null, [
            'status' => $nextStatus,
        ]);

        $params = ! empty($data['task_view']) ? ['task_view' => $data['task_view']] : [];

        return redirect()->route('platform.renewals.index', $params)->with('status', $isCompleted ? 'Task marked completed.' : 'Task reopened.');
    }

    public function destroyTask(Request $request, string $task, RecordPlatformAudit $audit): RedirectResponse
    {
        Gate::authorize('viewAny', Tenant::class);
        $actor = $request->user();
        abort_unless($actor instanceof PlatformUser, 403);

        $row = DB::table('platform_work_tasks')->where('public_id', $task)->firstOrFail();
        abort_unless(
            $actor->role === 'owner'
            || (int) $row->created_by === $actor->id
            || (int) ($row->assigned_to ?? 0) === $actor->id,
            403,
            'Only the task creator, assignee, or a platform owner can delete this task.',
        );
        $taskView = $request->input('task_view');

        DB::table('platform_work_tasks')->where('id', $row->id)->delete();
        $audit->handle($actor->id, 'platform.work_task.deleted', $row->public_id, $row->tenant_id !== null ? (int) $row->tenant_id : null);

        $params = is_string($taskView) && in_array($taskView, ['today', 'overdue', 'upcoming', 'completed', 'all'], true)
            ? ['task_view' => $taskView]
            : [];

        return redirect()->route('platform.renewals.index', $params)->with('status', 'Task removed from Today’s work.');
    }

    public function syncRenewals(Request $request, RecordPlatformAudit $audit): RedirectResponse
    {
        Gate::authorize('viewAny', Tenant::class);
        $actor = $request->user();
        abort_unless($actor instanceof PlatformUser, 403);

        Artisan::call('renewals:refresh');
        $audit->handle($actor->id, 'platform.renewals.synced', $actor->public_id);

        return redirect()->route('platform.renewals.index')->with('status', 'Renewal queue synced with latest subscription deadlines.');
    }

    private function currentWork(Builder $query): Builder
    {
        $now = now();

        return $query->whereNull('w.resolved_at')->where('t.status', 'active')->whereColumn('w.due_at', 's.ends_at')
            ->where(fn (Builder $current) => $current->where(fn (Builder $trial) => $trial->where('w.kind', 'trial-end')->where('s.status', 'trial'))
                ->orWhere(fn (Builder $paid) => $paid->where('w.kind', 'renewal')->whereIn('s.status', ['active', 'grace'])->whereRaw($this->paidPlan('s')))
                ->orWhere(fn (Builder $ended) => $ended->where('s.status', 'expired')->where('s.ends_at', '>', $now->copy()->subDays(RefreshRenewalWork::KEEP_ENDED_DAYS))));
    }

    /** True when the subscription behind this alias is on a priced term: free plans are never renewal work. */
    private function paidPlan(string $subscription): string
    {
        return '(select '.BillingCycle::sqlAmountCase($subscription, 'priced').' from plan_versions as priced where priced.id = '.$subscription.'.plan_version_id) > 0';
    }

    /**
     * @param  array<string, int>  $primaryByMonth
     * @param  array<string, int>  $secondaryByMonth
     * @return array<string, mixed>
     */
    private function buildTrendChart(CarbonImmutable $nowIst, array $primaryByMonth, array $secondaryByMonth): array
    {
        $points = [];
        $maxVal = 4;
        for ($i = 11; $i >= 0; $i--) {
            $m = $nowIst->subMonthsNoOverflow($i)->startOfMonth();
            $ym = $m->format('Y-m');
            $p = $primaryByMonth[$ym] ?? 0;
            $s = $secondaryByMonth[$ym] ?? 0;
            $maxVal = max($maxVal, $p, $s);
            $points[] = [
                'short' => $m->format('M'),
                'full' => $m->format('M Y'),
                'enquiries' => $p,
                'conversions' => $s,
            ];
        }

        $niceMax = max(4, (int) (ceil($maxVal / 4) * 4));
        $leftX = 40.0;
        $rightX = 524.0;
        $topY = 16.0;
        $bottomY = 164.0;
        $spanX = $rightX - $leftX;
        $spanY = $bottomY - $topY;

        $pCoords = [];
        $sCoords = [];
        foreach ($points as $idx => &$pt) {
            $x = round($leftX + ($spanX * ($idx / 11)), 1);
            $ey = round($bottomY - (($pt['enquiries'] / $niceMax) * $spanY), 1);
            $cy = round($bottomY - (($pt['conversions'] / $niceMax) * $spanY), 1);
            $pt['x'] = $x;
            $pt['ey'] = $ey;
            $pt['cy'] = $cy;
            $pCoords[] = [$x, $ey];
            $sCoords[] = [$x, $cy];
        }
        unset($pt);

        $pLine = $this->smoothSvgPath($pCoords);
        $sLine = $this->smoothSvgPath($sCoords);

        return [
            'points' => $points,
            'ticks' => [$niceMax, (int) round($niceMax * 0.75), (int) round($niceMax * 0.5), (int) round($niceMax * 0.25), 0],
            'enquiries_line' => $pLine,
            'enquiries_area' => $pLine." L {$rightX} {$bottomY} L {$leftX} {$bottomY} Z",
            'conversions_line' => $sLine,
            'conversions_area' => $sLine." L {$rightX} {$bottomY} L {$leftX} {$bottomY} Z",
        ];
    }

    /**
     * @param  list<array{0: float, 1: float}>  $coords
     */
    private function smoothSvgPath(array $coords): string
    {
        $count = count($coords);
        if ($count === 0) {
            return '';
        }
        $d = "M {$coords[0][0]} {$coords[0][1]}";
        for ($i = 0; $i < $count - 1; $i++) {
            [$x0, $y0] = $coords[$i];
            [$x1, $y1] = $coords[$i + 1];
            $cx = round(($x0 + $x1) / 2, 1);
            $d .= " C {$cx} {$y0}, {$cx} {$y1}, {$x1} {$y1}";
        }

        return $d;
    }

    /**
     * @param  array<string, int>  $buckets
     * @return array<string, mixed>
     */
    private function buildDonutDistribution(array $buckets, int $centerCount, string $centerUnit): array
    {
        $sum = array_sum($buckets);
        $circumference = 251.3;
        $offset = 0.0;
        $segments = [];
        $tones = ['primary', 'secondary', 'tertiary', 'muted'];
        $idx = 0;

        foreach ($buckets as $label => $count) {
            $pct = $sum > 0 ? (int) round(($count / $sum) * 100) : 0;
            $len = $sum > 0 ? round(($count / $sum) * $circumference, 2) : 0.0;
            $segments[] = [
                'label' => $label,
                'count' => $count,
                'pct' => $pct,
                'tone' => $tones[$idx] ?? 'muted',
                'dasharray' => "{$len} {$circumference}",
                'dashoffset' => round(-$offset, 2),
            ];
            $offset += $len;
            $idx++;
        }

        return [
            'total' => $centerCount,
            'unit' => $centerUnit,
            'segments' => $segments,
        ];
    }
}
