<?php

namespace App\Domain\Crm;

use App\Domain\Boq\BoqQuotations;
use App\Support\WorkScheduleClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class LeadDirectoryFilters
{
    public const DATES = [
        'created' => 'Lead created', 'submitted' => 'Latest submission', 'worked' => 'Last worked',
        'follow' => 'Next follow-up', 'visit' => 'Next site visit',
    ];

    public const OPTIONS = [
        'contact' => ['Contact details', ['phone' => 'Has phone', 'email' => 'Has email', 'both' => 'Phone and email', 'none' => 'No contact']],
        'submissions' => ['Submissions', ['single' => 'Once', 'repeat' => 'Repeat enquiry']],
        'assignment' => ['Assignment', ['auto' => 'Auto', 'manual' => 'Manual', 'queue' => 'Queued', 'unassigned' => 'Unassigned']],
        'stage' => ['Pipeline stage', ['new' => 'New', 'active' => 'Active', 'qualified' => 'Qualified', 'closed' => 'Closed / Lost']],
        'calls' => ['Call attempts', ['none' => 'No calls', 'late' => 'No call in 24 hours', 'any' => 'Called', 'one' => '1 call', 'two' => '2 calls', 'more' => '3+ calls']],
        'call_status' => ['Latest call', ['picked' => 'Picked', 'not_picked' => 'Not picked', 'follow_up' => 'Follow-up', 'rejected' => 'Rejected']],
        'follow_up' => ['Follow-up', ['scheduled' => 'Scheduled', 'unscheduled' => 'Not scheduled', 'overdue' => 'Overdue', 'today' => 'Due today', 'tomorrow' => 'Tomorrow', 'future' => 'After today', 'snoozed' => 'Snoozed']],
        'visit_state' => ['Site visit', ['pending' => 'No visit yet', 'scheduled' => 'Scheduled', 'today' => 'Today', 'upcoming' => 'Upcoming', 'overdue' => 'Overdue', 'rescheduled' => 'Rescheduled', 'completed' => 'Completed', 'approved' => 'Report approved', 'skipped' => 'Not required', 'cancelled' => 'Cancelled']],
        'work_state' => ['Last worked', ['yes' => 'Worked', 'no' => 'Never worked']],
        'remark_state' => ['Last remark', ['yes' => 'Has remark', 'no' => 'No remark']],
        'boq_state' => ['BOQ', ['yes' => 'Created', 'no' => 'Not created', 'off' => 'Not turned on']],
        'quotation' => ['Quotation', ['none' => 'No quotation', 'draft' => 'Draft', 'send_queued' => 'Queued', 'sent' => 'Sent', 'accepted' => 'Accepted', 'rejected' => 'Rejected', 'superseded' => 'Superseded', 'final' => 'Final', 'revised' => 'Revised']],
        'converted' => ['Client & project', ['yes' => 'Converted', 'no' => 'Not converted']],
    ];

    public static function rules(array $input): array
    {
        $rules = ['remark' => ['nullable', 'string', 'max:150'], 'disposition' => ['nullable', 'string', 'max:40']];
        foreach (self::OPTIONS as $key => [, $values]) {
            $rules[$key] = ['nullable', 'string', Rule::in(array_keys($values))];
        }
        foreach (self::DATES as $key => $label) {
            $rules[$key.'_from'] = ['nullable', 'date_format:Y-m-d'];
            $rules[$key.'_to'] = ['nullable', 'date_format:Y-m-d'];
            if (! empty($input[$key.'_from'])) {
                $rules[$key.'_to'][] = 'after_or_equal:'.$key.'_from';
            }
        }

        return $rules;
    }

    /** @param  callable(string): list<int>  $statusIds  the ids of the lead statuses of a stage */
    public static function apply(Builder $rows, array $filters, int $tenantId, callable $statusIds): void
    {
        $f = array_filter($filters, static fn ($v) => $v !== null && $v !== '');
        if (! array_diff_key($f, array_flip(['page', 'view', 'search', 'source', 'status', 'assignee', 'traffic', 'website_page', ...LeadSource::ATTRIBUTION]))) {
            return;
        }
        if (isset($f['stage'])) {
            $rows->whereIn('lead.status_id', $statusIds($f['stage']));
        }
        if (isset($f['contact'])) {
            foreach (['phone', 'email'] as $column) {
                if (in_array($f['contact'], [$column, 'both', 'none'], true)) {
                    $rows->whereRaw("COALESCE(lead.$column, '') ".($f['contact'] === 'none' ? '=' : '<>')." ''");
                }
            }
        }
        if (isset($f['submissions'])) {
            $rows->whereRaw('COALESCE(lead.submission_count, 1) '.($f['submissions'] === 'repeat' ? '>' : '<=').' 1');
        }
        if (isset($f['assignment'])) {
            match ($f['assignment']) {
                'queue' => $rows->whereNull('lead.assignee_id')->whereNotNull('lead.distribution_queued_at'),
                'unassigned' => $rows->whereNull('lead.assignee_id'),
                'auto', 'manual' => $rows->whereNotNull('lead.assignee_id')->whereIn('lead.assignee_id',
                    app(LeadDistributor::class)->distributedMemberIds($tenantId), 'and', $f['assignment'] === 'manual'),
            };
        }

        // Each correlated lookup is added only for the selected filters, before pagination.
        $related = static fn (string $table) => DB::table($table)
            ->whereColumn($table.'.tenant_id', 'lead.tenant_id')->whereColumn($table.'.lead_id', 'lead.id');
        $activity = $related('lead_activity');
        $calls = (clone $activity)->where('kind', 'lead.call');
        if (isset($f['calls'])) {
            match ($f['calls']) {
                'none' => $rows->whereNotExists(clone $calls),
                // Still nobody rang them a day after they came in.
                'late' => $rows->whereNotExists(clone $calls)->whereNotIn('lead.status_id', $statusIds('closed'))->where('lead.created_at', '<=', CarbonImmutable::now('UTC')->subDay()),
                'any' => $rows->whereExists(clone $calls),
                default => $rows->where((clone $calls)->selectRaw('COUNT(*)'), $f['calls'] === 'more' ? '>=' : '=', ['one' => 1, 'two' => 2, 'more' => 3][$f['calls']]),
            };
        }
        if (isset($f['call_status']) || isset($f['disposition'])) {
            $latest = $calls->orderByDesc('id')->limit(1);
            if (isset($f['disposition'])) {
                $rows->where((clone $latest)->select('details->disposition'), '=', $f['disposition']);
            }
            if (isset($f['call_status'])) {
                $rows->where($latest->selectRaw(<<<'SQL'
                    CASE
                        WHEN JSON_UNQUOTE(JSON_EXTRACT(details, '$.attempt_status')) IN ('picked','not_picked','follow_up','rejected') THEN JSON_UNQUOTE(JSON_EXTRACT(details, '$.attempt_status'))
                        WHEN JSON_UNQUOTE(JSON_EXTRACT(details, '$.disposition_kind')) = 'negative' OR JSON_UNQUOTE(JSON_EXTRACT(details, '$.outcome')) IN ('wrong_number','rejected','cancelled')
                            OR JSON_UNQUOTE(JSON_EXTRACT(details, '$.disposition')) IN ('Rejected','Cancelled','Not Interested') THEN 'rejected'
                        WHEN JSON_UNQUOTE(JSON_EXTRACT(details, '$.connection')) = 'Not connected' OR JSON_UNQUOTE(JSON_EXTRACT(details, '$.outcome')) IN ('no_answer','busy') OR JSON_UNQUOTE(JSON_EXTRACT(details, '$.attempt_status')) = 'busy' THEN 'not_picked'
                        WHEN JSON_UNQUOTE(JSON_EXTRACT(details, '$.disposition')) = 'Call Back Later' OR JSON_UNQUOTE(JSON_EXTRACT(details, '$.outcome')) = 'callback_requested' THEN 'follow_up'
                        ELSE 'picked' END
                    SQL), '=', $f['call_status']);
            }
        }
        $remark = (clone $activity)->whereIn('kind', ['lead.call', 'lead.conversation'])->where('body', '<>', '');
        if (isset($f['remark'])) {
            $rows->where((clone $remark)->select('body')->orderByDesc('id')->limit(1), 'like', '%'.addcslashes($f['remark'], '%_\\').'%');
        }
        $work = (clone $activity)->whereNotIn('kind', ['lead.created', 'lead.resubmitted', 'widget.submitted', 'integration.received', 'questionnaire.received']);
        $converted = $related('lead_conversions')->whereNotNull('client_id')->whereNotNull('project_id');
        if (($f['boq_state'] ?? null) === 'off') {
            $rows->whereNull('lead.boq_transferred_at');
            unset($f['boq_state']);
        }
        foreach (['work_state' => $work, 'remark_state' => $remark, 'converted' => $converted,
            'boq_state' => $related('boq_templates')->where('kind', 'scope')] as $key => $query) {
            if (isset($f[$key])) {
                $rows->whereExists(clone $query, 'and', $f[$key] === 'no');
            }
        }
        if (isset($f['quotation'])) {
            // The quotation that speaks for the lead: the final one, else the one still in play, else the newest.
            $quote = BoqQuotations::currentFirst($related('boq_quotations'), 'boq_quotations')->limit(1);
            match ($f['quotation']) {
                'none' => $rows->whereNotExists($quote),
                'final' => $rows->where($quote->selectRaw("status = 'accepted' AND is_final = 1"), '=', 1),
                'revised' => $rows->where($quote->leftJoin('boq_templates as scope', function ($join) {
                    $join->on('scope.id', 'boq_quotations.template_id')->on('scope.tenant_id', 'boq_quotations.tenant_id')->on('scope.lead_id', 'boq_quotations.lead_id');
                })->selectRaw("NOT (boq_quotations.status = 'accepted' AND boq_quotations.is_final = 1) AND (boq_quotations.status = 'superseded' OR boq_quotations.previous_id IS NOT NULL"
                    // Edits in the working BOQ that no quotation of it carries yet.
                    .' OR scope.revision > (SELECT MAX(quoted.source_revision) FROM boq_quotations AS quoted WHERE quoted.tenant_id = boq_quotations.tenant_id AND quoted.template_id = boq_quotations.template_id))'), '=', 1),
                default => $rows->where($quote->select('status'), '=', $f['quotation']),
            };
        }

        $clock = WorkScheduleClock::current();
        $visits = $related('lead_tasks')->where('kind', 'site_visit');
        $open = (clone $visits)->where('state', 'open');
        $follow = $related('lead_tasks')->where('kind', 'follow_up')->where('state', 'open');
        $due = (clone $follow)->selectRaw('MIN(starts_at)');
        $followSql = 'COALESCE(('.$due->toSql().'), lead.callback_at)';
        $next = (clone $open)->selectRaw('MIN(starts_at)');
        // The first open follow-up of a lead lies in this span; a lead without one goes by its callback time.
        // Starts from the open follow-ups of the studio instead of looking at every lead.
        $followsIn = static fn (CarbonImmutable $from, CarbonImmutable $until): Builder => $rows->where(fn (Builder $either) => $either
            ->whereIn('lead.id', DB::table('lead_tasks')->where('tenant_id', $tenantId)->where('kind', 'follow_up')->where('state', 'open')
                ->groupBy('lead_id')->havingRaw('MIN(starts_at) >= ? AND MIN(starts_at) < ?', [$from, $until])->select('lead_id'))
            ->orWhere(fn (Builder $called) => $called->where('lead.callback_at', '>=', $from)->where('lead.callback_at', '<', $until)->whereNotExists(clone $follow)));
        if (isset($f['follow_up'])) {
            $bindings = $due->getBindings();
            match ($f['follow_up']) {
                'scheduled' => $rows->whereRaw("$followSql IS NOT NULL", $bindings),
                'unscheduled' => $rows->whereRaw("$followSql IS NULL", $bindings),
                // Same meaning as the "Overdue" view: a snoozed follow-up is not overdue.
                'overdue' => $rows->whereNotIn('lead.status_id', $statusIds('closed'))->whereRaw(...LeadDirectory::overdue($tenantId)),
                'today' => $followsIn($clock->today, $clock->tomorrow),
                'tomorrow' => $followsIn($clock->tomorrow, $clock->dayAfterTomorrow),
                'future' => $rows->whereRaw("$followSql >= ?", [...$bindings, $clock->tomorrow]),
                'snoozed' => $rows->whereExists($follow->where('snoozed_until', '>', $clock->now)),
            };
        }
        if (isset($f['visit_state'])) {
            $complete = (clone $visits)->where('state', 'complete');
            $skipped = (clone $activity)->where('kind', 'lead.no_visit');
            match ($f['visit_state']) {
                'scheduled' => $rows->whereExists($open),
                'today' => $rows->where(clone $next, '>=', $clock->today)->where(clone $next, '<', $clock->tomorrow),
                'overdue' => $rows->where(clone $next, '<', $clock->now),
                'upcoming' => $rows->where(clone $next, '>=', $clock->now),
                'rescheduled' => $rows->whereExists($open->where('reschedule_count', '>', 0)),
                'completed' => $rows->whereNotExists($open)->whereExists($complete),
                // The newest visit speaks for the lead, as it does when BOQ is turned on.
                'approved' => $rows->where((clone $visits)->where('state', '<>', 'cancelled')->orderByDesc('id')->limit(1)->select('visit_review_state'), '=', 'approved'),
                'skipped' => $rows->whereNotExists($open)->whereNotExists($complete)->whereExists($skipped),
                'pending' => $rows->whereNotExists($visits)->whereNotExists($skipped),
                'cancelled' => $rows->whereExists($visits)->whereNotExists($open)->whereNotExists($complete)->whereNotExists($skipped),
            };
        }
        foreach (self::DATES as $key => $label) {
            foreach (['from' => '>=', 'to' => '<'] as $side => $operator) {
                if (! isset($f[$key.'_'.$side])) {
                    continue;
                }
                $day = CarbonImmutable::parse($f[$key.'_'.$side], WorkScheduleClock::TIMEZONE)->startOfDay();
                $bound = ($side === 'to' ? $day->addDay() : $day)->utc();
                match ($key) {
                    'created' => $rows->where('lead.created_at', $operator, $bound),
                    'submitted' => $rows->whereRaw("COALESCE(lead.last_submitted_at, lead.created_at) $operator ?", [$bound]),
                    'worked' => $rows->where((clone $work)->selectRaw('MAX(created_at)'), $operator, $bound),
                    'visit' => $rows->where(clone $next, $operator, $bound),
                    'follow' => $rows->whereRaw("$followSql $operator ?", [...$due->getBindings(), $bound]),
                };
            }
        }
    }
}
