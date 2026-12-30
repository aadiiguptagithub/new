<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Crm\LeadSource;
use App\Domain\Crm\TeamCalls;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Tenancy\WorkspaceRoles;
use App\Support\PerPage;
use App\Support\SpreadsheetText;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class ActivityLogController
{
    private const CATEGORIES = [
        'calls' => ['lead.call', TeamCalls::BOQ, TeamCalls::VISIT],
        'lead' => ['lead.created', 'lead.resubmitted', 'lead.pipeline', 'lead.profile', 'lead.assigned', 'lead.auto_assigned', 'lead.distribution_queued', 'lead.completed', 'lead.archived', 'lead.restored', 'lead.boq_transfer', 'lead.boq_requested', 'lead.boq_cancelled', 'lead.old_work_deleted', 'lead.returning_client', 'lead.client_unlinked', 'lead.converted', 'widget.submitted', 'integration.received'],
        'followups' => ['task.scheduled', 'task.rescheduled', 'task.complete', 'task.cancelled', 'task.handed_over', 'task.snoozed', 'task.resumed', 'task.reassign_requested', 'task.reassign_approved', 'task.reassign_declined', 'lead.no_visit', 'visit.file_added', 'visit.file_removed', 'visit.folder_created', 'visit.folder_renamed', 'visit.folder_deleted'],
        'messaging' => ['lead.conversation', 'questionnaire.shared', 'questionnaire.received', 'questionnaire.revoked'],
    ];

    private const ACTIONS = [
        'lead.call' => 'Call outcome logged',
        TeamCalls::BOQ => 'BOQ team call',
        TeamCalls::VISIT => 'Site visit call',
        'lead.created' => 'Lead created',
        'lead.resubmitted' => 'Lead submitted again',
        'lead.pipeline' => 'Lead stage or assignment updated',
        'lead.profile' => 'Lead profile updated',
        'lead.assigned' => 'Lead assigned',
        'lead.auto_assigned' => 'Lead auto-assigned',
        'lead.distribution_queued' => 'Queued for assignment',
        'lead.completed' => 'Lead handling completed',
        'lead.archived' => 'Lead archived',
        'lead.restored' => 'Lead restored',
        'lead.boq_transfer' => 'BOQ handoff updated',
        'lead.boq_requested' => 'BOQ turned on',
        'lead.boq_cancelled' => 'BOQ turned off',
        'lead.old_work_deleted' => 'Old BOQ, quotations or project deleted',
        'lead.returning_client' => 'Returning client recorded',
        'lead.client_unlinked' => 'Lead taken off a client',
        'lead.converted' => 'Lead converted to project',
        'widget.submitted' => 'Website form submitted',
        'integration.received' => 'Integration enquiry received',
        'task.scheduled' => 'Task scheduled',
        'task.rescheduled' => 'Task rescheduled',
        'task.complete' => 'Task completed',
        'task.cancelled' => 'Task cancelled',
        'task.handed_over' => 'Tasks moved to the new lead owner',
        'task.snoozed' => 'Task snoozed',
        'task.resumed' => 'Task resumed',
        'task.reassign_requested' => 'Task reassignment requested',
        'task.reassign_approved' => 'Task reassignment approved',
        'task.reassign_declined' => 'Task reassignment declined',
        'lead.no_visit' => 'Site visit marked unnecessary',
        'visit.folder_created' => 'Visit folder created',
        'visit.folder_renamed' => 'Visit folder renamed',
        'visit.folder_deleted' => 'Visit folder deleted',
        'visit.file_added' => 'Site visit attachment added',
        'visit.file_removed' => 'Site visit attachment removed',
        'lead.conversation' => 'Conversation note added',
        'questionnaire.shared' => 'Questionnaire shared',
        'questionnaire.received' => 'Questionnaire received',
        'questionnaire.revoked' => 'Questionnaire link revoked',
        'project.metadata' => 'Project or client updated',
    ];

    public function __invoke(Request $request, TenantContext $context)
    {
        Gate::authorize(Permission::EditLeads->value);
        $memberId = (int) ($request->attributes->get('membership')->membership_id ?? 0);
        abort_unless($memberId > 0, 403);
        $tenantId = $context->id();
        // The team's audit trail is for the owner only; "view all leads" covers leads, not other people's activity.
        $teamAllowed = $request->attributes->get('membership')->role === 'owner';
        $canExport = Gate::allows(Permission::ExportLeads->value);
        $filters = $request->validate([
            'scope' => ['nullable', 'in:team,mine'],
            'view' => ['nullable', 'in:list,timeline'],
            'category' => ['nullable', 'in:all,calls,lead,followups,messaging,other'],
            'action' => ['nullable', Rule::in(array_keys(self::ACTIONS))],
            'entity' => ['nullable', 'in:lead,task,visit,questionnaire,project'],
            'user' => ['nullable', 'string', 'max:26', 'regex:/\A(?:system|[0-9A-HJKMNP-TV-Z]{26})\z/i'],
            'role' => ['nullable', Rule::in([...array_keys(WorkspaceRoles::BUILTIN_ROLES), 'custom'])],
            'window' => ['nullable', 'in:all,today,7d,30d,custom'],
            'from' => ['required_if:window,custom', 'nullable', 'date_format:Y-m-d'],
            'to' => ['required_if:window,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => PerPage::VALIDATION_RULE,
            'export' => ['nullable', 'in:csv'],
            'export_scope' => ['nullable', 'in:filtered,complete'],
        ]);
        $exporting = ($filters['export'] ?? null) === 'csv';
        if ($exporting) {
            Gate::authorize(Permission::ExportLeads->value);
        }
        $complete = $exporting && ($filters['export_scope'] ?? '') === 'complete';
        if ($complete) {
            $filters = array_intersect_key($filters, ['scope' => true]);
        }
        $team = $teamAllowed && ($filters['scope'] ?? 'team') === 'team';
        $filters['scope'] = $team ? 'team' : 'mine';
        if (! $team) {
            unset($filters['user'], $filters['role']);
        }
        $filters += ['category' => 'all', 'view' => 'list', 'window' => 'all'];

        $withNames = fn ($q) => $q
            ->join('leads as lead', function ($join): void {
                $join->on('lead.id', '=', 'event.lead_id')->on('lead.tenant_id', '=', 'event.tenant_id');
            })
            ->leftJoin('users as actor', 'actor.id', '=', 'event.user_id');
        // Counting the whole history needs the lead and the person only when a filter asks about them.
        $countsNames = ! $teamAllowed || filled($filters['search'] ?? null);
        $events = DB::table('lead_activity as event')
            ->when($countsNames, $withNames)
            ->where('event.tenant_id', $tenantId)
            ->when(! $teamAllowed, fn ($q) => $q->where('lead.assignee_id', $memberId))
            ->when(! $team, fn ($q) => $q->where('event.user_id', $request->user()->id))
            ->when($filters['action'] ?? null, fn ($q, $action) => $q->where('event.kind', $action))
            // A member with a custom role is stored under a built-in base role: they are "custom", not that base role.
            ->when($filters['role'] ?? null, fn ($q, $role) => $q->whereIn('event.user_id',
                DB::table('memberships')->where('tenant_id', $tenantId)
                    ->when($role === 'custom', fn ($members) => $members->whereNotNull('custom_role_id'), fn ($members) => $members->where('role', $role)->whereNull('custom_role_id'))
                    ->select('user_id')))
            ->when($filters['user'] ?? null, fn ($q, $user) => $user === 'system' ? $q->whereNull('event.user_id') : $q->whereIn('event.user_id',
                DB::table('memberships')->where('tenant_id', $tenantId)->where('public_id', $user)->select('user_id')));

        if (isset($filters['entity'])) {
            $kinds = array_filter(array_keys(self::ACTIONS), fn ($kind) => self::entity($kind) === ucfirst($filters['entity']));
            $events->whereIn('event.kind', $kinds);
        }
        if (filled($filters['search'] ?? null)) {
            $search = $filters['search'];
            $term = '%'.addcslashes($search, '\\%_').'%';
            $kinds = array_keys(array_filter(self::ACTIONS, fn ($label) => Str::contains($label, $search, ignoreCase: true)));
            $events->where(function ($q) use ($term, $kinds, $search): void {
                $q->where('lead.name', 'like', $term)->orWhere('actor.name', 'like', $term)
                    ->orWhere('event.kind', 'like', $term)->orWhere('event.body', 'like', $term)->orWhereIn('event.kind', $kinds);
                if (Str::contains('System', $search, ignoreCase: true)) {
                    $q->orWhereNull('event.user_id');
                }
            });
        }
        $today = CarbonImmutable::today('Asia/Kolkata');
        [$from, $to] = match ($filters['window']) {
            'today' => [$today, $today],
            '7d' => [$today->subDays(6), $today],
            '30d' => [$today->subDays(29), $today],
            'custom' => [CarbonImmutable::parse($filters['from'], 'Asia/Kolkata'), CarbonImmutable::parse($filters['to'], 'Asia/Kolkata')],
            default => [null, null],
        };
        if ($from && $to) {
            $events->where('event.created_at', '>=', $from->utc())->where('event.created_at', '<', $to->addDay()->utc());
        }

        $allKinds = array_merge(...array_values(self::CATEGORIES));
        $counts = [];
        if (! $exporting) {
            $byKind = (clone $events)->select('event.kind')->selectRaw('COUNT(*) AS total')->groupBy('event.kind')->pluck('total', 'kind');
            $counts['all'] = (int) $byKind->sum();
            foreach (self::CATEGORIES as $category => $kinds) {
                $counts[$category] = (int) $byKind->only($kinds)->sum();
            }
            $counts['other'] = $counts['all'] - array_sum(array_intersect_key($counts, self::CATEGORIES));
        }
        if ($filters['category'] === 'other') {
            $events->whereNotIn('event.kind', $allKinds);
        } elseif (isset(self::CATEGORIES[$filters['category']])) {
            $events->whereIn('event.kind', self::CATEGORIES[$filters['category']]);
        }
        $events->when(! $countsNames, $withNames)->select('event.kind', 'event.body', 'event.details', 'event.created_at', 'lead.public_id as lead_public_id',
            'lead.name as lead_name', 'lead.url_reference', 'lead.source', 'actor.name as actor_name')
            ->orderByDesc('event.created_at')->orderByDesc('event.id');

        if ($exporting) {
            return response()->streamDownload(function () use ($events): void {
                $output = fopen('php://output', 'wb');
                fwrite($output, "\xEF\xBB\xBF");
                fputcsv($output, ['Time (IST)', 'Actor', 'Action', 'Entity', 'Lead', 'Summary'], escape: '');
                foreach ($events->cursor() as $record) {
                    $row = self::present($record);
                    $cells = [CarbonImmutable::parse($row->created_at, 'UTC')->setTimezone('Asia/Kolkata')->format('d M Y H:i'), $row->actor_name ?? 'System',
                        $row->action, $row->entity, $row->lead_name, $row->summary];
                    fputcsv($output, array_map(fn ($cell) => SpreadsheetText::safe((string) $cell), $cells), escape: '');
                }
                fclose($output);
            }, $complete ? 'crm-activity-complete.csv' : 'crm-activity-filtered.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return view('workspace.activity.index', [
            'panel' => Panel::Workspace, 'account' => $request->user(), 'teamAllowed' => $teamAllowed, 'team' => $team, 'canExport' => $canExport,
            'filters' => $filters, 'counts' => $counts, 'actions' => self::ACTIONS,
            'rows' => $events->paginate(PerPage::resolve(50, $request), total: $counts[$filters['category']])->withQueryString()->through(self::present(...)),
            'staff' => $team ? DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
                ->where('m.tenant_id', $tenantId)->orderBy('u.name')->get(['m.public_id', 'u.name']) : collect(),
        ]);
    }

    private static function entity(string $kind): string
    {
        return match (Str::before($kind, '.')) {
            'task' => 'Task', 'visit' => 'Visit', 'questionnaire' => 'Questionnaire', 'project' => 'Project', default => 'Lead',
        };
    }

    private static function present(object $row): object
    {
        $data = json_decode((string) $row->details, true) ?: [];
        $text = fn (string $key) => is_string($data[$key] ?? null) ? trim($data[$key]) : '';
        $row->action = self::ACTIONS[$row->kind] ?? Str::headline(str_replace('.', ' ', $row->kind));
        $row->entity = self::entity($row->kind);
        $row->day = CarbonImmutable::parse($row->created_at, 'UTC')->setTimezone('Asia/Kolkata')->toDateString();
        $row->summary = match ($row->kind) {
            'lead.created' => (LeadSource::tryFrom((string) $row->source)?->label() ?? 'Enquiry').' · '.$text('status'),
            'lead.call' => implode(' · ', array_filter([$text('connection'), $text('disposition') ?: Str::headline($text('outcome')), $row->body])),
            TeamCalls::BOQ, TeamCalls::VISIT => implode(' · ', array_filter([($data['picked'] ?? false) ? 'Picked' : 'Not picked', $text('status'), $row->body])),
            'lead.pipeline' => implode(' → ', array_filter([$text('previous_status'), $text('status')])).(($data['automatic'] ?? false) ? ' (automatic)' : ''),
            'lead.conversation' => implode(' · ', array_filter([Str::headline($text('channel')), $row->body])),
            'task.scheduled', 'task.rescheduled' => implode(' · ', array_filter([
                Str::headline($text('kind')),
                $text('starts_at') !== '' ? 'Due '.CarbonImmutable::parse($text('starts_at'), 'UTC')->setTimezone('Asia/Kolkata')->format('d M, g:i a') : '',
            ])),
            'lead.boq_transfer', 'lead.boq_requested', 'lead.boq_cancelled' => (string) $row->body,
            'task.snoozed' => $text('snoozed_until') !== '' ? 'Until '.CarbonImmutable::parse($text('snoozed_until'), 'UTC')->setTimezone('Asia/Kolkata')->format('d M, g:i a') : '',
            'questionnaire.shared', 'questionnaire.received' => $text('questionnaire'),
            default => '',
        };

        return $row;
    }
}
