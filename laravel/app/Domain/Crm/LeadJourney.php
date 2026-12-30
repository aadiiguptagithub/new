<?php

namespace App\Domain\Crm;

use App\Domain\Boq\BoqQuotations;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class LeadJourney
{
    public const STAGES = [1 => 'Call', 2 => 'Site Visit / No Visit', 3 => 'BOQ & Quotation', 4 => 'Final'];

    public const FOLLOW_UP_SHORT_LABELS = [
        '1h' => '1h',
        '2h' => '2h',
        'tomorrow' => 'Tomorrow',
        '2d' => '2d',
        '3d' => '3d',
        'week' => 'This week',
        'next' => 'Next week',
    ];

    public const FOLLOW_UP_LONG_LABELS = [
        '1h' => 'Call after 1 hour',
        '2h' => 'Call after 2 hours',
        'tomorrow' => 'Call tomorrow',
        '2d' => 'Call after 2 days',
        '3d' => 'Call after 3 days',
        'week' => 'Call later this week',
        'next' => 'Call next week',
    ];

    /** Badge colour of a call's outcome, by how the attempt ended. */
    public const OUTCOME_TONES = [
        'picked' => 'success',
        'follow_up' => 'warning',
        'not_picked' => 'neutral',
        'rejected' => 'danger',
    ];

    /** How many calls and remarks the hover cards of the leads list show; the rest is one click away on the lead page. */
    public const CARD_LIMIT = 5;

    /** What people read for the channel a remark was saved with. */
    public const REMARK_CHANNELS = [
        'phone' => 'Call',
        'whatsapp' => 'WhatsApp',
        'email' => 'Email',
        'meeting' => 'Site visit',
        'other' => 'Internal note',
    ];

    public function __construct(private TenantContext $tenant) {}

    public function forLeads(array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }
        $tenantId = $this->tenant->id();

        $activities = DB::table('lead_activity')
            ->where('tenant_id', $tenantId)
            ->whereIn('lead_id', $ids)
            ->groupBy('lead_id')
            ->selectRaw("lead_id, MAX(CASE WHEN kind = 'lead.call' THEN created_at END) AS called_at, MAX(CASE WHEN kind NOT IN ('lead.created', 'lead.resubmitted', 'widget.submitted', 'integration.received', 'questionnaire.received') THEN created_at END) AS last_worked_at, SUM(CASE WHEN kind = 'lead.no_visit' THEN 1 ELSE 0 END) AS no_visit_decisions, SUM(CASE WHEN kind IN ('lead.conversation', 'lead.call') AND body <> '' THEN 1 ELSE 0 END) AS remarks_count")
            ->get()
            ->keyBy('lead_id');

        $rankedRemarks = DB::table('lead_activity')
            ->where('tenant_id', $tenantId)
            ->whereIn('lead_id', $ids)
            ->whereIn('kind', ['lead.conversation', 'lead.call'])
            ->whereNotNull('body')
            ->where('body', '<>', '')
            ->selectRaw('id, ROW_NUMBER() OVER (PARTITION BY lead_id ORDER BY id DESC) AS place');
        $recentRemarks = DB::query()->fromSub($rankedRemarks, 'ranked')->where('place', '<=', self::CARD_LIMIT)->select('id');

        $remarksAndCalls = DB::table('lead_activity as la')
            ->where('la.tenant_id', $tenantId)
            ->whereIn('la.lead_id', $ids)
            ->where(function ($query) use ($recentRemarks): void {
                $query->where('la.kind', 'lead.call')
                    ->orWhereIn('la.id', $recentRemarks);
            })
            ->orderBy('la.id')
            ->get(['la.id', 'la.lead_id', 'la.body', 'la.kind', 'la.details', 'la.created_at']);

        $remarksByLead = [];
        $callsByLead = [];
        foreach ($remarksAndCalls as $row) {
            $lid = (int) $row->lead_id;
            if (trim((string) $row->body) !== '') {
                $remarksByLead[$lid][] = $row;
            }
            if ($row->kind === 'lead.call') {
                $callsByLead[$lid][] = $row;
            }
        }

        $boqs = DB::table('boq_templates')
            ->where('tenant_id', $tenantId)
            ->where('kind', 'scope')
            ->whereIn('lead_id', $ids)
            ->groupBy('lead_id')
            ->selectRaw('lead_id, COUNT(*) AS total')
            ->pluck('total', 'lead_id');

        // Leads whose handler has asked the BOQ team to start.
        $boqRequested = DB::table('lead_boq_requests')
            ->where('tenant_id', $tenantId)
            ->where('state', 'open')
            ->whereIn('lead_id', $ids)
            ->pluck('lead_id')
            ->flip();

        // The first quotation of each lead is the one that speaks for it: the final one, else the one still in play.
        $quotations = BoqQuotations::currentFirst(DB::table('boq_quotations as q')
            ->leftJoin('boq_templates as scope', fn ($join) => $join->on('scope.tenant_id', '=', 'q.tenant_id')
                ->on('scope.id', '=', 'q.template_id')->on('scope.lead_id', '=', 'q.lead_id'))
            ->where('q.tenant_id', $tenantId)
            ->whereIn('q.lead_id', $ids), 'q')
            ->get(['q.lead_id', 'q.template_id', 'q.number', 'q.status', 'q.is_final', 'q.previous_id', 'q.sent_at', 'q.finalized_at',
                'q.source_revision', 'scope.revision as working_revision'])
            ->groupBy('lead_id');

        $conversions = DB::table('lead_conversions')
            ->whereNotNull('client_id')->whereNotNull('project_id')
            ->where('tenant_id', $tenantId)
            ->whereIn('lead_id', $ids)
            ->groupBy('lead_id')
            ->selectRaw('lead_id, COUNT(*) AS total')
            ->pluck('total', 'lead_id');

        $tasks = DB::table('lead_tasks')
            ->where('tenant_id', $tenantId)
            ->whereIn('lead_id', $ids)
            ->groupBy('lead_id')
            ->selectRaw("lead_id, MIN(CASE WHEN state = 'open' AND kind = 'follow_up' THEN starts_at END) AS next_follow_up, MIN(CASE WHEN state = 'open' AND kind = 'site_visit' THEN starts_at END) AS next_site_visit, SUM(CASE WHEN kind = 'site_visit' AND state = 'complete' THEN 1 ELSE 0 END) AS completed_site_visits, SUM(CASE WHEN kind = 'site_visit' AND state = 'open' THEN 1 ELSE 0 END) AS open_site_visits, SUM(CASE WHEN kind = 'site_visit' THEN 1 ELSE 0 END) AS total_site_visits, SUM(CASE WHEN kind = 'site_visit' AND reschedule_count > 0 THEN 1 ELSE 0 END) AS rescheduled_site_visits")
            ->get()
            ->keyBy('lead_id');

        $allSiteVisits = DB::table('lead_tasks as st')
            ->leftJoin('memberships as sm', function ($join) {
                $join->on('sm.id', '=', 'st.assignee_id')->on('sm.tenant_id', '=', 'st.tenant_id');
            })
            ->leftJoin('users as su', 'su.id', '=', 'sm.user_id')
            ->leftJoin('memberships as sbm', function ($join) {
                $join->on('sbm.id', '=', 'st.on_behalf_of_id')->on('sbm.tenant_id', '=', 'st.tenant_id');
            })
            ->leftJoin('users as sbu', 'sbu.id', '=', 'sbm.user_id')
            ->where('st.tenant_id', $tenantId)
            ->whereIn('st.lead_id', $ids)
            ->where('st.kind', 'site_visit')
            ->orderBy('st.starts_at')
            ->orderBy('st.id')
            ->get([
                'st.id',
                'st.lead_id',
                'st.public_id',
                'st.title',
                'st.state',
                'st.starts_at',
                'st.location',
                'st.location_lat',
                'st.location_lng',
                'st.reschedule_count',
                'st.reassign_request_state',
                'su.name as assignee_name',
                'sbu.name as on_behalf_name',
            ])
            ->groupBy('lead_id');

        $result = [];
        foreach ($ids as $id) {
            $leadId = (int) $id;
            $act = $activities->get($leadId);
            $tsk = $tasks->get($leadId);
            // Every call is loaded, so older call remarks can be in the list too: the newest ones are what counts.
            $recent = array_slice(array_reverse($remarksByLead[$leadId] ?? []), 0, self::CARD_LIMIT);
            $rem = $recent[0] ?? null;
            $leadVisits = $allSiteVisits->get($leadId, collect());
            $openVisit = $leadVisits->firstWhere('state', 'open');
            $formattedCalls = self::formatCallAttempts($callsByLead[$leadId] ?? []);
            $callCount = count($formattedCalls);
            $latestCall = $callCount > 0 ? $formattedCalls[$callCount - 1] : null;
            $leadQuotes = $quotations->get($leadId, collect());
            $latestQuote = $leadQuotes->first();
            // The newest state of that BOQ any quotation carries: edits beyond it are a revision still being worked on.
            $quotedRevision = $latestQuote === null ? null : $leadQuotes->where('template_id', $latestQuote->template_id)->max('source_revision');
            $result[$leadId] = (object) [
                'id' => $leadId,
                'called_at' => $act->called_at ?? null,
                'call_attempts_count' => $callCount,
                'latest_call_attempt' => $latestCall,
                'call_attempts' => $formattedCalls,
                'last_worked_at' => $act->last_worked_at ?? null,
                'last_remark' => $rem->body ?? null,
                'last_remark_kind' => $rem->kind ?? null,
                'last_remark_at' => $rem->created_at ?? null,
                'recent_remarks' => array_map(self::formatRemark(...), $recent),
                'remarks_count' => (int) ($act->remarks_count ?? 0),
                'boqs' => (int) ($boqs[$leadId] ?? 0),
                'boq_requested' => $boqRequested->has($leadId),
                'quotations_count' => $leadQuotes->count(),
                'latest_quotation_number' => $latestQuote->number ?? null,
                'latest_quotation_status' => $latestQuote->status ?? null,
                'latest_quotation_is_final' => ! empty($latestQuote->is_final) && ! empty($latestQuote->finalized_at) && ! empty($latestQuote->sent_at),
                'latest_quotation_revised' => isset($latestQuote->previous_id),
                'boq_changed_since_quote' => isset($latestQuote->working_revision) && $latestQuote->working_revision > $quotedRevision,
                'converted' => (int) ($conversions[$leadId] ?? 0),
                'next_follow_up' => $tsk->next_follow_up ?? null,
                'next_site_visit' => $tsk->next_site_visit ?? null,
                'next_site_visit_public_id' => $openVisit->public_id ?? null,
                'next_site_visit_reschedules' => (int) ($openVisit->reschedule_count ?? 0),
                'completed_site_visits' => (int) ($tsk->completed_site_visits ?? 0),
                'open_site_visits' => (int) ($tsk->open_site_visits ?? 0),
                'total_site_visits' => (int) ($tsk->total_site_visits ?? 0),
                'rescheduled_site_visits' => (int) ($tsk->rescheduled_site_visits ?? 0),
                'site_visits' => $leadVisits->values()->all(),
                'no_visit_decisions' => (int) ($act->no_visit_decisions ?? 0),
            ];
        }

        return collect($result);
    }

    /** A saved remark as the leads list shows it. A remark written while logging a call has the channel "Call". */
    private static function formatRemark(object $row): object
    {
        $details = json_decode((string) ($row->details ?? '{}'), true) ?: [];

        return (object) [
            'text' => trim((string) $row->body),
            'channel' => $row->kind === 'lead.call' ? self::REMARK_CHANNELS['phone'] : self::remarkChannel($details['channel'] ?? null),
            'created_at' => $row->created_at,
        ];
    }

    public static function remarkChannel(?string $channel): string
    {
        $channel = strtolower($channel ?? 'other');

        return self::REMARK_CHANNELS[$channel] ?? ucfirst($channel);
    }

    /**
     * @param  iterable<int, object>  $callRows
     * @return list<object>
     */
    public static function formatCallAttempts(iterable $callRows): array
    {
        $items = [];
        $idx = 0;
        foreach ($callRows as $callRow) {
            $idx++;
            $meta = json_decode((string) ($callRow->details ?? '{}'), true) ?: [];
            $conn = (string) ($meta['connection'] ?? '');
            $disp = (string) ($meta['disposition'] ?? '');
            $kind = (string) ($meta['disposition_kind'] ?? '');
            $legacy = (string) ($meta['outcome'] ?? '');
            $preset = (string) ($meta['follow_up_preset'] ?? 'none');
            $customFollow = (string) ($meta['follow_up_custom'] ?? '');

            $status = (string) ($meta['attempt_status'] ?? '');
            if (! in_array($status, ['picked', 'follow_up', 'not_picked', 'rejected'], true)) {
                $status = match (true) {
                    $kind === 'negative' || in_array($legacy, ['wrong_number', 'rejected', 'cancelled'], true) || in_array($disp, ['Rejected', 'Cancelled', 'Not Interested'], true) => 'rejected',
                    $conn === 'Not connected' || in_array($legacy, ['no_answer', 'busy'], true) || $status === 'busy' => 'not_picked',
                    $disp === 'Call Back Later' || $legacy === 'callback_requested' => 'follow_up',
                    default => 'picked',
                };
            }

            $shortFollow = self::FOLLOW_UP_SHORT_LABELS[$preset] ?? null;
            if ($shortFollow === null && $preset === 'custom' && $customFollow !== '') {
                try {
                    $shortFollow = CarbonImmutable::parse($customFollow, 'Asia/Kolkata')->format('d M');
                } catch (\Throwable) {
                    $shortFollow = 'Scheduled';
                }
            }

            $longFollow = self::FOLLOW_UP_LONG_LABELS[$preset] ?? null;
            if ($longFollow === null && $preset === 'custom' && $customFollow !== '') {
                try {
                    $longFollow = 'Call on '.CarbonImmutable::parse($customFollow, 'Asia/Kolkata')->format('d M, g:i a');
                } catch (\Throwable) {
                    $longFollow = 'Custom follow-up';
                }
            }

            $chipLabel = match ($status) {
                'not_picked' => 'Not Picked',
                'rejected' => 'Rejected',
                'follow_up' => $shortFollow !== null ? 'Call in '.$shortFollow : 'Follow-up',
                default => 'Picked',
            };
            if ($status === 'follow_up' && $preset === 'tomorrow') {
                $chipLabel = 'Call Tomorrow';
            }

            $dispText = $disp !== '' ? $disp : match ($legacy) {
                'no_answer' => 'Not Picked',
                'callback_requested' => 'Call Back Later',
                'wrong_number' => 'Invalid Number',
                default => 'Connected',
            };

            $detailLabel = match ($status) {
                'not_picked' => $dispText === 'Not Picked' ? 'Not Picked' : 'Not Picked · '.$dispText,
                'rejected' => $dispText === 'Rejected' ? 'Rejected' : 'Rejected · '.$dispText,
                'follow_up' => $longFollow !== null ? 'Follow-up · '.$longFollow : 'Follow-up · '.$dispText,
                default => 'Picked · '.$dispText,
            };

            $ordinal = match ($idx) {
                1 => '1st Call',
                2 => '2nd Call',
                3 => '3rd Call',
                default => $idx.'th Call',
            };

            $atIst = CarbonImmutable::parse((string) $callRow->created_at, 'UTC')
                ->setTimezone('Asia/Kolkata')
                ->format('d M Y, g:i a').' IST';

            $bodyText = trim((string) ($callRow->body ?? ''));

            $items[] = (object) [
                'number' => $idx,
                'ordinal' => $ordinal,
                'status' => $status,
                'chip_label' => $chipLabel,
                'detail_label' => $detailLabel,
                // The outcome the caller chose (Interested, RNR, Cancelled …), shown on the lead as its own badge.
                'outcome' => $dispText,
                'outcome_tone' => self::OUTCOME_TONES[$status],
                'follow_up_text' => $status !== 'rejected' ? $longFollow : null,
                'remark' => $bodyText !== '' ? $bodyText : null,
                'at_ist' => $atIst,
            ];
        }

        return $items;
    }

    public static function current(object $journey): int
    {
        return match (true) {
            (int) $journey->converted > 0 => 4,
            (int) $journey->boqs > 0 || ! empty($journey->boq_requested) => 3,
            $journey->called_at !== null || self::siteVisitStatus($journey) !== null => 2,
            default => 1,
        };
    }

    public static function siteVisitStatus(object $journey): ?string
    {
        return match (true) {
            $journey->next_site_visit !== null => 'Visit scheduled',
            (int) $journey->completed_site_visits > 0 => 'Visit completed',
            (int) $journey->no_visit_decisions > 0 => 'No visit required',
            default => null,
        };
    }

    public const INDICATORS = [
        1 => [
            'pending' => ['idle', 'No call recorded'],
            'picked' => ['green', 'Connected / interested'],
            'retry' => ['yellow', 'Callback / no answer / busy'],
            'rejected' => ['red', 'Rejected / cancelled'],
        ],
        2 => [
            'pending' => ['idle', 'Visit decision pending'],
            'skipped' => ['purple', 'No visit required'],
            'scheduled' => ['blue', 'Visit scheduled'],
            'overdue' => ['orange', 'Visit overdue'],
            'completed' => ['green', 'Visit completed'],
            'cancelled' => ['red', 'Visit cancelled'],
        ],
        3 => [
            'pending' => ['idle', 'Not started'],
            'requested' => ['yellow', 'BOQ requested'],
            'boq' => ['blue', 'BOQ created'],
            'draft' => ['slate', 'Quotation drafted'],
            'queued' => ['yellow', 'Sending quotation'],
            'sent' => ['cyan', 'Quotation sent'],
            'revised' => ['purple', 'Quotation revision'],
            'final' => ['green', 'Final quotation accepted'],
            'rejected' => ['red', 'Quotation rejected'],
        ],
        4 => [
            'pending' => ['idle', 'Not converted'],
            'converted' => ['teal', 'Client & project created'],
        ],
    ];

    public static function indicators(object $journey): array
    {
        $call = $journey->latest_call_attempt ?? null;
        $quote = $journey->latest_quotation_status ?? '';
        $keys = [
            1 => match ($call->status ?? '') {
                'picked' => 'picked',
                'rejected' => 'rejected',
                'follow_up', 'not_picked', 'busy' => 'retry',
                default => 'pending',
            },
            2 => match (true) {
                ! empty($journey->next_site_visit) => CarbonImmutable::parse($journey->next_site_visit, 'UTC')->addMinutes(SiteVisitWorkflow::OVERDUE_GRACE_MINUTES)->isPast() ? 'overdue' : 'scheduled',
                ! empty($journey->completed_site_visits) => 'completed',
                ! empty($journey->no_visit_decisions) => 'skipped',
                ! empty($journey->total_site_visits) => 'cancelled',
                default => 'pending',
            },
            3 => match (true) {
                // What the client agreed to stays final, whatever is changed in the working BOQ afterwards.
                $quote === 'accepted' && ! empty($journey->latest_quotation_is_final) => 'final',
                empty($journey->converted) && ! empty($journey->boq_changed_since_quote) => 'revised',
                $quote === 'rejected' => 'rejected',
                $quote === 'send_queued' => 'queued',
                $quote === 'sent' => 'sent',
                $quote === 'superseded' || ! empty($journey->latest_quotation_revised) => 'revised',
                $quote === 'draft' => 'draft',
                ! empty($journey->boqs) => 'boq',
                ! empty($journey->boq_requested) => 'requested',
                default => 'pending',
            },
            4 => ! empty($journey->converted) ? 'converted' : 'pending',
        ];
        $steps = [];
        foreach ($keys as $stage => $key) {
            [$tone, $label] = self::INDICATORS[$stage][$key];
            $steps[$stage] = ['state' => $key, 'tone' => $tone, 'label' => $label];
        }
        if ($call) {
            $steps[1]['label'] = $call->detail_label;
        }

        return $steps;
    }

    public function readyToConvert(?int $assigneeMemberId = null): int
    {
        return $this->convertibleQuotations()
            ->when($assigneeMemberId !== null, fn (Builder $q) => $q->where('lead.assignee_id', $assigneeMemberId))
            ->distinct()
            ->count('quote.lead_id');
    }

    public function convertibleQuotation(int $lead): ?string
    {
        return $this->convertibleQuotations()->where('quote.lead_id', $lead)->latest('quote.id')->value('quote.public_id');
    }

    private function convertibleQuotations(): Builder
    {
        return DB::table('boq_quotations as quote')->where('quote.tenant_id', $this->tenant->id())
            ->where('quote.status', 'accepted')->where('quote.is_final', true)->whereNotNull('quote.finalized_at')->whereNotNull('quote.sent_at')
            ->join('leads as lead', fn ($join) => $join->on('lead.id', '=', 'quote.lead_id')->on('lead.tenant_id', '=', 'quote.tenant_id'))
            ->whereNull('lead.archived_at')
            ->join('lead_statuses as status', fn ($join) => $join->on('status.id', '=', 'lead.status_id')->on('status.tenant_id', '=', 'lead.tenant_id'))
            ->join('boq_templates as scope', fn ($join) => $join->on('scope.id', '=', 'quote.template_id')->on('scope.tenant_id', '=', 'quote.tenant_id'))
            ->where('scope.kind', 'scope')->whereColumn('scope.lead_id', 'lead.id')
            // The final quotation stands as it was sent, and a lead already closed as Won can still get its project.
            ->where(fn (Builder $open) => $open->where('status.stage', '<>', 'closed')->orWhereRaw(ConvertLead::wonSql('status')))
            ->whereNotExists($this->related('lead_conversions')->selectRaw('1'));
    }

    private function related(string $table): Builder
    {
        return DB::table($table)->whereColumn($table.'.tenant_id', 'lead.tenant_id')->whereColumn($table.'.lead_id', 'lead.id');
    }
}
