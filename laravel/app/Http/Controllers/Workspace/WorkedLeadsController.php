<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadJourney;
use App\Domain\Crm\LeadWork;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Support\DisplayTime;
use App\Support\PerPage;
use App\Support\SpreadsheetText;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class WorkedLeadsController
{
    public function __invoke(Request $request, TenantContext $context, LeadDirectory $directory, LeadWork $work, LeadJourney $journey)
    {
        Gate::authorize(Permission::EditLeads->value);
        $memberId = (int) ($request->attributes->get('membership')->membership_id ?? 0);
        abort_unless($memberId > 0, 403);
        $tenantId = $context->id();
        $team = Gate::allows(Permission::ViewAllLeads->value);
        $canExport = Gate::allows(Permission::ExportLeads->value);
        $filters = $request->validate([
            'rep' => ['nullable', 'ulid'],
            'outcome' => ['nullable', 'in:all,connected,interested,missed'],
            'window' => ['nullable', 'in:all,today,7d,30d,custom'],
            'from' => ['required_if:window,custom', 'nullable', 'date_format:Y-m-d'],
            'to' => ['required_if:window,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:120'],
            'export' => ['nullable', 'in:csv'],
            'export_scope' => ['nullable', 'in:filtered,complete'],
            'per_page' => PerPage::VALIDATION_RULE,
        ]);
        if (! $team) {
            unset($filters['rep']);
        }
        $exporting = ($filters['export'] ?? null) === 'csv';
        if ($exporting) {
            Gate::authorize(Permission::ExportLeads->value);
        }
        $complete = $exporting && ($filters['export_scope'] ?? '') === 'complete';
        if ($complete) {
            $filters = [];
        }
        $filters += ['window' => 'all', 'outcome' => 'all'];

        $directoryRows = $directory->list(isset($filters['search']) ? ['search' => $filters['search']] : [])
            ->reorder()->whereNull('lead.archived_at')
            ->when(! $team, fn ($query) => $query->where('lead.assignee_id', $memberId));
        // Which leads count is decided by the join to the directory below, not for every event here.
        $events = DB::table('lead_activity as e')->where('e.tenant_id', $tenantId)
            ->whereIn('e.kind', ['lead.call', 'lead.conversation'])
            ->when(! $team, fn ($query) => $query->where('e.user_id', $request->user()->id))
            ->when($filters['rep'] ?? null, function ($query, $rep) use ($tenantId): void {
                $query->whereIn('e.user_id', DB::table('memberships')->where('tenant_id', $tenantId)->where('public_id', $rep)->select('user_id'));
            });

        $today = CarbonImmutable::today('Asia/Kolkata');
        [$from, $to] = match ($filters['window']) {
            'today' => [$today, $today],
            '7d' => [$today->subDays(6), $today],
            '30d' => [$today->subDays(29), $today],
            'custom' => [CarbonImmutable::parse($filters['from'], 'Asia/Kolkata'), CarbonImmutable::parse($filters['to'], 'Asia/Kolkata')],
            default => [null, null],
        };
        if ($from && $to) {
            $events->where('e.created_at', '>=', $from->utc())->where('e.created_at', '<', $to->addDay()->utc());
        }

        $connected = "(JSON_UNQUOTE(JSON_EXTRACT(e.details, '$.connection')) = 'Connected' OR
            (JSON_UNQUOTE(JSON_EXTRACT(e.details, '$.connection')) IS NULL AND JSON_UNQUOTE(JSON_EXTRACT(e.details, '$.outcome')) IN ('connected', 'callback_requested')))";
        $missed = "(JSON_UNQUOTE(JSON_EXTRACT(e.details, '$.attempt_status')) IN ('not_picked', 'busy') OR JSON_UNQUOTE(JSON_EXTRACT(e.details, '$.outcome')) = 'no_answer' OR JSON_UNQUOTE(JSON_EXTRACT(e.details, '$.connection')) = 'Not connected')";
        $ranked = (clone $events)->select('e.*')->selectRaw(
            "ROW_NUMBER() OVER (PARTITION BY e.lead_id ORDER BY e.created_at, e.id) AS event_position,
             ROW_NUMBER() OVER (PARTITION BY e.lead_id ORDER BY e.created_at DESC, e.id DESC) AS newest,
             ROW_NUMBER() OVER (PARTITION BY e.lead_id ORDER BY (e.kind = 'lead.call') DESC, e.created_at DESC, e.id DESC) AS newest_call,
             ROW_NUMBER() OVER (PARTITION BY e.lead_id ORDER BY (e.body IS NOT NULL AND TRIM(e.body) <> '') DESC, e.created_at DESC, e.id DESC) AS newest_remark"
        );
        $activity = DB::query()->fromSub($ranked, 'e')->select('e.lead_id')->groupBy('e.lead_id')->selectRaw(
            "MAX(CASE WHEN e.newest = 1 THEN e.id END) AS latest_id, MAX(e.created_at) AS last_worked,
             MAX(CASE WHEN e.newest_call = 1 AND e.kind = 'lead.call' THEN e.id END) AS latest_call,
             MAX(CASE WHEN e.newest_remark = 1 AND e.body IS NOT NULL AND TRIM(e.body) <> '' THEN e.id END) AS latest_remark,
             SUM(e.kind = 'lead.call') AS dials,
             SUM(CASE WHEN e.kind = 'lead.call' AND $connected THEN 1 ELSE 0 END) AS connected_dials,
             MAX(CASE WHEN e.kind = 'lead.call' AND $connected THEN e.event_position END) AS last_connected,
             MIN(CASE WHEN e.kind = 'lead.call' AND $missed THEN e.event_position END) AS first_missed"
        );
        $ledger = $directoryRows->joinSub($activity, 'worked', 'worked.lead_id', '=', 'lead.id')
            ->join('lead_activity as touch', function ($join): void {
                $join->on('touch.id', '=', 'worked.latest_id')->on('touch.tenant_id', '=', 'lead.tenant_id');
            })
            ->leftJoin('lead_activity as last_call', function ($join): void {
                $join->on('last_call.id', '=', 'worked.latest_call')->on('last_call.tenant_id', '=', 'lead.tenant_id');
            })
            ->leftJoin('lead_activity as remark', function ($join): void {
                $join->on('remark.id', '=', 'worked.latest_remark')->on('remark.tenant_id', '=', 'lead.tenant_id');
            })
            ->leftJoin('users as worker', 'worker.id', '=', 'touch.user_id');

        match ($filters['outcome']) {
            'connected' => $ledger->whereRaw(str_replace('e.details', 'last_call.details', $connected)),
            'interested' => $ledger->where('last_call.details->disposition', 'Interested'),
            'missed' => $ledger->whereRaw(str_replace('e.details', 'last_call.details', $missed)),
            default => null,
        };
        $summary = (clone $ledger)->select([])->selectRaw(
            'COUNT(*) AS worked, SUM(worked.dials) AS dials, SUM(worked.connected_dials) AS connected,
             SUM(worked.first_missed IS NOT NULL) AS missed_leads, SUM(worked.last_connected > worked.first_missed) AS recovered'
        )->first();
        $ledger->addSelect([
            'worked.last_worked', 'worked.dials', 'worker.name as worker_name', 'touch.kind as touch_kind',
            'touch.details as touch_details', 'last_call.details as call_details', 'last_call.created_at as call_at',
            'remark.body as last_remark',
        ])->orderByDesc('worked.last_worked')->orderByDesc('lead.id');

        if ($exporting) {
            return response()->streamDownload(function () use ($ledger): void {
                $output = fopen('php://output', 'wb');
                fwrite($output, "\xEF\xBB\xBF");
                fputcsv($output, ['Lead', 'Phone', 'Email', 'Last worked by', 'Assigned to', 'Dials', 'Last disposition', 'Activity', 'Last worked (IST)', 'Remark'], escape: '');
                foreach ($ledger->cursor() as $row) {
                    $entry = self::present($row);
                    $cells = [$row->name, $row->phone, $row->email, $row->worker_name, $row->assignee_name, $row->dials,
                        $entry->disposition, $entry->nature, DisplayTime::format($row->last_worked, 'd M Y H:i', true), $row->last_remark];
                    fputcsv($output, array_map(fn ($cell) => SpreadsheetText::safe((string) $cell), $cells), escape: '');
                }
                fclose($output);
            }, $complete ? 'worked-leads-complete.csv' : 'worked-leads-audit.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        // What the first cell of a line shows, the same as in the Leads list.
        $ledger->addSelect(['lead.id', 'lead.created_at', 'lead.intake', 'lead.requirements', 'lead.campaign_id', 'lead.ad_set_id', 'lead.ad_group_id', 'lead.ad_id', 'lead.form_id']);
        $rows = $ledger->paginate(PerPage::resolve(25, $request), total: (int) $summary->worked)->withQueryString()->through(self::present(...));

        return view('workspace.leads.worked', [
            'panel' => Panel::Workspace, 'account' => $request->user(), 'filters' => $filters,
            'team' => $team, 'canExport' => $canExport, 'summary' => $summary,
            'rows' => $rows, 'journeys' => $journey->forLeads($rows->getCollection()->pluck('id')->all()),
            'canViewAllLeads' => $team, 'ownerChoices' => $team ? $work->leadHandlers()->orderBy('user.name')->limit(100)->get() : collect(),
            'currentMemberPublicId' => $request->attributes->get('membership')->membership_public_id ?? null,
            'canSeeBoq' => Gate::any([Permission::ViewBoq->value, Permission::EditBoq->value]), 'canDeleteLeads' => Gate::allows(Permission::DeleteLeads->value),
            'staff' => $team ? $work->members()->orderBy('user.name')->get() : collect(),
        ]);
    }

    private static function present(object $row): object
    {
        $lastCall = $row->call_at ? LeadJourney::formatCallAttempts([(object) [
            'details' => $row->call_details, 'created_at' => $row->call_at,
        ]])[0] ?? null : null;
        $details = json_decode((string) $row->touch_details, true) ?: [];
        $row->disposition = $lastCall->detail_label ?? 'No call logged';
        $row->disposition_tone = match ($lastCall?->status) {
            'picked' => 'green', 'follow_up' => 'amber', 'not_picked', 'rejected' => 'red', default => 'grey',
        };
        $row->nature = $row->touch_kind === 'lead.call' ? 'Call attempt' : match ($details['channel'] ?? '') {
            'whatsapp' => 'WhatsApp note', 'phone' => 'Phone note', 'email' => 'Email note', 'meeting' => 'Meeting note', default => 'Conversation note',
        };

        return $row;
    }
}
