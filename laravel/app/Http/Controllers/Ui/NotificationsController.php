<?php

namespace App\Http\Controllers\Ui;

use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Support\SupportTickets;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\PanelResolver;
use App\Support\BoqFlowAlerts;
use App\Support\ChannelAlerts;
use App\Support\DisplayTime;
use App\Support\FriendlyUrl;
use App\Support\PanelNotifications;
use App\Support\WorkflowAlerts;
use App\Support\WorkScheduleClock;
use App\Support\WorkspaceAnnouncements;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

final class NotificationsController
{
    public function __invoke(Request $request, TenantContext $tenant, SupportTickets $support): View
    {
        $panel = PanelResolver::forRequest($request);
        $workspace = $panel === Panel::Workspace;
        if ($workspace) {
            Gate::authorize(Permission::ReadWorkspace->value);
        }

        $now = now();
        $canSupport = Gate::allows(($workspace ? Permission::ManageCompany : Permission::ManageSupport)->value);
        $canLeads = $workspace && Gate::allows(Permission::EditLeads->value);
        // Quotation openings go to the BOQ desk, to the BOQ Maker of the lead and to whoever handles the lead.
        $quoteOpenRows = $workspace && $request->attributes->get('membership') !== null ? BoqFlowAlerts::opensQuery($request->attributes->get('membership')) : null;
        $canBoq = $quoteOpenRows !== null;
        $canFinance = ! $workspace && Gate::allows(Permission::ManageFinance->value);
        $canRenewals = ! $workspace && Gate::allows('viewAny', Tenant::class);

        $notices = $workspace ? WorkspaceAnnouncements::visibleForTenant($tenant->id(), $now)
            ->orderByDesc('pa.published_at')
            ->orderByDesc('pa.id')
            ->limit(10)
            ->get(['pa.title', 'pa.message', 'pa.published_at'])
            ->map(function (object $notice): object {
                $notice->published_label = $notice->published_at
                    ? DisplayTime::format($notice->published_at, 'd M Y, g:i a', true)
                    : '';

                return $notice;
            }) : collect();

        $tickets = $canSupport ? $support->listing($panel)
            ->where('state', 'open')
            ->latest('updated_at')
            ->latest('id')
            ->limit(10)
            ->get(['public_id', 'url_reference', 'subject', 'updated_at'])
            ->map(function (object $ticket) use ($workspace): object {
                $ticket->updated_label = $ticket->updated_at
                    ? DisplayTime::format($ticket->updated_at, 'd M Y, g:i a', true)
                    : '';
                $friendly = FriendlyUrl::ref($ticket->url_reference ?? null, (string) $ticket->public_id, (string) $ticket->subject);
                $ticket->chat_url = $workspace
                    ? route('workspace.tickets.show', $friendly)
                    : route('platform.tickets.show', $friendly);

                return $ticket;
            }) : collect();

        $activeMembership = $workspace ? $request->attributes->get('membership') : null;
        $currentMemberId = isset($activeMembership->membership_id)
            ? (int) $activeMembership->membership_id
            : (isset($activeMembership->id) ? (int) $activeMembership->id : 0);
        $canViewAllLeads = $workspace && Gate::allows(Permission::ViewAllLeads->value);

        $dueTasks = collect();
        if ($canLeads) {
            $tenantId = $tenant->id();
            $dueTasks = WorkScheduleClock::current()->dueByTonight($tenantId, $canViewAllLeads ? null : $currentMemberId)
                ->orderBy('task.starts_at')
                ->limit(8)
                ->get([
                    'task.title',
                    'task.kind',
                    'task.starts_at',
                    'lead.public_id as lead_public_id',
                    'lead.url_reference as lead_url_reference',
                    'lead.name as lead_name',
                ])
                ->map(function (object $task): object {
                    $startsUtc = $task->starts_at ? CarbonImmutable::parse((string) $task->starts_at, 'UTC') : null;
                    $task->starts_label = $startsUtc ? DisplayTime::format($startsUtc, 'd M, g:i a', true) : 'Today';
                    $task->is_overdue = $startsUtc !== null && $startsUtc->lessThan(now());
                    $task->lead_url = route('workspace.leads.show', FriendlyUrl::ref($task->lead_url_reference ?? null, (string) $task->lead_public_id, (string) $task->lead_name));

                    return $task;
                });
        }

        $clientAnswers = $canLeads ? DB::table('lead_form_responses as answer')
            ->join('leads as lead', fn ($j) => $j->on('lead.id', '=', 'answer.lead_id')->on('lead.tenant_id', '=', 'answer.tenant_id'))
            ->where('answer.tenant_id', $tenant->id())->whereNotNull('answer.share_id')->whereNull('lead.archived_at')
            ->where('answer.created_at', '>', now()->subDays(30))
            ->when(! $canViewAllLeads, fn ($q) => $q->where('lead.assignee_id', $currentMemberId))
            ->orderByDesc('answer.id')->limit(6)
            ->get(['answer.created_at', 'lead.public_id as lead_public_id', 'lead.url_reference as lead_url_reference', 'lead.name as lead_name'])
            ->map(function (object $answer): object {
                $answer->received_label = DisplayTime::format($answer->created_at, 'd M, g:i a', true);
                $answer->lead_url = route('workspace.leads.show', ['lead' => FriendlyUrl::ref($answer->lead_url_reference ?? null, (string) $answer->lead_public_id, (string) $answer->lead_name), 'tab' => 'requirements']);

                return $answer;
            }) : collect();

        $quoteOpens = collect();
        if ($quoteOpenRows !== null) {
            $quoteOpens = $quoteOpenRows->limit(6)
                ->get([
                    'quote.public_id',
                    'quote.number',
                    'quote.edition',
                    'quote.grand_total_minor',
                    'lead.name as lead_name',
                    'lead.public_id as lead_id',
                    'lead.url_reference as lead_url_reference',
                    'given.maker_id',
                    'delivery.open_count',
                    'delivery.last_opened_at',
                ])
                ->map(function (object $row) use ($activeMembership): object {
                    $row->opened_label = $row->last_opened_at
                        ? DisplayTime::format($row->last_opened_at, 'd M, g:i a', true)
                        : 'Viewed';
                    $row->quote_url = BoqFlowAlerts::quotationUrl($row, $activeMembership);

                    return $row;
                });
        }

        $pendingPayments = $canFinance ? DB::table('manual_subscription_payments as mp')
            ->join('tenants as t', 't.id', '=', 'mp.tenant_id')
            ->where('mp.state', 'pending')
            ->orderByDesc('mp.id')
            ->limit(8)
            ->get(['mp.public_id', 'mp.method', 'mp.amount_minor', 'mp.currency', 'mp.created_at', 't.name as company_name']) : collect();

        $pendingRefunds = $canFinance ? DB::table('saas_refunds as rf')
            ->join('saas_invoices as inv', fn ($j) => $j->on('inv.id', '=', 'rf.invoice_id')->on('inv.tenant_id', '=', 'rf.tenant_id'))
            ->where('rf.state', 'pending')
            ->orderByDesc('rf.id')
            ->limit(8)
            ->get(['rf.public_id', 'rf.amount_minor', 'inv.currency', 'rf.created_at', 'inv.number as invoice_number', 'inv.company_name']) : collect();

        $renewalsDue = $canRenewals ? DB::table('renewal_work as rw')
            ->join('tenants as t', 't.id', '=', 'rw.tenant_id')
            ->join('tenant_subscriptions as s', 's.id', '=', 'rw.subscription_id')
            ->join('plan_versions as pv', 'pv.id', '=', 's.plan_version_id')
            ->whereNull('rw.resolved_at')
            ->where('t.status', 'active')
            ->whereNotIn('s.status', ['suspended', 'expired'])
            ->where('rw.due_at', '<=', $now->copy()->addDays(7))
            ->orderBy('rw.due_at')
            ->limit(8)
            ->get(['rw.kind', 'rw.due_at', 't.name as company_name', 'pv.name as plan_name']) : collect();

        $workflowAlerts = $activeMembership !== null ? app(WorkflowAlerts::class)->for($activeMembership, (int) $request->user()->id, 20) : [];
        // The bell on this page rings for the same steps, so it does not look them up again.
        $request->attributes->set('workflow_alerts', $workflowAlerts);
        $channelAlerts = $activeMembership !== null ? app(ChannelAlerts::class)->for($activeMembership, (int) $request->user()->id) : [];
        $request->attributes->set('channel_alerts', $channelAlerts);

        return view('ui.notifications', [
            'panel' => $panel,
            'account' => $request->user(),
            'notices' => $notices,
            'tickets' => $tickets,
            'dueTasks' => $dueTasks,
            'clientAnswers' => $clientAnswers,
            'quoteOpens' => $quoteOpens,
            'pendingPayments' => $pendingPayments,
            'pendingRefunds' => $pendingRefunds,
            'renewalsDue' => $renewalsDue,
            'workflowAlerts' => $workflowAlerts,
            'channelAlerts' => $channelAlerts,
            'canSupport' => $canSupport,
            'canLeads' => $canLeads,
            'canBoq' => $canBoq,
            'canFinance' => $canFinance,
            'canRenewals' => $canRenewals,
            'notificationsReadAt' => $request->session()->get(
                'notifications_read_at_'.($workspace ? $panel->value.'_'.$tenant->id() : $panel->value)
            ),
        ]);
    }

    /** The bell asks here every minute. PanelAuthenticate leaves the idle clock and waiting messages alone for it. */
    public function feed(Request $request, PanelNotifications $notifications): JsonResponse
    {
        $panel = PanelResolver::forRequest($request);
        if ($panel === Panel::Workspace) {
            Gate::authorize(Permission::ReadWorkspace->value);
        }
        $membership = $request->attributes->get('membership');

        return response()->json(['html' => view('components.notifications-dropdown', [
            'panel' => $panel,
            'items' => $notifications->items($panel, $request->user(), $membership),
            'tenantId' => $membership->tenant_id ?? null,
        ])->render()])->header('Cache-Control', 'no-store');
    }

    public function markRead(Request $request, TenantContext $tenant): RedirectResponse
    {
        $panel = PanelResolver::forRequest($request);
        if ($panel === Panel::Workspace) {
            Gate::authorize(Permission::ReadWorkspace->value);
        }
        $validated = $request->validate([
            'signature' => ['nullable', 'string', 'max:120'],
        ]);
        $sig = (string) ($validated['signature'] ?? '');
        $suffix = $panel === Panel::Workspace ? $panel->value.'_'.$tenant->id() : $panel->value;
        $request->session()->put('notifications_seen_sig_'.$suffix, $sig);
        $request->session()->put('notifications_read_at_'.$suffix, now()->toIso8601String());
        if ($panel !== Panel::Workspace) {
            $request->session()->put('notifications_seen_sig_'.$panel->value, $sig);
            $request->session()->put('notifications_read_at_'.$panel->value, now()->toIso8601String());
        }

        return redirect()->back()->with('status', 'Notifications marked as read.');
    }
}
