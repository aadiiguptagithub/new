<?php

namespace App\Support;

use App\Domain\Billing\PaymentMethods;
use App\Domain\Entitlements\PlanPrice;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Integrations\IntegrationCatalog;
use App\Domain\Integrations\MetaChecklist;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What the bell shows. Two kinds of items: events that just happened to this person (a follow-up is
 * due, a client answered, a quotation was opened, somebody wrote in support, a lead, site visit or
 * BOQ request moved on: see WorkflowAlerts; WhatsApp and lead sources: see ChannelAlerts) and running totals.
 * An event carries a stable "key", and "alert" while it is fresh enough to ring the bell.
 */
class PanelNotifications
{
    /** An event rings only this long after it happened, so an old one never rings late. */
    private const ALERT_MINUTES = 120;

    private const EVENT_DAYS = 7;

    /** A site visit is announced a little before it starts, so there is time to leave. */
    private const VISIT_NOTICE_MINUTES = 30;

    /**
     * An ordinary page only prints the totals, so it opens as fast as before; the bell then asks for
     * the events on its own.
     *
     * @return list<array<string, mixed>>
     */
    public function items(Panel $panel, ?object $account, ?object $activeWorkspace, bool $withEvents = true): array
    {
        $attributes = request()->attributes;
        $cached = $attributes->get('topbar_notifications');
        if (is_array($cached)) {
            return $cached;
        }
        if (! $withEvents) {
            return $this->totals($panel, $account, $activeWorkspace);
        }
        $items = array_merge($this->events($panel, $account, $activeWorkspace), $this->totals($panel, $account, $activeWorkspace));
        // Leads that no longer come in must not hide under a day's follow-ups.
        usort($items, static fn (array $a, array $b): int => (int) isset($b['urgent']) <=> (int) isset($a['urgent']));
        $attributes->set('topbar_notifications', $items);

        return $items;
    }

    /** Changes only when an item appears or disappears, not when a label on it is worded differently. */
    public static function signature(array $items): string
    {
        $events = array_filter($items, static fn (array $item): bool => isset($item['key']));
        $digest = static fn (array $list, string $field): string => $list === [] ? '' : substr(hash('sha256', json_encode(array_column($list, $field), JSON_THROW_ON_ERROR)), 0, 40);

        return $items === [] ? '' : $digest(array_diff_key($items, $events), 'title').'.'.$digest($events, 'key');
    }

    /** Whether this list was already marked as read. A page that prints only the totals is judged by those. */
    public static function isRead(array $items, mixed $seen): bool
    {
        [$totals, $events] = explode('.', self::signature($items).'.');
        [$seenTotals, $seenEvents] = explode('.', (is_string($seen) ? $seen : '').'.');

        return $items !== [] && is_string($seen) && $seen !== '' && $totals === $seenTotals && ($events === '' || $events === $seenEvents);
    }

    /** Session key that remembers the last list this person marked as read. */
    public static function seenKey(Panel $panel, int|string|null $tenantId): string
    {
        return 'notifications_seen_sig_'.$panel->value.($panel === Panel::Workspace && $tenantId ? '_'.$tenantId : '');
    }

    private function events(Panel $panel, ?object $account, ?object $activeWorkspace): array
    {
        if ($panel === Panel::Platform) {
            return $account instanceof PlatformUser ? $this->platformEvents($account) : [];
        }
        if ($activeWorkspace === null || ! isset($activeWorkspace->tenant_id)) {
            return [];
        }
        $tenantId = (int) $activeWorkspace->tenant_id;
        $memberId = (int) ($activeWorkspace->membership_id ?? 0);
        $onlyMember = Permission::ViewAllLeads->allowedForMembership($activeWorkspace) ? null : $memberId;
        $events = [];
        $worksLeads = Permission::EditLeads->allowedForMembership($activeWorkspace);
        // A Site Visitor has no leads, but is still told when their own visit is about to start.
        if ($worksLeads || Permission::EditSiteVisits->allowedForMembership($activeWorkspace)) {
            $events = $this->dueTasks($tenantId, $memberId, $worksLeads);
        }
        if ($worksLeads) {
            $events = array_merge($events, $this->clientAnswers($tenantId, $onlyMember));
        }
        if ($account !== null) {
            $events = array_merge($events, array_slice(request()->attributes->get('workflow_alerts') ?? app(WorkflowAlerts::class)->for($activeWorkspace, (int) $account->id), 0, WorkflowAlerts::LIMIT),
                request()->attributes->get('channel_alerts') ?? app(ChannelAlerts::class)->for($activeWorkspace, (int) $account->id));
        }
        if (Permission::ManageCompany->allowedForMembership($activeWorkspace) && $account !== null) {
            $events = array_merge($events, $this->supportMessages(Panel::Workspace, (int) $account->id, $tenantId));
        }

        return $events;
    }

    /**
     * This person's own follow-ups that are due now, and site visits that start soon. Someone who does not
     * work leads gets the visits only, and is sent to the visit instead of the lead page.
     */
    private function dueTasks(int $tenantId, int $memberId, bool $worksLeads = true): array
    {
        $clock = WorkScheduleClock::current();

        return $clock->active(DB::table('lead_tasks as task')
            ->join('leads as lead', fn ($join) => $join->on('lead.id', '=', 'task.lead_id')->on('lead.tenant_id', '=', 'task.tenant_id'))
            ->where('task.tenant_id', $tenantId)->where('task.assignee_id', $memberId)->whereNull('lead.archived_at'))
            ->when(! $worksLeads, fn (Builder $rows) => $rows->where('task.kind', 'site_visit'))
            ->where(fn (Builder $due) => $due->where('task.starts_at', '<=', $clock->now)
                ->orWhere(fn (Builder $visit) => $visit->where('task.kind', 'site_visit')->where('task.starts_at', '<=', $clock->now->addMinutes(self::VISIT_NOTICE_MINUTES))))
            ->where('task.starts_at', '>', $clock->now->subDays(self::EVENT_DAYS))
            ->orderByDesc('task.starts_at')->orderByDesc('task.id')->limit(5)
            ->get(['task.public_id', 'task.kind', 'task.title', 'task.starts_at', 'task.snoozed_until', 'task.location', 'lead.public_id as lead_id', 'lead.url_reference as lead_url_reference', 'lead.name as lead_name'])
            ->map(function (object $task) use ($worksLeads): array {
                $visit = $task->kind === 'site_visit';
                $dueAt = CarbonImmutable::parse((string) max($task->starts_at, (string) $task->snoozed_until), 'UTC');
                $time = DisplayTime::format($task->starts_at, 'd M, g:i a');

                return [
                    'key' => 'task:'.$task->public_id.':'.$dueAt->timestamp,
                    'alert' => $this->fresh($visit ? $dueAt->subMinutes(self::VISIT_NOTICE_MINUTES) : $dueAt),
                    'icon' => $visit ? 'pin' : 'phone',
                    'tag' => $visit ? 'Site visit' : 'Follow-up due',
                    'title' => ($visit ? 'Site visit: ' : 'Call ').$task->lead_name,
                    'meta' => trim(($visit ? (string) $task->location : (string) $task->title)) ?: 'Open the lead to continue',
                    'time' => $time,
                    'href' => $worksLeads
                        ? route('workspace.leads.show', FriendlyUrl::ref($task->lead_url_reference ?? null, (string) $task->lead_id, (string) $task->lead_name))
                        : route('workspace.site-visits.show', ['lead' => $task->lead_id, 'task' => $task->public_id]),
                ];
            })->all();
    }

    private function clientAnswers(int $tenantId, ?int $onlyMember): array
    {
        return DB::table('lead_form_responses as answer')
            ->join('leads as lead', fn ($join) => $join->on('lead.id', '=', 'answer.lead_id')->on('lead.tenant_id', '=', 'answer.tenant_id'))
            ->where('answer.tenant_id', $tenantId)->whereNotNull('answer.share_id')->whereNull('lead.archived_at')
            ->where('answer.created_at', '>', now()->subDays(self::EVENT_DAYS))
            ->when($onlyMember !== null, fn (Builder $rows) => $rows->where('lead.assignee_id', $onlyMember))
            ->orderByDesc('answer.id')->limit(3)
            ->get(['answer.id', 'answer.created_at', 'lead.public_id as lead_id', 'lead.url_reference as lead_url_reference', 'lead.name as lead_name'])
            ->map(fn (object $answer): array => [
                'key' => 'answers:'.$answer->id,
                'alert' => $this->fresh($answer->created_at),
                'icon' => 'form',
                'tag' => 'Questionnaire',
                'title' => $answer->lead_name.' filled the questionnaire',
                'meta' => 'Read the answers on the lead',
                'time' => DisplayTime::format($answer->created_at, 'd M, g:i a'),
                'href' => route('workspace.leads.show', ['lead' => FriendlyUrl::ref($answer->lead_url_reference ?? null, (string) $answer->lead_id, (string) $answer->lead_name), 'tab' => 'requirements']),
            ])->all();
    }

    /** The newest unread message of each support chat, written by the other side. */
    private function supportMessages(Panel $panel, int $actorId, ?int $tenantId): array
    {
        $latest = DB::table('support_messages as message')
            ->leftJoin('support_reads as seen', fn ($join) => $join->on('seen.ticket_id', '=', 'message.ticket_id')
                ->where('seen.panel', $panel->value)->where('seen.actor_id', $actorId))
            ->when($tenantId !== null, fn (Builder $rows) => $rows->where('message.tenant_id', $tenantId))
            ->whereNotNull($panel === Panel::Workspace ? 'message.platform_user_id' : 'message.user_id')
            ->where('message.created_at', '>', now()->subDays(self::EVENT_DAYS))
            ->whereRaw('message.id > COALESCE(seen.last_message_id, 0)')
            ->groupBy('message.ticket_id')->orderByRaw('MAX(message.id) DESC')->limit(3)->selectRaw('MAX(message.id) as id');

        return DB::table('support_messages as message')->joinSub($latest, 'latest', 'latest.id', '=', 'message.id')
            ->join('support_tickets as ticket', 'ticket.id', '=', 'message.ticket_id')
            ->join('tenants as tenant', 'tenant.id', '=', 'message.tenant_id')
            ->orderByDesc('message.id')
            ->get(['message.id', 'message.body', 'message.attachment_name', 'message.created_at', 'ticket.public_id', 'ticket.url_reference', 'ticket.subject', 'tenant.name as company'])
            ->map(fn (object $message): array => [
                'key' => 'chat:'.$message->id,
                'alert' => $this->fresh($message->created_at),
                'icon' => 'message',
                'tag' => $panel === Panel::Workspace ? 'Support reply' : 'Support message',
                'title' => $panel === Panel::Workspace ? 'Support replied: '.$message->subject : $message->company.' wrote in support',
                'meta' => Str::limit(trim((string) preg_replace('/\s+/', ' ', $message->body !== '' ? $message->body : (string) $message->attachment_name)), 90),
                'time' => DisplayTime::format($message->created_at, 'd M, g:i a'),
                'href' => route($panel === Panel::Workspace ? 'workspace.tickets.chat.show' : 'platform.tickets.show', FriendlyUrl::ref($message->url_reference ?? null, (string) $message->public_id, (string) $message->subject)),
            ])->all();
    }

    private function platformEvents(PlatformUser $account): array
    {
        $support = Permission::ManageSupport->allowed(Panel::Platform, $account->role);
        $events = [];
        if (Permission::ManageFinance->allowed(Panel::Platform, $account->role)) {
            $events = DB::table('manual_subscription_payments as payment')
                ->join('tenants as tenant', 'tenant.id', '=', 'payment.tenant_id')
                ->join('plan_versions as version', 'version.id', '=', 'payment.plan_version_id')
                ->leftJoin('support_tickets as ticket', 'ticket.id', '=', 'payment.support_ticket_id')
                ->where('payment.state', 'pending')->whereNotNull('payment.submitted_by')
                ->orderByDesc('payment.id')->limit(4)
                ->get(['payment.public_id', 'payment.amount_minor', 'payment.created_at', 'tenant.name as company', 'version.name as plan', 'ticket.public_id as ticket_id', 'ticket.url_reference as ticket_url_reference'])
                ->map(fn (object $payment): array => [
                    'key' => 'payment:'.$payment->public_id,
                    'alert' => $this->fresh($payment->created_at),
                    'icon' => 'receipt',
                    'tag' => 'Payment to verify',
                    'title' => $payment->company.' paid ₹'.PlanPrice::format((int) $payment->amount_minor).' by bank transfer',
                    'meta' => $payment->plan.' · verify by '.DisplayTime::parse($payment->created_at)?->addHours(PaymentMethods::VERIFY_WITHIN_HOURS)->format('d M, g:i a'),
                    'time' => DisplayTime::format($payment->created_at, 'd M, g:i a'),
                    'href' => $support && $payment->ticket_id !== null ? route('platform.tickets.show', $payment->ticket_url_reference ?? $payment->ticket_id) : route('platform.manual-payments.index'),
                ])->all();
        }

        return $support ? array_merge($events, $this->supportMessages(Panel::Platform, (int) $account->id, null)) : $events;
    }

    private function fresh(\DateTimeInterface|string|null $happenedAt): bool
    {
        return $happenedAt !== null && CarbonImmutable::parse($happenedAt, 'UTC')->greaterThan(now()->subMinutes(self::ALERT_MINUTES));
    }

    /** Running totals: announcements, work due today, open chats, reviews that are waiting. */
    private function totals(Panel $panel, ?object $account, ?object $activeWorkspace): array
    {
        $topbarNotifications = [];
        $now = now();
        if ($panel === Panel::Workspace && $activeWorkspace !== null && isset($activeWorkspace->tenant_id)) {
            $tenantId = (int) $activeWorkspace->tenant_id;
            $attrs = request()->attributes;
            $canEditLeads = Permission::EditLeads->allowedForMembership($activeWorkspace);
            $canManageCompany = Permission::ManageCompany->allowedForMembership($activeWorkspace);
            $needAnnouncements = ! $attrs->has('workspace_announcements_count');
            $needDueTasks = $canEditLeads && ! $attrs->has('workspace_due_tasks_count');
            $needOpenTickets = $canManageCompany && ! $attrs->has('workspace_open_tickets_count');
            $givesOutLeads = WorkflowAlerts::givesOutLeads($activeWorkspace);
            $needOwnerless = $givesOutLeads && ! $attrs->has('workspace_ownerless_leads_count');
            $needRefused = $canManageCompany && ! $attrs->has('workspace_refused_connection');

            if ($needAnnouncements || $needDueTasks || $needOpenTickets || $needOwnerless || $needRefused) {
                $wsAlertQuery = DB::query();
                if ($needAnnouncements) {
                    $wsAlertQuery->selectSub(
                        WorkspaceAnnouncements::visibleForTenant($tenantId, $now)->selectRaw('COUNT(*)'),
                        'announcements'
                    );
                }
                if ($needDueTasks) {
                    $canViewAll = Permission::ViewAllLeads->allowedForMembership($activeWorkspace);
                    $memberId = (int) ($activeWorkspace->membership_id ?? 0);
                    $wsAlertQuery->selectSub(
                        WorkScheduleClock::current()->dueByTonight($tenantId, $canViewAll ? null : $memberId)->selectRaw('COUNT(*)'),
                        'due_tasks'
                    );
                }
                if ($needOpenTickets) {
                    $wsAlertQuery->selectSub(
                        DB::table('support_tickets')
                            ->where('tenant_id', $tenantId)
                            ->where('state', 'open')
                            ->selectRaw('COUNT(*)'),
                        'open_tickets'
                    );
                }
                if ($needOwnerless) {
                    $wsAlertQuery->selectSub(WorkflowAlerts::leadsWithoutOwnerQuery($tenantId)->selectRaw('COUNT(*)'), 'ownerless_leads');
                }
                if ($needRefused) {
                    $wsAlertQuery->selectSub(DB::table('integration_connections')->where('tenant_id', $tenantId)->where('status', 'needs_attention')
                        ->whereIn('provider', ['meta_ads', 'meta_capi', 'google_oci'])->selectRaw('MIN(provider)'), 'refused_connection');
                    $wsAlertQuery->selectSub(DB::table('integration_connections')->where('tenant_id', $tenantId)->where('provider', 'meta_ads')->where('status', 'connected')
                        ->selectRaw("MIN(NULLIF(CAST(JSON_UNQUOTE(JSON_EXTRACT(settings, '$.health.expires_at')) AS UNSIGNED), 0))"), 'meta_token_ends');
                    // The token works, but Meta does not give out the leads of a page: "trouble" is about its forms, "leads" about the leads.
                    $wsAlertQuery->selectSub(DB::table('integration_connections')->where('tenant_id', $tenantId)->where('provider', 'meta_ads')->where('status', 'connected')
                        ->whereRaw("JSON_SEARCH(JSON_EXTRACT(sync_state, '$.pages.*.leads.kind', '$.pages.*.trouble.kind'), 'one', 'permission') IS NOT NULL")
                        ->selectRaw('COUNT(*)'), 'meta_leads_refused');
                }
                $wsAlertRow = $wsAlertQuery->first();
                if ($needRefused) {
                    $attrs->set('workspace_refused_connection', $wsAlertRow->refused_connection ?? null);
                    $attrs->set('workspace_meta_token_ends', (int) ($wsAlertRow->meta_token_ends ?? 0));
                    $attrs->set('workspace_meta_leads_refused', (int) ($wsAlertRow->meta_leads_refused ?? 0) > 0);
                }
                if ($needOwnerless) {
                    $attrs->set('workspace_ownerless_leads_count', (int) ($wsAlertRow->ownerless_leads ?? 0));
                }
                if ($needAnnouncements) {
                    $attrs->set('workspace_announcements_count', (int) ($wsAlertRow->announcements ?? 0));
                }
                if ($needDueTasks) {
                    $attrs->set('workspace_due_tasks_count', (int) ($wsAlertRow->due_tasks ?? 0));
                }
                if ($needOpenTickets) {
                    $attrs->set('workspace_open_tickets_count', (int) ($wsAlertRow->open_tickets ?? 0));
                }
            }

            $announcementCount = (int) $attrs->get('workspace_announcements_count', 0);
            if ($announcementCount > 0) {
                $topbarNotifications[] = [
                    'icon' => 'megaphone',
                    'tag' => 'Announcements',
                    'title' => $announcementCount === 1 ? '1 active platform announcement' : "{$announcementCount} active platform announcements",
                    'meta' => 'Tap to read the latest workspace notice',
                    'time' => 'Live',
                    'href' => route('workspace.announcements.support'),
                ];
            }

            if ($canEditLeads) {
                $dueTaskCount = (int) $attrs->get('workspace_due_tasks_count', 0);
                if ($dueTaskCount > 0) {
                    $topbarNotifications[] = [
                        'icon' => 'calendar',
                        'tag' => "Today's Work",
                        'title' => $dueTaskCount === 1 ? '1 follow-up or site visit due' : "{$dueTaskCount} follow-ups & site visits due",
                        'meta' => "Review pending tasks in Today's Work",
                        'time' => 'Today',
                        'href' => route('workspace.work.friendly'),
                    ];
                }
            }

            $ownerlessCount = $givesOutLeads ? (int) $attrs->get('workspace_ownerless_leads_count', 0) : 0;
            if ($ownerlessCount > 0) {
                $topbarNotifications[] = [
                    'icon' => 'group',
                    'tag' => 'Leads without owner',
                    'title' => $ownerlessCount === 1 ? '1 lead has no owner' : "{$ownerlessCount} leads have no owner",
                    'meta' => 'Assign them so that somebody calls the client',
                    'time' => 'Open',
                    'href' => route('workspace.leads.index', ['assignment' => 'unassigned']),
                ];
            }

            if ($canManageCompany) {
                $refused = $attrs->get('workspace_refused_connection');
                if (is_string($refused)) {
                    $topbarNotifications[] = [
                        'urgent' => true,
                        'icon' => 'plug',
                        'tag' => 'Integrations',
                        'title' => IntegrationCatalog::find($refused)['name'].' needs a new sign-in',
                        'meta' => $refused === 'meta_ads' ? 'New ad leads are not coming in' : 'Lead updates are not being sent',
                        'time' => 'Open',
                        'href' => route('workspace.integrations.provider', ['provider' => $refused]),
                    ];
                }
                if ($refused !== 'meta_ads' && $attrs->get('workspace_meta_leads_refused') === true) {
                    $topbarNotifications[] = [
                        'urgent' => true,
                        'icon' => 'plug',
                        'tag' => 'Integrations',
                        'title' => 'Meta does not give access to your leads',
                        'meta' => 'New ad leads wait there until the permission is back',
                        'time' => 'Open',
                        'href' => route('workspace.integrations.provider', ['provider' => 'meta_ads']),
                    ];
                }
                $tokenEnds = (int) $attrs->get('workspace_meta_token_ends', 0);
                if ($refused !== 'meta_ads' && $tokenEnds > 0 && $tokenEnds < now()->addDays(MetaChecklist::TOKEN_WARNING_DAYS)->timestamp) {
                    $lastDay = CarbonImmutable::createFromTimestamp($tokenEnds);
                    $topbarNotifications[] = [
                        'urgent' => true,
                        'icon' => 'plug',
                        'tag' => 'Integrations',
                        'title' => $lastDay->isPast() ? 'The Meta access token has ended' : 'The Meta access token ends on '.DisplayTime::format($lastDay, 'd M'),
                        'meta' => 'Save a new token, or ad leads stop coming in',
                        'time' => 'Open',
                        'href' => route('workspace.integrations.provider', ['provider' => 'meta_ads']),
                    ];
                }
                $openTicketCount = (int) $attrs->get('workspace_open_tickets_count', 0);
                if ($openTicketCount > 0) {
                    $topbarNotifications[] = [
                        'icon' => 'message',
                        'tag' => 'Support Chat',
                        'title' => $openTicketCount === 1 ? '1 active support conversation' : "{$openTicketCount} active support conversations",
                        'meta' => 'Open live support chat inbox',
                        'time' => 'Open',
                        'href' => route('workspace.tickets.support'),
                    ];
                }
            }
        } elseif ($panel === Panel::Platform && $account instanceof PlatformUser) {
            $platformAccount = $account;
            $canPlatformSupport = Permission::ManageSupport->allowed(Panel::Platform, $platformAccount->role);
            $canPlatformFinance = Permission::ManageFinance->allowed(Panel::Platform, $platformAccount->role);
            $canPlatformRenewals = in_array($platformAccount->role, ['owner', 'operations'], true);
            if (($canPlatformSupport || $canPlatformFinance || $canPlatformRenewals)) {
                $attrs = request()->attributes;
                $needTickets = $canPlatformSupport && ! $attrs->has('platform_open_tickets_count');
                $needPayments = $canPlatformFinance && (! $attrs->has('platform_pending_payments_count') || ! $attrs->has('platform_pending_refunds_count'));
                $needRenewals = $canPlatformRenewals && ! $attrs->has('platform_renewals_due_count');

                if ($needTickets || $needPayments || $needRenewals) {
                    $alertQuery = DB::query();
                    if ($needTickets) {
                        $alertQuery->selectSub(DB::table('support_tickets')->where('state', 'open')->selectRaw('count(*)'), 'open_tickets');
                    }
                    if ($needPayments) {
                        $alertQuery->selectSub(DB::table('manual_subscription_payments')->where('state', 'pending')->selectRaw('count(*)'), 'pending_payments')
                            ->selectSub(DB::table('saas_refunds')->where('state', 'pending')->selectRaw('count(*)'), 'pending_refunds');
                    }
                    if ($needRenewals) {
                        $alertQuery->selectSub(
                            DB::table('renewal_work as rw')
                                ->join('tenants as rwt', 'rwt.id', '=', 'rw.tenant_id')
                                ->join('tenant_subscriptions as rws', 'rws.id', '=', 'rw.subscription_id')
                                ->whereNull('rw.resolved_at')
                                ->where('rwt.status', 'active')
                                ->whereNotIn('rws.status', ['suspended', 'expired'])
                                ->where('rw.due_at', '<=', $now->copy()->addDays(7))
                                ->selectRaw('count(*)'),
                            'renewals_due'
                        );
                    }
                    $alertRow = $alertQuery->first();
                    if ($needTickets) {
                        $attrs->set('platform_open_tickets_count', (int) ($alertRow->open_tickets ?? 0));
                    }
                    if ($needPayments) {
                        $attrs->set('platform_pending_payments_count', (int) ($alertRow->pending_payments ?? 0));
                        $attrs->set('platform_pending_refunds_count', (int) ($alertRow->pending_refunds ?? 0));
                    }
                    if ($needRenewals) {
                        $attrs->set('platform_renewals_due_count', (int) ($alertRow->renewals_due ?? 0));
                    }
                }

                if ($canPlatformSupport) {
                    $openTicketCount = (int) $attrs->get('platform_open_tickets_count', 0);
                    if ($openTicketCount > 0) {
                        $topbarNotifications[] = [
                            'icon' => 'message',
                            'tag' => 'Support Desk',
                            'title' => $openTicketCount === 1 ? '1 open customer conversation' : "{$openTicketCount} open customer conversations",
                            'meta' => 'Open customer support inbox',
                            'time' => 'Open',
                            'href' => route('platform.tickets.index', ['state' => 'open']),
                        ];
                    }
                }
                if ($canPlatformFinance) {
                    $pendingPayCount = (int) $attrs->get('platform_pending_payments_count', 0);
                    if ($pendingPayCount > 0) {
                        $topbarNotifications[] = [
                            'icon' => 'receipt',
                            'tag' => 'Manual Payments',
                            'title' => $pendingPayCount === 1 ? '1 manual payment awaiting review' : "{$pendingPayCount} manual payments awaiting review",
                            'meta' => 'Verify received subscription funds',
                            'time' => 'Pending',
                            'href' => route('platform.manual-payments.index'),
                        ];
                    }
                    $pendingRefundCount = (int) $attrs->get('platform_pending_refunds_count', 0);
                    if ($pendingRefundCount > 0) {
                        $topbarNotifications[] = [
                            'icon' => 'card',
                            'tag' => 'Refund Review',
                            'title' => $pendingRefundCount === 1 ? '1 customer refund awaiting review' : "{$pendingRefundCount} customer refunds awaiting review",
                            'meta' => 'Approve or reject refund requests',
                            'time' => 'Pending',
                            'href' => route('platform.saas-refunds.index'),
                        ];
                    }
                }
                if ($canPlatformRenewals) {
                    $renewalsDueCount = (int) $attrs->get('platform_renewals_due_count', 0);
                    if ($renewalsDueCount > 0) {
                        $topbarNotifications[] = [
                            'icon' => 'calendar',
                            'tag' => 'Renewals Due',
                            'title' => $renewalsDueCount === 1 ? '1 renewal or trial due in 7 days' : "{$renewalsDueCount} renewals & trials due in 7 days",
                            'meta' => 'Open renewals & follow-up queue',
                            'time' => '7 days',
                            'href' => route('platform.renewals.index'),
                        ];
                    }
                }
            }
        }

        return $topbarNotifications;
    }
}
