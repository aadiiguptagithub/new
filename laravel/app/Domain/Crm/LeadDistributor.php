<?php

namespace App\Domain\Crm;

use App\Domain\Entitlements\PlanConflict;
use App\Domain\Integrations\ConversionOutbox;
use App\Domain\Integrations\IntegrationPlan;
use App\Support\MailPage;
use App\Support\WorkScheduleClock;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class LeadDistributor
{
    /** How many leads a returning rep may be behind their share before normal rotation resumes. */
    private const PERCENTAGE_CATCH_UP_LEADS = 3;

    /** @var array<string, string> */
    public const METHODS = [
        'least_busy' => 'Least busy first — whoever has the fewest leads today',
        'round_robin' => 'Round robin — strict turns, in the order listed below',
        'percentage' => '% Percentage — a fixed share per rep',
        'fifo' => 'First in, first serve (FIFS) — next free rep (1 active lead at a time)',
    ];

    /** @var array<string, string> */
    public const METHOD_SHORT_LABELS = [
        'least_busy' => 'Least busy first',
        'round_robin' => 'Round robin',
        'percentage' => 'Percentage',
        'fifo' => 'First in, first serve',
    ];

    /** @var array<string, string> */
    public const DELAY_REASONS = [
        'on_time' => 'On time / No delay',
        'customer_unreachable' => 'Customer not reachable',
        'callback_later' => 'Customer requested callback later',
        'awaiting_site_visit' => 'Awaiting site visit / measurement',
        'boq_pricing_review' => 'BOQ / pricing discussion',
        'high_lead_volume' => 'High lead volume',
        'other' => 'Other',
    ];

    /** @return list<int> */
    public function distributedMemberIds(int $tenantId): array
    {
        return DB::table('lead_distribution_targets as t')
            ->join('lead_distribution_rules as r', 'r.id', '=', 't.rule_id')
            ->join('memberships as m', 'm.id', '=', 't.membership_id')
            ->where('t.tenant_id', $tenantId)
            ->where('r.tenant_id', $tenantId)
            ->where('r.is_active', true)
            ->where('t.is_active', true)
            ->where('m.tenant_id', $tenantId)
            ->where('m.status', 'active')
            ->distinct()
            ->pluck('t.membership_id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    public function isMemberManagedByDistribution(int $tenantId, int $membershipId): bool
    {
        return DB::table('lead_distribution_targets as t')
            ->join('lead_distribution_rules as r', 'r.id', '=', 't.rule_id')
            ->join('memberships as m', function ($join): void {
                $join->on('m.id', '=', 't.membership_id')
                    ->on('m.tenant_id', '=', 't.tenant_id');
            })
            ->where('t.tenant_id', $tenantId)
            ->where('r.tenant_id', $tenantId)
            ->where('r.is_active', true)
            ->where('t.is_active', true)
            ->where('m.status', 'active')
            ->where('t.membership_id', $membershipId)
            ->exists();
    }

    public function hasActiveRules(int $tenantId): bool
    {
        return DB::table('lead_distribution_rules')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->exists();
    }

    /**
     * Resolve auto-assignment for a brand-new lead inside LeadDirectory::record()'s locked transaction.
     *
     * @param  array<string, mixed>  $leadDetails
     * @param  array<string, mixed>  $rawFields
     * @return array{
     *   matched: bool,
     *   rule_id: ?int,
     *   rule_name: ?string,
     *   method: ?string,
     *   assignee_id: ?int,
     *   queued: bool,
     *   outcome: string,
     *   matched_summary: list<array<string, mixed>>,
     *   send_email: bool
     * }
     */
    public function resolveForNewLead(int $tenantId, array $leadDetails, array $rawFields = []): array
    {
        if (! IntegrationPlan::allows($tenantId, 'automation')) {
            return $this->emptyResolution('plan_restricted');
        }

        $rules = DB::table('lead_distribution_rules')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('is_fallback')
            ->orderBy('priority')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($rules->isEmpty()) {
            return $this->emptyResolution('no_rule');
        }

        $context = LeadRoutingContext::build($leadDetails, $rawFields);
        $ruleIds = $rules->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $conditionsByRule = DB::table('lead_distribution_conditions')
            ->where('tenant_id', $tenantId)
            ->whereIn('rule_id', $ruleIds)
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->groupBy('rule_id');

        $targetsByRule = LeadHandlers::constrain(DB::table('lead_distribution_targets as t')
            ->join('memberships as m', function ($join): void {
                $join->on('m.id', '=', 't.membership_id')->on('m.tenant_id', '=', 't.tenant_id');
            }), 'm')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('t.tenant_id', $tenantId)
            ->whereIn('t.rule_id', $ruleIds)
            ->where('t.is_active', true)
            ->where('m.status', 'active')
            ->where('u.status', 'active')
            ->orderBy('t.position')
            ->orderBy('t.id')
            ->select([
                't.id',
                't.rule_id',
                't.membership_id',
                't.weight',
                't.daily_cap',
                't.monthly_cap',
                't.assigned_count',
                't.last_assigned_at',
                't.last_completed_at',
                't.position',
            ])
            ->get()
            ->groupBy('rule_id');

        $todayCounts = $this->autoAssignedCountsSince($tenantId, now(WorkScheduleClock::TIMEZONE)->startOfDay()->utc());
        $monthCounts = $this->autoAssignedCountsSince($tenantId, now(WorkScheduleClock::TIMEZONE)->startOfMonth()->utc());
        $skippedRule = null;

        foreach ($rules as $rule) {
            $ruleConditions = $conditionsByRule->get($rule->id, collect());
            $matchResult = $this->evaluateRuleConditions($rule, $ruleConditions, $context);
            if (! $matchResult['matched']) {
                continue;
            }

            $ruleTargets = $targetsByRule->get($rule->id, collect());
            if ($ruleTargets->isEmpty()) {
                continue;
            }

            $eligible = $this->filterEligibleByCap($ruleTargets, $todayCounts, $monthCounts);
            if ($eligible->isEmpty()) {
                $skippedRule ??= [
                    'rule' => $rule,
                    'summary' => $matchResult['summary'],
                ];

                continue;
            }

            $now = now();
            $method = (string) $rule->method;

            if ($method === 'fifo') {
                // First in, first served: a new lead joins the back of the line when older leads
                // are still waiting. drainFifoQueues() then hands the oldest one to the free rep.
                $picked = $this->oldestQueuedLead($tenantId, (int) $rule->id) !== null
                    ? null
                    : $this->pickFifoTarget($tenantId, $rule, $eligible);
                if ($picked === null) {
                    return [
                        'matched' => true,
                        'rule_id' => (int) $rule->id,
                        'rule_name' => (string) $rule->name,
                        'method' => $method,
                        'assignee_id' => null,
                        'queued' => true,
                        'outcome' => 'queued_fifo',
                        'matched_summary' => $matchResult['summary'],
                        'send_email' => (bool) $rule->send_email_notification,
                    ];
                }
            } elseif ($method === 'percentage') {
                $picked = $this->pickPercentageTarget($this->levelReturningTargets($eligible));
            } elseif ($method === 'least_busy') {
                $picked = $this->pickLeastBusyTarget($eligible, $todayCounts);
            } else {
                $picked = $this->pickRoundRobinTarget($rule, $eligible);
            }

            DB::table('lead_distribution_targets')
                ->where('id', $picked->id)
                ->update([
                    'assigned_count' => (int) $picked->assigned_count + 1,
                    'last_assigned_at' => $now,
                ]);

            $ruleUpdates = [
                'total_assigned' => (int) $rule->total_assigned + 1,
                'last_assigned_at' => $now,
                'updated_at' => $now,
            ];
            if ($method === 'round_robin') {
                $ruleUpdates['rr_cursor'] = (int) $picked->id;
            }

            DB::table('lead_distribution_rules')
                ->where('id', $rule->id)
                ->update($ruleUpdates);

            return [
                'matched' => true,
                'rule_id' => (int) $rule->id,
                'rule_name' => (string) $rule->name,
                'method' => $method,
                'assignee_id' => (int) $picked->membership_id,
                'queued' => false,
                'outcome' => 'assigned',
                'matched_summary' => $matchResult['summary'],
                'send_email' => (bool) $rule->send_email_notification,
            ];
        }

        if ($skippedRule !== null) {
            // A capped FIFS rule keeps the lead waiting; it is handed out when a cap resets.
            $waits = (string) $skippedRule['rule']->method === 'fifo';

            return [
                'matched' => true,
                'rule_id' => (int) $skippedRule['rule']->id,
                'rule_name' => (string) $skippedRule['rule']->name,
                'method' => (string) $skippedRule['rule']->method,
                'assignee_id' => null,
                'queued' => $waits,
                'outcome' => $waits ? 'queued_fifo' : 'skipped_cap',
                'matched_summary' => $skippedRule['summary'],
                'send_email' => false,
            ];
        }

        return $this->emptyResolution('no_rule');
    }

    /**
     * @param  array<string, mixed>  $resolution
     */
    public function recordLog(int $tenantId, int $leadId, array $resolution): void
    {
        if (empty($resolution['matched'])) {
            return;
        }

        DB::table('lead_distribution_logs')->insert([
            'tenant_id' => $tenantId,
            'lead_id' => $leadId,
            'rule_id' => $resolution['rule_id'] ?? null,
            'membership_id' => $resolution['assignee_id'] ?? null,
            'rule_name' => isset($resolution['rule_name']) ? Str::limit((string) $resolution['rule_name'], 120, '') : null,
            'method' => $resolution['method'] ?? null,
            'outcome' => (string) ($resolution['outcome'] ?? 'assigned'),
            'matched_summary' => ! empty($resolution['matched_summary'])
                ? json_encode($resolution['matched_summary'], JSON_THROW_ON_ERROR)
                : null,
            'created_at' => now(),
        ]);
    }

    /**
     * Notify assigned rep via configured mailer (runs safely after commit; never breaks lead intake).
     *
     * @param  array<string, mixed>  $resolution
     */
    public function notifyAssignedMember(int $tenantId, object $lead, array $resolution): void
    {
        if (empty($resolution['send_email']) || empty($resolution['assignee_id'])) {
            return;
        }
        $ruleName = (string) ($resolution['rule_name'] ?? 'Auto Distribution');
        $this->emailAboutLead($tenantId, (int) $resolution['assignee_id'], $lead, 'New lead assigned',
            static fn (string $studio): string => "A new lead has been auto-assigned to you via \"{$ruleName}\" in {$studio}.");
    }

    /** Tells the salesperson that their lead asked again, in a studio that wants emails about its leads. */
    public function notifyRepeatEnquiry(int $tenantId, object $lead): void
    {
        if (empty($lead->assignee_id)) {
            return;
        }
        $rules = DB::table('lead_distribution_rules')->where('tenant_id', $tenantId)->where('send_email_notification', true);
        $wanted = $lead->distribution_rule_id === null ? $rules->where('is_active', true) : $rules->where('id', $lead->distribution_rule_id);
        if ($wanted->exists()) {
            $this->emailAboutLead($tenantId, (int) $lead->assignee_id, $lead, 'Repeat enquiry',
                static fn (string $studio): string => "Your lead has sent an enquiry to {$studio} again. The new message is on the lead's timeline.");
        }
    }

    /** @param  \Closure(string): string  $opening  the first sentence, given the studio's name */
    private function emailAboutLead(int $tenantId, int $memberId, object $lead, string $subject, \Closure $opening): void
    {
        $member = DB::table('memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.tenant_id', $tenantId)
            ->where('m.id', $memberId)
            ->where('m.status', 'active')
            ->first(['u.name', 'u.email']);

        if ($member === null || empty($member->email)) {
            return;
        }

        $brand = MailPage::team($tenantId);
        $leadName = (string) ($lead->name ?? 'New Lead');
        $leadPhone = (string) ($lead->phone ?? '—');
        $leadEmail = (string) ($lead->email ?? '—');
        $leadSource = (string) ($lead->source ?? 'unknown');
        $leadRef = (string) ($lead->url_reference ?? $lead->public_id ?? '');

        $leadUrl = '';
        if ($leadRef !== '') {
            try {
                $leadUrl = route('workspace.leads.show', $leadRef);
            } catch (Throwable) {
                $leadUrl = '';
            }
        }

        $body = "Hi {$member->name},\n\n"
            .$opening($brand['name'])."\n\n"
            ."Lead: {$leadName}\n"
            ."Phone: {$leadPhone}\n"
            ."Email: {$leadEmail}\n"
            ."Source: {$leadSource}\n"
            .($leadUrl !== '' ? "\nOpen lead: {$leadUrl}\n" : '');

        try {
            $subject = "{$subject}: {$leadName} · {$brand['name']}";
            Mail::send(MailPage::parts($subject, $body, $brand), [], static function ($message) use ($member, $subject): void {
                $message->to((string) $member->email)->subject($subject);
            });
        } catch (Throwable) {
            // Never disrupt lead capture if SMTP is unavailable.
        }
    }

    /**
     * Mark a lead's work completed/closed with duration, delay reason, and experience notes,
     * then immediately dispatch the oldest FIFS queued lead to that member if eligible.
     *
     * @return array{lead: object, next_assigned_lead: ?object}
     */
    public function completeLead(
        int $tenantId,
        string $leadPublicId,
        int $actorUserId,
        ?string $delayReason,
        ?string $closingNotes,
        ?string $closeStatusPublicId = null,
    ): array {
        $pendingEmail = null;

        $result = DB::transaction(function () use (
            $tenantId,
            $leadPublicId,
            $actorUserId,
            $delayReason,
            $closingNotes,
            $closeStatusPublicId,
            &$pendingEmail
        ): array {
            DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->first();

            $lead = DB::table('leads')
                ->where('tenant_id', $tenantId)
                ->where(function ($q) use ($leadPublicId): void {
                    $q->where('public_id', $leadPublicId)->orWhere('url_reference', $leadPublicId);
                })
                ->lockForUpdate()
                ->first();

            if ($lead === null) {
                throw new PlanConflict('Lead not found.');
            }
            if ($lead->archived_at !== null) {
                throw new PlanConflict('This lead is archived. Restore it before marking the work complete.');
            }

            $now = now();
            $handlingSeconds = $lead->completed_at !== null && $lead->handling_seconds !== null
                ? max(0, (int) $lead->handling_seconds)
                : self::handlingSecondsAt($lead, $now);

            $cleanReason = $delayReason !== null && trim($delayReason) !== ''
                ? Str::limit(trim($delayReason), 120, '')
                : null;
            $cleanNotes = $closingNotes !== null && trim($closingNotes) !== ''
                ? Str::limit(trim($closingNotes), 4000, '')
                : null;

            $updates = [
                'completed_at' => $lead->completed_at ?? $now,
                'handling_seconds' => $handlingSeconds,
                'handling_resumed_at' => null,
                'closing_delay_reason' => $cleanReason,
                'closing_notes' => $cleanNotes,
                'revision' => (int) $lead->revision + 1,
                'updated_at' => $now,
            ];

            $newStatus = null;
            $priorStatus = DB::table('lead_statuses')
                ->where('tenant_id', $tenantId)
                ->where('id', $lead->status_id)
                ->first();

            if ($closeStatusPublicId !== null && $closeStatusPublicId !== '') {
                $newStatus = DB::table('lead_statuses')
                    ->where('tenant_id', $tenantId)
                    ->where('public_id', $closeStatusPublicId)
                    ->first();
                if ($newStatus === null || $newStatus->stage !== 'closed') {
                    throw new PlanConflict('Choose a closed status (for example Won or Lost) when completing a lead, or keep the current status.');
                }
                if ((int) $newStatus->id !== (int) $lead->status_id) {
                    $updates['status_id'] = (int) $newStatus->id;
                }
            }

            if ($lead->completed_at === null) {
                $updates += $this->completionSnapshot($tenantId, $lead);
            }

            DB::table('leads')->where('id', $lead->id)->update($updates);
            if ($newStatus?->stage === 'closed'
                && ! DB::table('lead_conversions')->where('tenant_id', $tenantId)->where('lead_id', $lead->id)->exists()) {
                app(LeadDirectory::class)->cancelOpenWork($lead, $actorUserId);
            }

            DB::table('lead_activity')->insert([
                'tenant_id' => $tenantId,
                'lead_id' => $lead->id,
                'user_id' => $actorUserId,
                'kind' => 'lead.completed',
                'body' => $cleanNotes,
                'details' => json_encode(array_filter([
                    'handling_seconds' => $handlingSeconds,
                    'handling_label' => self::formatDuration($handlingSeconds),
                    'delay_reason' => $cleanReason,
                    'delay_reason_label' => $cleanReason !== null ? (self::DELAY_REASONS[$cleanReason] ?? $cleanReason) : null,
                    'status' => $newStatus !== null ? $newStatus->name : ($priorStatus !== null ? $priorStatus->name : null),
                ], static fn ($v): bool => $v !== null && $v !== ''), JSON_THROW_ON_ERROR),
                'created_at' => $now,
            ]);

            if ($newStatus !== null && $priorStatus !== null && (int) $newStatus->id !== (int) $priorStatus->id) {
                app(ConversionOutbox::class)->recordStageTransition(
                    (int) $lead->id,
                    (string) $newStatus->name,
                    (string) $newStatus->stage,
                    (string) $newStatus->public_id,
                );
            }

            $nextAssigned = null;
            if (! empty($lead->assignee_id)) {
                $memberId = (int) $lead->assignee_id;
                DB::table('lead_distribution_targets')
                    ->where('tenant_id', $tenantId)
                    ->where('membership_id', $memberId)
                    ->update(['last_completed_at' => $now]);

                $dispatched = $this->dispatchNextQueuedLeadForMember($tenantId, $memberId);
                if ($dispatched !== null) {
                    $nextAssigned = $dispatched['lead'];
                    $pendingEmail = $dispatched;
                }
            }

            $updatedLead = DB::table('leads')->where('id', $lead->id)->first();

            return [
                'lead' => $updatedLead,
                'next_assigned_lead' => $nextAssigned,
            ];
        }, 3);

        if ($pendingEmail !== null) {
            DB::afterCommit(function () use ($tenantId, $pendingEmail): void {
                $this->notifyAssignedMember($tenantId, $pendingEmail['lead'], $pendingEmail['resolution']);
            });
        }

        return $result;
    }

    /**
     * Time spent working a lead. A lead that was closed and reopened carries its earlier time forward
     * and adds the time since it was reopened.
     */
    public static function handlingSecondsAt(object $lead, \DateTimeInterface $now): int
    {
        $started = Carbon::parse((string) ($lead->assigned_at ?? $lead->created_at));
        $carried = 0;
        if (($lead->handling_resumed_at ?? null) !== null) {
            $carried = max(0, (int) ($lead->handling_seconds ?? 0));
            $resumed = Carbon::parse((string) $lead->handling_resumed_at);
            $started = $resumed->greaterThan($started) ? $resumed : $started;
        }

        return $carried + max(0, $now->getTimestamp() - $started->getTimestamp());
    }

    /** @return array{completion_assignee_name: ?string, completion_rule_name: ?string, completion_sla_minutes: ?int} */
    private function completionSnapshot(int $tenantId, object $lead): array
    {
        $rule = DB::table('lead_distribution_rules')->where('tenant_id', $tenantId)
            ->where('id', $lead->distribution_rule_id)->first(['name', 'sla_minutes']);
        $assignee = DB::table('memberships as member')->join('users as user', 'user.id', '=', 'member.user_id')
            ->where('member.tenant_id', $tenantId)->where('member.id', $lead->assignee_id)->value('user.name');

        return [
            'completion_assignee_name' => $assignee,
            'completion_rule_name' => $rule?->name,
            'completion_sla_minutes' => $rule === null ? null : (int) $rule->sla_minutes,
        ];
    }

    /**
     * Called inside LeadDirectory::change() / quickStatus() when a lead enters a closed stage.
     * Records completion duration if not already recorded and dispatches next queued FIFS lead.
     *
     * @return array{lead: object, resolution: array<string, mixed>}|null
     */
    public function onLeadStageClosed(int $tenantId, object $lead): ?array
    {
        $now = now();
        if ($lead->completed_at === null) {
            $handlingSeconds = self::handlingSecondsAt($lead, $now);

            DB::table('leads')
                ->where('tenant_id', $tenantId)
                ->where('id', $lead->id)
                ->update([
                    'completed_at' => $now,
                    'handling_seconds' => $handlingSeconds,
                    'handling_resumed_at' => null,
                ] + $this->completionSnapshot($tenantId, $lead));
        }

        if (empty($lead->assignee_id)) {
            return null;
        }

        $memberId = (int) $lead->assignee_id;
        DB::table('lead_distribution_targets')
            ->where('tenant_id', $tenantId)
            ->where('membership_id', $memberId)
            ->update(['last_completed_at' => $now]);

        return $this->dispatchNextQueuedLeadForMember($tenantId, $memberId);
    }

    /**
     * When a member finishes a lead, inspect active FIFS rules they belong to and assign the oldest queued lead.
     * Must be called inside a locked tenant transaction.
     *
     * @return array{lead: object, resolution: array<string, mixed>}|null
     */
    public function dispatchNextQueuedLeadForMember(int $tenantId, int $membershipId): ?array
    {
        $activeMember = LeadHandlers::constrain(DB::table('memberships as m'), 'm')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.tenant_id', $tenantId)
            ->where('m.id', $membershipId)
            ->where('m.status', 'active')
            ->where('u.status', 'active')
            ->first(['m.id', 'm.user_id']);

        if ($activeMember === null) {
            return null;
        }

        $fifoTargets = DB::table('lead_distribution_targets as t')
            ->join('lead_distribution_rules as r', 'r.id', '=', 't.rule_id')
            ->where('t.tenant_id', $tenantId)
            ->where('r.tenant_id', $tenantId)
            ->where('r.is_active', true)
            ->where('r.method', 'fifo')
            ->where('t.is_active', true)
            ->where('t.membership_id', $membershipId)
            ->orderBy('r.is_fallback')
            ->orderBy('r.priority')
            ->orderBy('r.id')
            ->select([
                't.id as target_id',
                't.assigned_count',
                't.daily_cap',
                't.monthly_cap',
                'r.id as rule_id',
                'r.name as rule_name',
                'r.fifo_max_active',
                'r.total_assigned',
                'r.send_email_notification',
            ])
            ->lockForUpdate()
            ->get();

        if ($fifoTargets->isEmpty()) {
            return null;
        }

        $todayCount = $this->autoAssignedCountsSince($tenantId, now(WorkScheduleClock::TIMEZONE)->startOfDay()->utc())[$membershipId] ?? 0;
        $monthCount = $this->autoAssignedCountsSince($tenantId, now(WorkScheduleClock::TIMEZONE)->startOfMonth()->utc())[$membershipId] ?? 0;
        $activeLeadsCount = $this->activeLeadCountsByMember($tenantId, [$membershipId])[$membershipId] ?? 0;

        foreach ($fifoTargets as $row) {
            $maxActive = max(1, (int) $row->fifo_max_active);
            if ($activeLeadsCount >= $maxActive) {
                continue;
            }
            if ($row->daily_cap !== null && $todayCount >= (int) $row->daily_cap) {
                continue;
            }
            if ($row->monthly_cap !== null && $monthCount >= (int) $row->monthly_cap) {
                continue;
            }

            $queuedLead = $this->oldestQueuedLead($tenantId, (int) $row->rule_id);
            if ($queuedLead === null) {
                continue;
            }

            return $this->assignQueuedLead($tenantId, $queuedLead, $membershipId, (int) $row->target_id, (object) [
                'id' => (int) $row->rule_id,
                'name' => (string) $row->rule_name,
                'send_email_notification' => (bool) $row->send_email_notification,
            ]);
        }

        return null;
    }

    /**
     * Hands waiting FIFS leads to reps who have room, oldest lead first. A single "this rep just
     * finished a lead" dispatch misses these cases: a daily cap that reset overnight, a rep added
     * to the rule, a raised active-lead limit, and a new lead that had to queue behind older ones.
     * Must be called inside a locked tenant transaction.
     *
     * @return list<array{lead: object, resolution: array<string, mixed>}>
     */
    public function drainFifoQueues(int $tenantId, int $limit = 25): array
    {
        $rules = DB::table('lead_distribution_rules')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where('method', 'fifo')
            ->orderBy('is_fallback')
            ->orderBy('priority')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($rules->isEmpty() || ! IntegrationPlan::allows($tenantId, 'automation')) {
            return [];
        }

        $dispatched = [];
        foreach ($rules as $rule) {
            while (count($dispatched) < $limit) {
                $queuedLead = $this->oldestQueuedLead($tenantId, (int) $rule->id);
                if ($queuedLead === null) {
                    break;
                }

                $targets = LeadHandlers::constrain(DB::table('lead_distribution_targets as t')
                    ->join('memberships as m', function ($join): void {
                        $join->on('m.id', '=', 't.membership_id')->on('m.tenant_id', '=', 't.tenant_id');
                    }), 'm')
                    ->join('users as u', 'u.id', '=', 'm.user_id')
                    ->where('t.tenant_id', $tenantId)
                    ->where('t.rule_id', $rule->id)
                    ->where('t.is_active', true)
                    ->where('m.status', 'active')
                    ->where('u.status', 'active')
                    ->orderBy('t.position')
                    ->orderBy('t.id')
                    ->get(['t.id', 't.membership_id', 't.daily_cap', 't.monthly_cap', 't.last_assigned_at', 't.last_completed_at', 't.position']);

                // Counts are read again on every pass: each hand-out changes them.
                $eligible = $this->filterEligibleByCap(
                    $targets,
                    $this->autoAssignedCountsSince($tenantId, now(WorkScheduleClock::TIMEZONE)->startOfDay()->utc()),
                    $this->autoAssignedCountsSince($tenantId, now(WorkScheduleClock::TIMEZONE)->startOfMonth()->utc()),
                );
                $picked = $eligible->isEmpty() ? null : $this->pickFifoTarget($tenantId, $rule, $eligible);
                if ($picked === null) {
                    break;
                }

                $dispatched[] = $this->assignQueuedLead($tenantId, $queuedLead, (int) $picked->membership_id, (int) $picked->id, $rule);
            }
        }

        return $dispatched;
    }

    /** Runs drainFifoQueues() in its own tenant-locked transaction and emails the reps afterwards. */
    public function drainFifoQueuesNow(int $tenantId): int
    {
        $dispatched = DB::transaction(function () use ($tenantId): array {
            if (DB::table('tenants')->where('id', $tenantId)->where('status', 'active')->lockForUpdate()->first() === null) {
                return [];
            }

            return $this->drainFifoQueues($tenantId);
        }, 3);

        foreach ($dispatched as $dispatch) {
            $this->notifyAssignedMember($tenantId, $dispatch['lead'], $dispatch['resolution']);
        }

        return count($dispatched);
    }

    /** Tenants that have at least one lead waiting in a FIFS queue. */
    public static function tenantsWithQueuedLeads(): Builder
    {
        return DB::table('leads')
            ->whereNotNull('distribution_rule_id')
            ->whereNotNull('distribution_queued_at')
            ->whereNull('assignee_id')
            ->whereNull('archived_at')
            ->whereNull('completed_at');
    }

    private function oldestQueuedLead(int $tenantId, int $ruleId): ?object
    {
        return DB::table('leads')
            ->where('tenant_id', $tenantId)
            ->where('distribution_rule_id', $ruleId)
            ->whereNull('assignee_id')
            ->whereNotNull('distribution_queued_at')
            ->whereNull('archived_at')
            ->whereNull('completed_at')
            ->orderBy('distribution_queued_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->first();
    }

    /**
     * Gives one waiting lead to a rep and records the hand-out on the rule, the target, the
     * distribution log and the lead timeline.
     *
     * @param  object  $rule  needs id, name and send_email_notification
     * @return array{lead: object, resolution: array<string, mixed>}
     */
    private function assignQueuedLead(int $tenantId, object $queuedLead, int $membershipId, int $targetId, object $rule): array
    {
        $now = now();
        DB::table('leads')
            ->where('tenant_id', $tenantId)
            ->where('id', $queuedLead->id)
            ->update([
                'assignee_id' => $membershipId,
                'assigned_at' => $now,
                'distribution_queued_at' => null,
                'revision' => (int) $queuedLead->revision + 1,
                'updated_at' => $now,
            ]);

        DB::table('lead_distribution_targets')
            ->where('tenant_id', $tenantId)
            ->where('id', $targetId)
            ->increment('assigned_count', 1, ['last_assigned_at' => $now]);

        DB::table('lead_distribution_rules')
            ->where('tenant_id', $tenantId)
            ->where('id', $rule->id)
            ->increment('total_assigned', 1, ['last_assigned_at' => $now, 'updated_at' => $now]);

        $memberName = (string) (DB::table('memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.tenant_id', $tenantId)
            ->where('m.id', $membershipId)
            ->value('u.name') ?? 'Team member');

        $resolution = [
            'matched' => true,
            'rule_id' => (int) $rule->id,
            'rule_name' => (string) $rule->name,
            'method' => 'fifo',
            'assignee_id' => $membershipId,
            'queued' => false,
            'outcome' => 'assigned',
            'matched_summary' => [['event' => 'fifs_queue_dispatch']],
            'send_email' => (bool) $rule->send_email_notification,
        ];

        $this->recordLog($tenantId, (int) $queuedLead->id, $resolution);

        DB::table('lead_activity')->insert([
            'tenant_id' => $tenantId,
            'lead_id' => $queuedLead->id,
            'user_id' => null,
            'kind' => 'lead.auto_assigned',
            'body' => null,
            'details' => json_encode([
                'rule' => (string) $rule->name,
                'method' => 'fifo',
                'assignee' => $memberName,
                'from_queue' => true,
            ], JSON_THROW_ON_ERROR),
            'created_at' => $now,
        ]);

        return [
            'lead' => DB::table('leads')->where('id', $queuedLead->id)->first(),
            'resolution' => $resolution,
        ];
    }

    /**
     * Create or update an Auto Distribution rule with its conditions and member targets.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveRule(int $tenantId, ?string $publicId, array $data, int $actorUserId): object
    {
        $method = (string) ($data['method'] ?? 'round_robin');
        if (! array_key_exists($method, self::METHODS)) {
            throw ValidationException::withMessages(['method' => 'Select a valid sharing method.']);
        }

        $isFallback = ! empty($data['is_fallback']);
        $conditions = $isFallback ? [] : $this->normalizeConditions($data['conditions'] ?? []);

        $targetInput = $this->normalizeTargets($tenantId, $data['targets'] ?? [], $method);
        if ($targetInput === []) {
            throw ValidationException::withMessages(['targets' => 'Tick at least one active team member to receive leads.']);
        }

        return DB::transaction(function () use ($tenantId, $publicId, $data, $actorUserId, $method, $isFallback, $conditions, $targetInput): object {
            DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->first();
            $now = now();

            $existing = null;
            if ($publicId !== null && $publicId !== '') {
                $existing = DB::table('lead_distribution_rules')
                    ->where('tenant_id', $tenantId)
                    ->where('public_id', $publicId)
                    ->lockForUpdate()
                    ->first();
                if ($existing === null) {
                    throw new PlanConflict('Auto-assign rule not found.');
                }
            }

            if ($isFallback) {
                $otherFallback = DB::table('lead_distribution_rules')
                    ->where('tenant_id', $tenantId)
                    ->where('is_fallback', true)
                    ->when($existing !== null, fn ($q) => $q->where('id', '<>', $existing->id))
                    ->exists();
                if ($otherFallback) {
                    throw ValidationException::withMessages(['is_fallback' => 'Only one Catch-All Fallback rule can exist. Edit the existing fallback rule instead.']);
                }
            }

            $payload = [
                'name' => Str::limit(trim((string) $data['name']), 120, ''),
                'description' => isset($data['description']) && trim((string) $data['description']) !== ''
                    ? Str::limit(trim((string) $data['description']), 255, '')
                    : null,
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
                'is_fallback' => $isFallback,
                // The rule form has no Priority box: a saved rule keeps its place, a new one goes after the others.
                'priority' => match (true) {
                    $isFallback => 9999,
                    isset($data['priority']) => max(1, min(9998, (int) $data['priority'])),
                    $existing !== null && ! $existing->is_fallback => (int) $existing->priority,
                    default => 100,
                },
                'match_mode' => ($data['match_mode'] ?? 'all') === 'any' ? 'any' : 'all',
                'method' => $method,
                'fifo_max_active' => max(1, min(50, (int) ($data['fifo_max_active'] ?? 1))),
                'sla_minutes' => match (true) {
                    isset($data['sla_minutes']) && $data['sla_minutes'] !== '' => max(1, min(43200, (int) $data['sla_minutes'])),
                    ! array_key_exists('sla_minutes', $data) && $existing !== null && $existing->sla_minutes !== null => (int) $existing->sla_minutes,
                    default => null,
                },
                'send_email_notification' => ! empty($data['send_email_notification']),
                'updated_at' => $now,
            ];

            if ($existing === null) {
                $newPublicId = (string) Str::ulid();
                $ruleId = DB::table('lead_distribution_rules')->insertGetId($payload + [
                    'public_id' => $newPublicId,
                    'tenant_id' => $tenantId,
                    'rr_cursor' => 0,
                    'total_assigned' => 0,
                    'created_by' => $actorUserId,
                    'created_at' => $now,
                ]);
            } else {
                $ruleId = (int) $existing->id;
                DB::table('lead_distribution_rules')->where('id', $ruleId)->update($payload);
                // P-08: Release stranded FIFS queued leads if rule is paused or method changes away from fifo
                if (($existing->method === 'fifo' && ($payload['method'] !== 'fifo' || ! $payload['is_active']))) {
                    DB::table('leads')
                        ->where('tenant_id', $tenantId)
                        ->where('distribution_rule_id', $ruleId)
                        ->whereNotNull('distribution_queued_at')
                        ->update([
                            'distribution_rule_id' => null,
                            'distribution_queued_at' => null,
                        ]);
                }
            }

            // Replace conditions cleanly
            DB::table('lead_distribution_conditions')
                ->where('tenant_id', $tenantId)
                ->where('rule_id', $ruleId)
                ->delete();

            foreach ($conditions as $idx => $cond) {
                DB::table('lead_distribution_conditions')->insert([
                    'tenant_id' => $tenantId,
                    'rule_id' => $ruleId,
                    'field_key' => $cond['field_key'],
                    'custom_key' => $cond['custom_key'],
                    'operator' => $cond['operator'],
                    'value' => $cond['value'],
                    'position' => $idx,
                ]);
            }

            // P-05: Detect whether percentage targets or weights changed so new reps do not starve veterans
            $existingTargets = DB::table('lead_distribution_targets')
                ->where('tenant_id', $tenantId)
                ->where('rule_id', $ruleId)
                ->get()
                ->keyBy('membership_id');

            $targetsOrWeightsChanged = false;
            if ($payload['method'] === 'percentage') {
                $existingMap = $existingTargets->map(static fn (object $row): array => [(int) $row->weight, (bool) $row->is_active])->all();
                $incomingMap = [];
                foreach ($targetInput as $t) {
                    $incomingMap[(int) $t['membership_id']] = [(int) $t['weight'], (bool) $t['is_active']];
                }
                ksort($existingMap);
                ksort($incomingMap);
                $targetsOrWeightsChanged = ($existing !== null && $existing->method !== 'percentage') || $existingMap !== $incomingMap;
            }

            $keepMembershipIds = [];
            foreach ($targetInput as $pos => $t) {
                $mId = (int) $t['membership_id'];
                $keepMembershipIds[] = $mId;
                $prior = $existingTargets->get($mId);
                if ($prior !== null) {
                    $targetUpdate = [
                        'weight' => $t['weight'],
                        'is_active' => $t['is_active'],
                        'daily_cap' => $t['daily_cap'],
                        'monthly_cap' => $t['monthly_cap'],
                        'position' => $pos,
                    ];
                    if ($targetsOrWeightsChanged) {
                        $targetUpdate['assigned_count'] = 0;
                    }
                    DB::table('lead_distribution_targets')
                        ->where('id', $prior->id)
                        ->update($targetUpdate);
                } else {
                    DB::table('lead_distribution_targets')->insert([
                        'tenant_id' => $tenantId,
                        'rule_id' => $ruleId,
                        'membership_id' => $mId,
                        'weight' => $t['weight'],
                        'is_active' => $t['is_active'],
                        'daily_cap' => $t['daily_cap'],
                        'monthly_cap' => $t['monthly_cap'],
                        'assigned_count' => 0,
                        'last_assigned_at' => null,
                        'last_completed_at' => null,
                        'position' => $pos,
                    ]);
                }
            }

            DB::table('lead_distribution_targets')
                ->where('tenant_id', $tenantId)
                ->where('rule_id', $ruleId)
                ->whereNotIn('membership_id', $keepMembershipIds)
                ->delete();

            return DB::table('lead_distribution_rules')->where('id', $ruleId)->first();
        }, 3);
    }

    public function toggleRule(int $tenantId, string $publicId): object
    {
        return DB::transaction(function () use ($tenantId, $publicId): object {
            $rule = DB::table('lead_distribution_rules')
                ->where('tenant_id', $tenantId)
                ->where('public_id', $publicId)
                ->lockForUpdate()
                ->first();
            if ($rule === null) {
                throw new PlanConflict('Auto-assign rule not found.');
            }
            $next = ! (bool) $rule->is_active;
            DB::table('lead_distribution_rules')
                ->where('id', $rule->id)
                ->update(['is_active' => $next, 'updated_at' => now()]);

            // P-08: Release stranded FIFS queued leads when pausing a rule
            if (! $next && $rule->method === 'fifo') {
                DB::table('leads')
                    ->where('tenant_id', $tenantId)
                    ->where('distribution_rule_id', $rule->id)
                    ->whereNotNull('distribution_queued_at')
                    ->update([
                        'distribution_rule_id' => null,
                        'distribution_queued_at' => null,
                    ]);
            }

            return DB::table('lead_distribution_rules')->where('id', $rule->id)->first();
        }, 3);
    }

    public function deleteRule(int $tenantId, string $publicId): void
    {
        DB::transaction(function () use ($tenantId, $publicId): void {
            $rule = DB::table('lead_distribution_rules')
                ->where('tenant_id', $tenantId)
                ->where('public_id', $publicId)
                ->lockForUpdate()
                ->first();
            if ($rule === null) {
                throw new PlanConflict('Auto-assign rule not found.');
            }

            // Release any leads queued under this rule back to normal unassigned pool
            DB::table('leads')
                ->where('tenant_id', $tenantId)
                ->where('distribution_rule_id', $rule->id)
                ->update([
                    'distribution_rule_id' => null,
                    'distribution_queued_at' => null,
                ]);

            DB::table('lead_distribution_rules')->where('id', $rule->id)->delete();
        }, 3);
    }

    public function duplicateRule(int $tenantId, string $publicId, int $actorUserId): object
    {
        return DB::transaction(function () use ($tenantId, $publicId, $actorUserId): object {
            $rule = DB::table('lead_distribution_rules')
                ->where('tenant_id', $tenantId)
                ->where('public_id', $publicId)
                ->first();
            if ($rule === null) {
                throw new PlanConflict('Auto-assign rule not found.');
            }

            $now = now();
            $newPublicId = (string) Str::ulid();
            $newRuleId = DB::table('lead_distribution_rules')->insertGetId([
                'public_id' => $newPublicId,
                'tenant_id' => $tenantId,
                'name' => Str::limit($rule->name.' (Copy)', 120, ''),
                'description' => $rule->description,
                'is_active' => false,
                'is_fallback' => false,
                'priority' => $rule->is_fallback ? 100 : min(9998, (int) $rule->priority + 10),
                'match_mode' => $rule->match_mode,
                'method' => $rule->method,
                'fifo_max_active' => $rule->fifo_max_active,
                'sla_minutes' => $rule->sla_minutes,
                'send_email_notification' => $rule->send_email_notification,
                'rr_cursor' => 0,
                'total_assigned' => 0,
                'last_assigned_at' => null,
                'created_by' => $actorUserId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $conditions = DB::table('lead_distribution_conditions')
                ->where('tenant_id', $tenantId)
                ->where('rule_id', $rule->id)
                ->orderBy('position')
                ->get();
            foreach ($conditions as $c) {
                DB::table('lead_distribution_conditions')->insert([
                    'tenant_id' => $tenantId,
                    'rule_id' => $newRuleId,
                    'field_key' => $c->field_key,
                    'custom_key' => $c->custom_key,
                    'operator' => $c->operator,
                    'value' => $c->value,
                    'position' => $c->position,
                ]);
            }

            $targets = DB::table('lead_distribution_targets')
                ->where('tenant_id', $tenantId)
                ->where('rule_id', $rule->id)
                ->orderBy('position')
                ->get();
            foreach ($targets as $t) {
                DB::table('lead_distribution_targets')->insert([
                    'tenant_id' => $tenantId,
                    'rule_id' => $newRuleId,
                    'membership_id' => $t->membership_id,
                    'weight' => $t->weight,
                    'is_active' => $t->is_active,
                    'daily_cap' => $t->daily_cap,
                    'monthly_cap' => $t->monthly_cap,
                    'assigned_count' => 0,
                    'last_assigned_at' => null,
                    'last_completed_at' => null,
                    'position' => $t->position,
                ]);
            }

            return DB::table('lead_distribution_rules')->where('id', $newRuleId)->first();
        }, 3);
    }

    /**
     * Dry-run test of a sample lead against active rules (zero DB mutations).
     *
     * @param  array<string, mixed>  $sample
     * @return array<string, mixed>
     */
    public function simulate(int $tenantId, array $sample): array
    {
        $intake = [
            'source_platform' => strtoupper(trim((string) ($sample['source_platform'] ?? ''))),
            'form_name' => trim((string) ($sample['form_name'] ?? '')),
            'form_id' => trim((string) ($sample['form_id'] ?? '')),
            'campaign_name' => trim((string) ($sample['campaign_name'] ?? '')),
            'ad_set_name' => trim((string) ($sample['adset_name'] ?? '')),
            'ad_name' => trim((string) ($sample['ad_name'] ?? '')),
            'page_name' => trim((string) ($sample['page_name'] ?? '')),
            'site_domain' => trim((string) ($sample['site_domain'] ?? '')),
            'city' => trim((string) ($sample['city'] ?? '')),
            'utm_source' => trim((string) ($sample['utm_source'] ?? '')),
            'utm_medium' => trim((string) ($sample['utm_medium'] ?? '')),
            'utm_campaign' => trim((string) ($sample['utm_campaign'] ?? '')),
            'utm_content' => trim((string) ($sample['utm_content'] ?? '')),
            'utm_term' => trim((string) ($sample['utm_term'] ?? '')),
            'utm_id' => trim((string) ($sample['utm_id'] ?? '')),
            'keyword' => trim((string) ($sample['keyword'] ?? '')),
            'placement' => trim((string) ($sample['placement'] ?? '')),
        ];

        $pageUrl = trim((string) ($sample['page_url'] ?? ''));
        $customParams = [];
        if ($pageUrl !== '' && filter_var($pageUrl, FILTER_VALIDATE_URL)) {
            $intake['website_page'] = $pageUrl;
            $intake['landing_page'] = $pageUrl;
            $host = parse_url($pageUrl, PHP_URL_HOST);
            if (is_string($host) && $host !== '' && $intake['site_domain'] === '') {
                $intake['site_domain'] = strtolower($host);
            }
            $query = parse_url($pageUrl, PHP_URL_QUERY);
            if (is_string($query) && $query !== '') {
                parse_str($query, $qs);
                foreach ($qs as $k => $v) {
                    if (! is_string($k) || ! is_scalar($v)) {
                        continue;
                    }
                    $lk = strtolower(trim($k));
                    if (array_key_exists($lk, $intake) && $intake[$lk] === '') {
                        $intake[$lk] = trim((string) $v);
                    } else {
                        $customParams[$lk] = trim((string) $v);
                    }
                }
            }
        }
        if ($customParams !== []) {
            $intake['custom_url_params'] = $customParams;
        }

        $rawFields = [];
        if (! empty($sample['custom_field_key']) && isset($sample['custom_field_value'])) {
            $rawFields[(string) $sample['custom_field_key']] = (string) $sample['custom_field_value'];
        }

        $details = [
            'name' => trim((string) ($sample['name'] ?? 'Sample Lead')),
            'source' => strtolower(trim((string) ($sample['source'] ?? 'facebook'))),
            'campaign_id' => trim((string) ($sample['campaign_id'] ?? '')),
            'ad_set_id' => trim((string) ($sample['ad_set_id'] ?? '')),
            'ad_group_id' => trim((string) ($sample['ad_group_id'] ?? '')),
            'ad_id' => trim((string) ($sample['ad_id'] ?? '')),
            'form_id' => $intake['form_id'],
            'intake' => array_filter($intake, static fn ($v): bool => $v !== ''),
        ];

        $context = LeadRoutingContext::build($details, $rawFields);

        $rules = DB::table('lead_distribution_rules')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('is_fallback')
            ->orderBy('priority')
            ->orderBy('id')
            ->get();

        $ruleIds = $rules->pluck('id')->all();
        $conditionsByRule = $ruleIds === [] ? collect() : DB::table('lead_distribution_conditions')
            ->where('tenant_id', $tenantId)
            ->whereIn('rule_id', $ruleIds)
            ->orderBy('position')
            ->get()
            ->groupBy('rule_id');

        $targetsByRule = $ruleIds === [] ? collect() : DB::table('lead_distribution_targets as t')
            ->join('memberships as m', 'm.id', '=', 't.membership_id')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('t.tenant_id', $tenantId)
            ->whereIn('t.rule_id', $ruleIds)
            ->where('t.is_active', true)
            ->where('m.status', 'active')
            ->orderBy('t.position')
            ->orderBy('t.id')
            ->select(['t.*', 'u.name as member_name', 'm.public_id as member_public_id'])
            ->get()
            ->groupBy('rule_id');

        $todayCounts = $this->autoAssignedCountsSince($tenantId, now(WorkScheduleClock::TIMEZONE)->startOfDay()->utc());
        $monthCounts = $this->autoAssignedCountsSince($tenantId, now(WorkScheduleClock::TIMEZONE)->startOfMonth()->utc());

        foreach ($rules as $rule) {
            $conds = $conditionsByRule->get($rule->id, collect());
            $match = $this->evaluateRuleConditions($rule, $conds, $context);
            if (! $match['matched']) {
                continue;
            }
            $targets = $targetsByRule->get($rule->id, collect());
            $eligible = $this->filterEligibleByCap($targets, $todayCounts, $monthCounts);
            if ($eligible->isEmpty()) {
                continue;
            }

            $method = (string) $rule->method;
            if ($method === 'fifo') {
                // First in, first served: a new lead joins the back of the line when older leads
                // are still waiting. drainFifoQueues() then hands the oldest one to the free rep.
                $picked = $this->oldestQueuedLead($tenantId, (int) $rule->id) !== null
                    ? null
                    : $this->pickFifoTarget($tenantId, $rule, $eligible);
                if ($picked === null) {
                    return [
                        'matched' => true,
                        'rule_name' => (string) $rule->name,
                        'priority' => (int) $rule->priority,
                        'method' => self::METHOD_SHORT_LABELS['fifo'],
                        'outcome' => 'queued_fifo',
                        'assignee_name' => null,
                        'message' => 'All reps in this FIFS rule are currently busy — lead would enter the FIFS waiting queue until the next rep completes a lead.',
                    ];
                }
            } elseif ($method === 'percentage') {
                $picked = $this->pickPercentageTarget($eligible);
            } elseif ($method === 'least_busy') {
                $picked = $this->pickLeastBusyTarget($eligible, $todayCounts);
            } else {
                $picked = $this->pickRoundRobinTarget($rule, $eligible);
            }

            return [
                'matched' => true,
                'rule_name' => (string) $rule->name,
                'priority' => (int) $rule->priority,
                'method' => self::METHOD_SHORT_LABELS[$method] ?? $method,
                'outcome' => 'assigned',
                'assignee_name' => (string) $picked->member_name,
                'message' => 'Matched rule "'.$rule->name.'" → would assign to '.$picked->member_name.'.',
            ];
        }

        return [
            'matched' => false,
            'rule_name' => null,
            'priority' => null,
            'method' => null,
            'outcome' => 'no_rule',
            'assignee_name' => null,
            'message' => 'No active rule matched this sample lead. Add a Catch-All Fallback rule to ensure 100% of leads are auto-assigned.',
        ];
    }

    /**
     * Collect auto-discovered custom fields (bottom of Field dropdown) and value suggestions per field.
     *
     * @return array{custom_fields: array<string, string>, suggestions: array<string, list<string>>}
     */
    public function discoverCustomFieldsAndSuggestions(int $tenantId): array
    {
        $customFields = [];
        $suggestions = [
            'source' => ['facebook', 'instagram', 'meta', 'google_ads', 'organic_website', 'whatsapp', 'referral', 'manual'],
            'source_platform' => ['META', 'GOOGLE', 'WEBSITE', 'WORDPRESS', 'WIDGET', 'MANUAL'],
            'traffic' => ['paid', 'organic'],
            'platform' => ['fb', 'ig'],
            'form_name' => [],
            'form_id' => [],
            'ad_name' => [],
            'campaign_name' => [],
            'campaign_id' => [],
            'adset_name' => [],
            'page_name' => [],
            'page_id' => [],
            'ad_account_id' => [],
            'site_domain' => [],
            'widget_id' => [],
            'utm_source' => [],
            'utm_medium' => [],
            'utm_campaign' => [],
            'city' => [],
        ];

        $addSuggestion = static function (string $key, mixed $val) use (&$suggestions): void {
            if (! is_scalar($val)) {
                return;
            }
            $clean = trim((string) $val);
            if ($clean === '' || ! isset($suggestions[$key])) {
                return;
            }
            if (! in_array($clean, $suggestions[$key], true) && count($suggestions[$key]) < 40) {
                $suggestions[$key][] = $clean;
            }
        };

        $standardNames = [
            'name', 'full_name', 'first_name', 'last_name', 'email', 'phone', 'phone_number',
            'mobile', 'whatsapp', 'city', 'company', 'message', 'notes', 'requirements',
            'budget', 'service', 'property_type',
        ];

        // 1. Integration connections (Meta pages/forms/questions, ad accounts, websites/WP domains)
        $connections = DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->limit(60)
            ->get(['provider', 'external_account_id', 'settings']);

        foreach ($connections as $conn) {
            $settings = json_decode((string) ($conn->settings ?? '{}'), true);
            if (! is_array($settings)) {
                $settings = [];
            }
            if (in_array($conn->provider, ['website', 'wordpress'], true)) {
                $origin = (string) ($conn->external_account_id ?? $settings['site_origin'] ?? '');
                $host = str_starts_with($origin, 'http') ? parse_url($origin, PHP_URL_HOST) : $origin;
                if (is_string($host) && $host !== '') {
                    $addSuggestion('site_domain', strtolower($host));
                }
            }
            if ($conn->provider === 'meta_ads') {
                foreach ((array) ($settings['pages'] ?? []) as $pId => $pCfg) {
                    if (! is_array($pCfg)) {
                        continue;
                    }
                    $addSuggestion('page_id', (string) $pId);
                    $addSuggestion('page_name', $pCfg['name'] ?? '');
                    foreach ((array) ($pCfg['forms'] ?? []) as $fId => $fCfg) {
                        if (! is_array($fCfg)) {
                            continue;
                        }
                        $addSuggestion('form_id', (string) $fId);
                        $addSuggestion('form_name', $fCfg['name'] ?? '');
                        foreach ((array) ($fCfg['questions'] ?? []) as $qKey => $qLabel) {
                            if (! is_string($qKey)) {
                                continue;
                            }
                            $norm = LeadRoutingContext::normalizeCustomKey($qKey);
                            if ($norm === '' || in_array($norm, $standardNames, true)) {
                                continue;
                            }
                            $label = is_string($qLabel) && trim($qLabel) !== '' ? trim($qLabel) : LeadRoutingContext::humanizeCustomKey($norm);
                            $customFields['custom_field:'.$norm] = Str::limit($label, 80, '').' (custom)';
                        }
                    }
                }
                foreach ((array) ($settings['ad_accounts'] ?? []) as $accId => $acc) {
                    $addSuggestion('ad_account_id', is_array($acc) ? ($acc['id'] ?? (string) $accId) : (string) $accId);
                }
            }
        }

        // 2. Discovered site/integration forms
        if (DB::getSchemaBuilder()->hasTable('integration_form_mappings')) {
            $mappings = DB::table('integration_form_mappings')
                ->where('tenant_id', $tenantId)
                ->limit(100)
                ->get(['external_form_id', 'form_name', 'field_map', 'sample_payload']);
            foreach ($mappings as $m) {
                $addSuggestion('form_id', $m->external_form_id);
                $addSuggestion('form_name', $m->form_name);
                foreach (['field_map', 'sample_payload'] as $col) {
                    $map = json_decode((string) ($m->{$col} ?? '{}'), true);
                    if (! is_array($map)) {
                        continue;
                    }
                    foreach (array_keys($map) as $fieldKey) {
                        if (! is_string($fieldKey)) {
                            continue;
                        }
                        $norm = LeadRoutingContext::normalizeCustomKey($fieldKey);
                        if ($norm !== '' && ! in_array($norm, $standardNames, true) && ! isset($customFields['custom_field:'.$norm])) {
                            $customFields['custom_field:'.$norm] = LeadRoutingContext::humanizeCustomKey($norm).' (custom)';
                        }
                    }
                }
            }
        }

        // 3. Widgets (lead_forms + lead_form_versions)
        $widgets = DB::table('lead_forms as f')
            ->join('lead_form_versions as v', function ($join): void {
                $join->on('v.form_id', '=', 'f.id')
                    ->on('v.tenant_id', '=', 'f.tenant_id')
                    ->on('v.revision', '=', 'f.revision');
            })
            ->where('f.tenant_id', $tenantId)
            ->whereNull('f.archived_at')
            ->where('f.kind', 'lead')
            ->limit(60)
            ->get(['f.public_id', 'v.title', 'v.fields']);
        foreach ($widgets as $w) {
            $addSuggestion('widget_id', $w->public_id);
            $addSuggestion('form_id', $w->public_id);
            $addSuggestion('form_name', $w->title);
            $schema = json_decode((string) ($w->fields ?? '[]'), true);
            if (is_array($schema)) {
                $fieldsList = is_array($schema['fields'] ?? null) ? $schema['fields'] : $schema;
                foreach ($fieldsList as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $k = (string) ($item['name'] ?? $item['key'] ?? $item['id'] ?? '');
                    $norm = LeadRoutingContext::normalizeCustomKey($k);
                    if ($norm === '' || in_array($norm, $standardNames, true)) {
                        continue;
                    }
                    $lbl = trim((string) ($item['label'] ?? ''));
                    $customFields['custom_field:'.$norm] = ($lbl !== '' ? Str::limit($lbl, 80, '') : LeadRoutingContext::humanizeCustomKey($norm)).' (custom)';
                }
            }
        }

        // 4. Recent leads attribution & custom_url_params
        $recentLeads = DB::table('leads')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id')
            ->limit(100)
            ->get(['campaign_id', 'form_id', 'intake']);
        foreach ($recentLeads as $l) {
            $addSuggestion('campaign_id', $l->campaign_id);
            $addSuggestion('form_id', $l->form_id);
            $intake = json_decode((string) ($l->intake ?? '{}'), true);
            if (! is_array($intake)) {
                continue;
            }
            foreach (['form_name', 'ad_name', 'campaign_name', 'ad_set_name', 'page_name', 'site_domain', 'utm_source', 'utm_medium', 'utm_campaign', 'city'] as $k) {
                $targetKey = $k === 'ad_set_name' ? 'adset_name' : $k;
                $addSuggestion($targetKey, $intake[$k] ?? '');
            }
            $cParams = $intake['custom_url_params'] ?? null;
            if (is_string($cParams)) {
                $cParams = json_decode($cParams, true);
            }
            if (is_array($cParams)) {
                foreach (array_keys($cParams) as $pk) {
                    if (! is_string($pk)) {
                        continue;
                    }
                    $norm = LeadRoutingContext::normalizeCustomKey($pk);
                    if ($norm !== '' && ! isset($customFields['custom_param:'.$norm])) {
                        $customFields['custom_param:'.$norm] = LeadRoutingContext::humanizeCustomKey($norm).' [URL param] (custom)';
                    }
                }
            }
        }

        // 5. Recent inbound receipts raw fields
        if (DB::getSchemaBuilder()->hasTable('integration_webhook_receipts')) {
            $receipts = DB::table('integration_webhook_receipts')
                ->where('tenant_id', $tenantId)
                ->orderByDesc('id')
                ->limit(40)
                ->get(['payload_snapshot']);
            foreach ($receipts as $rc) {
                $raw = json_decode((string) ($rc->payload_snapshot ?? '{}'), true);
                if (! is_array($raw)) {
                    continue;
                }
                foreach (array_keys($raw) as $rk) {
                    if (! is_string($rk)) {
                        continue;
                    }
                    $norm = LeadRoutingContext::normalizeCustomKey($rk);
                    if ($norm !== '' && ! in_array($norm, $standardNames, true) && ! isset($customFields['custom_field:'.$norm])) {
                        $customFields['custom_field:'.$norm] = LeadRoutingContext::humanizeCustomKey($norm).' (custom)';
                    }
                }
            }
        }

        asort($customFields);
        if (count($customFields) > 60) {
            $customFields = array_slice($customFields, 0, 60, true);
        }

        return [
            'custom_fields' => $customFields,
            'suggestions' => $suggestions,
        ];
    }

    /**
     * Full dashboard payload for the Auto Distribution screen (rules, KPIs, FIFS queue, logs, completions).
     *
     * @return array<string, mixed>
     */
    public function dashboardData(int $tenantId, ?int $onlyMemberId = null): array
    {
        $rules = DB::table('lead_distribution_rules')
            ->where('tenant_id', $tenantId)
            ->orderBy('is_fallback')
            ->orderBy('priority')
            ->orderBy('id')
            ->get();

        $ruleIds = $rules->pluck('id')->all();
        $conditionsByRule = $ruleIds === [] ? collect() : DB::table('lead_distribution_conditions')
            ->where('tenant_id', $tenantId)
            ->whereIn('rule_id', $ruleIds)
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->groupBy('rule_id');

        $targetsByRule = $ruleIds === [] ? collect() : DB::table('lead_distribution_targets as t')
            ->join('memberships as m', 'm.id', '=', 't.membership_id')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('t.tenant_id', $tenantId)
            ->whereIn('t.rule_id', $ruleIds)
            ->orderBy('t.position')
            ->orderBy('t.id')
            ->select([
                't.*',
                'm.public_id as member_public_id',
                'm.role as member_role',
                'm.status as member_status',
                'u.name as member_name',
                'u.email as member_email',
            ])
            ->get()
            ->groupBy('rule_id');

        $todayCounts = $this->autoAssignedCountsSince($tenantId, now(WorkScheduleClock::TIMEZONE)->startOfDay()->utc());
        $monthCounts = $this->autoAssignedCountsSince($tenantId, now(WorkScheduleClock::TIMEZONE)->startOfMonth()->utc());

        $enrichedRules = $rules->map(function (object $rule) use ($conditionsByRule, $targetsByRule, $todayCounts, $monthCounts): object {
            $rule->conditions = $conditionsByRule->get($rule->id, collect())->values();
            $rule->targets = $targetsByRule->get($rule->id, collect())->map(function (object $t) use ($todayCounts, $monthCounts): object {
                $t->today_count = $todayCounts[(int) $t->membership_id] ?? 0;
                $t->month_count = $monthCounts[(int) $t->membership_id] ?? 0;

                return $t;
            })->values();

            return $rule;
        })->values();

        // FIFS waiting queue
        $fifoQueue = DB::table('leads as l')
            ->leftJoin('lead_distribution_rules as r', 'r.id', '=', 'l.distribution_rule_id')
            ->where('l.tenant_id', $tenantId)
            ->whereNull('l.assignee_id')
            ->whereNotNull('l.distribution_queued_at')
            ->whereNull('l.archived_at')
            ->whereNull('l.completed_at')
            ->orderBy('l.distribution_queued_at')
            ->orderBy('l.id')
            ->limit(100)
            ->get([
                'l.id', 'l.public_id', 'l.url_reference', 'l.name', 'l.phone', 'l.email', 'l.source',
                'l.distribution_queued_at', 'l.created_at', 'r.name as rule_name', 'r.public_id as rule_public_id',
            ]);

        // Recent distribution logs
        $logs = DB::table('lead_distribution_logs as log')
            ->leftJoin('leads as l', 'l.id', '=', 'log.lead_id')
            ->leftJoin('memberships as m', 'm.id', '=', 'log.membership_id')
            ->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->where('log.tenant_id', $tenantId)
            ->when($onlyMemberId !== null, fn ($q) => $q->where('log.membership_id', $onlyMemberId))
            ->orderByDesc('log.id')
            ->limit(100)
            ->get([
                'log.*',
                'l.public_id as lead_public_id',
                'l.url_reference as lead_url_reference',
                'l.name as lead_name',
                'l.source as lead_source',
                'u.name as member_name',
            ]);

        // Lead completions & handling duration report (visible to Admin for all, Member for own)
        $completions = DB::table('leads as l')
            ->leftJoin('lead_statuses as s', 's.id', '=', 'l.status_id')
            ->where('l.tenant_id', $tenantId)
            ->whereNotNull('l.completed_at')
            ->when($onlyMemberId !== null, fn ($q) => $q->where('l.assignee_id', $onlyMemberId))
            ->orderByDesc('l.completed_at')
            ->limit(100)
            ->get([
                'l.public_id', 'l.url_reference', 'l.name', 'l.source', 'l.assigned_at', 'l.created_at',
                'l.completed_at', 'l.handling_seconds', 'l.closing_delay_reason', 'l.closing_notes',
                'l.completion_assignee_name as member_name', 'l.completion_rule_name as rule_name', 'l.completion_sla_minutes as sla_minutes', 's.name as status_name',
            ])
            ->map(function (object $row): object {
                $secs = (int) ($row->handling_seconds ?? 0);
                $row->handling_label = self::formatDuration($secs);
                $row->delay_reason_label = $row->closing_delay_reason
                    ? (self::DELAY_REASONS[$row->closing_delay_reason] ?? $row->closing_delay_reason)
                    : null;
                $slaSec = $row->sla_minutes !== null ? ((int) $row->sla_minutes * 60) : null;
                $row->sla_delayed = $slaSec !== null && $secs > $slaSec;
                $row->sla_over_label = ($row->sla_delayed && $slaSec !== null)
                    ? self::formatDuration($secs - $slaSec)
                    : null;

                return $row;
            });

        $assignedToday = (int) DB::table('lead_distribution_logs')
            ->where('tenant_id', $tenantId)
            ->where('outcome', 'assigned')
            ->where('created_at', '>=', now(WorkScheduleClock::TIMEZONE)->startOfDay()->utc())
            ->count();

        $activeMembersInRules = count($this->distributedMemberIds($tenantId));

        // The lists above show the latest 100 rows; the headline numbers count everything.
        $completedTotals = DB::table('leads')
            ->where('tenant_id', $tenantId)
            ->whereNotNull('completed_at')
            ->when($onlyMemberId !== null, fn ($q) => $q->where('assignee_id', $onlyMemberId))
            ->selectRaw('COUNT(*) AS total, AVG(handling_seconds) AS average')
            ->first();
        $completedCount = (int) ($completedTotals->total ?? 0);
        $avgHandling = $completedCount > 0 && $completedTotals->average !== null
            ? (int) round((float) $completedTotals->average)
            : null;
        $queuedCount = DB::table('leads')
            ->where('tenant_id', $tenantId)
            ->whereNull('assignee_id')
            ->whereNotNull('distribution_queued_at')
            ->whereNull('archived_at')
            ->whereNull('completed_at')
            ->count();

        return [
            'rules' => $enrichedRules,
            'fifoQueue' => $fifoQueue,
            'logs' => $logs,
            'completions' => $completions,
            'kpis' => [
                'active_rules' => $rules->where('is_active', true)->count(),
                'total_rules' => $rules->count(),
                'assigned_today' => $assignedToday,
                'active_reps' => $activeMembersInRules,
                'queued_fifo' => $queuedCount,
                'completed_count' => $completedCount,
                'avg_handling_label' => $avgHandling !== null ? self::formatDuration($avgHandling) : '—',
            ],
        ];
    }

    /** Called while the tenant and archived lead are locked by the restore transaction. */
    public function canRestoreAssignment(int $tenantId, object $lead): bool
    {
        if ($lead->assignee_id === null || $lead->completed_at !== null
            || DB::table('lead_statuses')->where('tenant_id', $tenantId)->where('id', $lead->status_id)->value('stage') === 'closed') {
            return true;
        }

        $limit = DB::table('lead_distribution_targets as target')
            ->join('lead_distribution_rules as rule', function ($join): void {
                $join->on('rule.id', '=', 'target.rule_id')->on('rule.tenant_id', '=', 'target.tenant_id');
            })
            ->where('target.tenant_id', $tenantId)->where('target.membership_id', $lead->assignee_id)
            ->where('target.is_active', true)->where('rule.is_active', true)->where('rule.method', 'fifo')
            ->min('rule.fifo_max_active');

        return $limit === null || ($this->activeLeadCountsByMember($tenantId, [(int) $lead->assignee_id])[$lead->assignee_id] ?? 0) < max(1, (int) $limit);
    }

    public static function formatDuration(?int $seconds): string
    {
        if ($seconds === null || $seconds < 0) {
            return '—';
        }
        if ($seconds < 60) {
            return $seconds.'s';
        }
        $minutes = intdiv($seconds, 60);
        if ($minutes < 60) {
            return $minutes.'m';
        }
        $hours = intdiv($minutes, 60);
        $remMin = $minutes % 60;
        if ($hours < 24) {
            return $remMin > 0 ? "{$hours}h {$remMin}m" : "{$hours}h";
        }
        $days = intdiv($hours, 24);
        $remHours = $hours % 24;

        return $remHours > 0 ? "{$days}d {$remHours}h" : "{$days}d";
    }

    /**
     * @param  Collection<int, object>  $conditions
     * @param  array{fields: array<string, string>, custom_fields: array<string, string>, custom_params: array<string, string>}  $context
     * @return array{matched: bool, summary: list<array<string, mixed>>}
     */
    private function evaluateRuleConditions(object $rule, Collection $conditions, array $context): array
    {
        if ($rule->is_fallback || $conditions->isEmpty()) {
            return [
                'matched' => true,
                'summary' => [['fallback' => (bool) $rule->is_fallback, 'conditions' => 0]],
            ];
        }

        $matchAll = ((string) $rule->match_mode) !== 'any';
        $summary = [];
        $anyMatched = false;

        foreach ($conditions as $cond) {
            $ok = LeadRoutingContext::evaluate(
                $context,
                (string) $cond->field_key,
                $cond->custom_key !== null ? (string) $cond->custom_key : null,
                (string) $cond->operator,
                $cond->value !== null ? (string) $cond->value : null,
            );
            if ($ok) {
                $anyMatched = true;
                $summary[] = [
                    'field' => (string) $cond->field_key,
                    'custom_key' => $cond->custom_key,
                    'operator' => (string) $cond->operator,
                    'value' => $cond->value,
                ];
                if (! $matchAll) {
                    return ['matched' => true, 'summary' => $summary];
                }
            } elseif ($matchAll) {
                return ['matched' => false, 'summary' => []];
            }
        }

        return [
            'matched' => $matchAll ? true : $anyMatched,
            'summary' => $summary,
        ];
    }

    /**
     * @return array<int, int>
     */
    private function autoAssignedCountsSince(int $tenantId, Carbon $since): array
    {
        return DB::table('lead_distribution_logs')
            ->where('tenant_id', $tenantId)
            ->where('outcome', 'assigned')
            ->whereNotNull('membership_id')
            ->where('created_at', '>=', $since)
            ->groupBy('membership_id')
            ->selectRaw('membership_id, COUNT(*) as cnt')
            ->pluck('cnt', 'membership_id')
            ->mapWithKeys(static fn ($cnt, $mId): array => [(int) $mId => (int) $cnt])
            ->all();
    }

    /**
     * @param  list<int>  $membershipIds
     * @return array<int, int>
     */
    private function activeLeadCountsByMember(int $tenantId, array $membershipIds): array
    {
        if ($membershipIds === []) {
            return [];
        }

        return DB::table('leads as l')
            ->where('l.tenant_id', $tenantId)
            ->whereIn('l.assignee_id', $membershipIds)
            ->whereNull('l.archived_at')
            ->whereNull('l.completed_at')
            // The statuses by id and not by a join, so an index holds the whole count.
            ->whereNotIn('l.status_id', DB::table('lead_statuses')->where('tenant_id', $tenantId)->where('stage', 'closed')->pluck('id'))
            ->groupBy('l.assignee_id')
            ->selectRaw('l.assignee_id, COUNT(*) as cnt')
            ->pluck('cnt', 'l.assignee_id')
            ->mapWithKeys(static fn ($cnt, $mId): array => [(int) $mId => (int) $cnt])
            ->all();
    }

    /**
     * @param  Collection<int, \stdClass>  $targets
     * @param  array<int, int>  $todayCounts
     * @param  array<int, int>  $monthCounts
     * @return Collection<int, \stdClass>
     */
    private function filterEligibleByCap(Collection $targets, array $todayCounts, array $monthCounts): Collection
    {
        return $targets->filter(static function (object $t) use ($todayCounts, $monthCounts): bool {
            $mId = (int) $t->membership_id;
            if ($t->daily_cap !== null && ($todayCounts[$mId] ?? 0) >= (int) $t->daily_cap) {
                return false;
            }
            if ($t->monthly_cap !== null && ($monthCounts[$mId] ?? 0) >= (int) $t->monthly_cap) {
                return false;
            }

            return true;
        })->values();
    }

    /** @param Collection<int, \stdClass> $eligible */
    private function pickRoundRobinTarget(object $rule, Collection $eligible): object
    {
        $ordered = $eligible->sort(static function (object $a, object $b): int {
            return [(int) $a->position, (int) $a->id] <=> [(int) $b->position, (int) $b->id];
        })->values();

        $cursor = (int) $rule->rr_cursor;
        if ($cursor > 0) {
            $cursorIndex = $ordered->search(static fn (object $t): bool => (int) $t->id === $cursor);
            if ($cursorIndex !== false) {
                return $ordered[($cursorIndex + 1) % $ordered->count()];
            }
            // The member who got the last lead is not available now. Continue with whoever comes
            // after them in the rule's order (position), not whoever happens to have a higher id.
            $last = DB::table('lead_distribution_targets')->where('rule_id', $rule->id)->where('id', $cursor)->first(['id', 'position']);
            foreach ($ordered as $t) {
                $isAfter = $last === null
                    ? (int) $t->id > $cursor
                    : [(int) $t->position, (int) $t->id] > [(int) $last->position, (int) $last->id];
                if ($isAfter) {
                    return $t;
                }
            }
        }

        return $ordered->first();
    }

    /**
     * @param  Collection<int, \stdClass>  $eligible
     * @param  array<int, int>  $todayCounts
     */
    private function pickLeastBusyTarget(Collection $eligible, array $todayCounts): object
    {
        return $eligible->sort(static function (object $a, object $b) use ($todayCounts): int {
            $aToday = $todayCounts[(int) $a->membership_id] ?? 0;
            $bToday = $todayCounts[(int) $b->membership_id] ?? 0;

            return [
                $aToday,
                $a->last_assigned_at ?? '1970-01-01 00:00:00',
                (int) $a->position,
                (int) $a->id,
            ] <=> [
                $bToday,
                $b->last_assigned_at ?? '1970-01-01 00:00:00',
                (int) $b->position,
                (int) $b->id,
            ];
        })->first();
    }

    /**
     * A rep who was away (suspended, on leave or capped) comes back far behind the others, and the
     * allocator would then hand them every new lead until they caught up. Lift them to just below
     * their share instead, so they get a short catch-up and then rejoin the normal rotation.
     *
     * @param  Collection<int, \stdClass>  $eligible
     * @return Collection<int, \stdClass>
     */
    private function levelReturningTargets(Collection $eligible): Collection
    {
        if ($eligible->count() < 2) {
            return $eligible;
        }
        $sumWeight = 0;
        $totalAssigned = 0;
        foreach ($eligible as $t) {
            $sumWeight += max(0, (int) $t->weight);
            $totalAssigned += (int) $t->assigned_count;
        }
        $effectiveSum = $sumWeight > 0 ? $sumWeight : $eligible->count();
        $lifts = [];
        foreach ($eligible as $t) {
            $weight = $sumWeight > 0 ? max(0, (int) $t->weight) : 1;
            $othersWeight = $effectiveSum - $weight;
            if ($weight === 0 || $othersWeight <= 0) {
                continue;
            }
            // Where this rep would stand if they had kept pace with everyone else.
            $parity = ($totalAssigned - (int) $t->assigned_count) * $weight / $othersWeight;
            $lifts[(int) $t->id] = (int) floor($parity) - self::PERCENTAGE_CATCH_UP_LEADS;
        }
        foreach ($eligible as $t) {
            $floor = $lifts[(int) $t->id] ?? 0;
            if ($floor > (int) $t->assigned_count) {
                DB::table('lead_distribution_targets')->where('id', $t->id)->update(['assigned_count' => $floor]);
                $t->assigned_count = $floor;
            }
        }

        return $eligible;
    }

    /**
     * Smooth deficit-from-target percentage allocator (guarantees exact 50/50 or 70/30 splits).
     *
     * @param  Collection<int, \stdClass>  $eligible
     */
    private function pickPercentageTarget(Collection $eligible): object
    {
        $sumWeight = 0;
        $totalAssigned = 0;
        foreach ($eligible as $t) {
            $sumWeight += max(0, (int) $t->weight);
            $totalAssigned += (int) $t->assigned_count;
        }

        $effectiveSum = $sumWeight > 0 ? $sumWeight : $eligible->count();

        $best = null;
        $bestDeficit = -INF;

        foreach ($eligible as $t) {
            $w = $sumWeight > 0 ? max(0, (int) $t->weight) : 1;
            $desiredRatio = $w / $effectiveSum;
            $actualRatio = $totalAssigned > 0 ? ((int) $t->assigned_count / $totalAssigned) : 0.0;
            $deficit = $desiredRatio - $actualRatio;

            if ($best === null || $deficit > $bestDeficit + 1e-9) {
                $best = $t;
                $bestDeficit = $deficit;
            } elseif (abs($deficit - $bestDeficit) <= 1e-9) {
                $cmp = [
                    -($sumWeight > 0 ? (int) $t->weight : 1),
                    $t->last_assigned_at ?? '1970-01-01 00:00:00',
                    (int) $t->position,
                    (int) $t->id,
                ] <=> [
                    -($sumWeight > 0 ? (int) $best->weight : 1),
                    $best->last_assigned_at ?? '1970-01-01 00:00:00',
                    (int) $best->position,
                    (int) $best->id,
                ];
                if ($cmp < 0) {
                    $best = $t;
                }
            }
        }

        return $best;
    }

    /**
     * FIFS Work-Queue: pick free member with fewest active leads, then earliest available (last_completed_at ASC).
     * Returns null when all eligible members are at or above fifo_max_active.
     *
     * @param  Collection<int, \stdClass>  $eligible
     */
    private function pickFifoTarget(int $tenantId, object $rule, Collection $eligible): ?object
    {
        $maxActive = max(1, (int) $rule->fifo_max_active);
        $memberIds = $eligible->pluck('membership_id')->map(static fn ($id): int => (int) $id)->all();
        $activeCounts = $this->activeLeadCountsByMember($tenantId, $memberIds);

        $free = $eligible->filter(static fn (object $t): bool => ($activeCounts[(int) $t->membership_id] ?? 0) < $maxActive);
        if ($free->isEmpty()) {
            return null;
        }

        return $free->sort(static function (object $a, object $b) use ($activeCounts): int {
            $aAct = $activeCounts[(int) $a->membership_id] ?? 0;
            $bAct = $activeCounts[(int) $b->membership_id] ?? 0;

            return [
                $aAct,
                $a->last_completed_at ?? '1970-01-01 00:00:00',
                $a->last_assigned_at ?? '1970-01-01 00:00:00',
                (int) $a->position,
                (int) $a->id,
            ] <=> [
                $bAct,
                $b->last_completed_at ?? '1970-01-01 00:00:00',
                $b->last_assigned_at ?? '1970-01-01 00:00:00',
                (int) $b->position,
                (int) $b->id,
            ];
        })->first();
    }

    /**
     * @param  array<int, mixed>  $rawConditions
     * @return list<array{field_key: string, custom_key: ?string, operator: string, value: ?string}>
     */
    private function normalizeConditions(array $rawConditions): array
    {
        $allowedStandard = array_flip(LeadRoutingContext::standardFieldKeys());
        $clean = [];

        foreach ($rawConditions as $idx => $item) {
            if (! is_array($item)) {
                continue;
            }
            $fieldKey = trim((string) ($item['field_key'] ?? ''));
            $operator = trim((string) ($item['operator'] ?? 'equals'));
            $customKey = isset($item['custom_key']) ? trim((string) $item['custom_key']) : null;
            $value = isset($item['value']) ? trim((string) $item['value']) : null;

            if ($fieldKey === '') {
                continue;
            }

            $validField = isset($allowedStandard[$fieldKey])
                || str_starts_with($fieldKey, 'custom_field:')
                || str_starts_with($fieldKey, 'custom_param:');
            if (! $validField) {
                throw ValidationException::withMessages(["conditions.{$idx}.field_key" => 'Select a valid condition field.']);
            }
            if (! array_key_exists($operator, LeadRoutingContext::OPERATORS)) {
                throw ValidationException::withMessages(["conditions.{$idx}.operator" => 'Select a valid operator.']);
            }
            if (in_array($fieldKey, ['custom_field', 'custom_param'], true) && ($customKey === null || $customKey === '')) {
                throw ValidationException::withMessages(["conditions.{$idx}.custom_key" => 'Enter the custom field or parameter key.']);
            }
            if (! in_array($operator, ['is_empty', 'is_not_empty'], true) && ($value === null || $value === '')) {
                throw ValidationException::withMessages(["conditions.{$idx}.value" => 'Enter a match value for this condition.']);
            }

            $clean[] = [
                'field_key' => Str::limit($fieldKey, 120, ''),
                'custom_key' => in_array($fieldKey, ['custom_field', 'custom_param'], true)
                    ? Str::limit((string) $customKey, 120, '')
                    : null,
                'operator' => $operator,
                'value' => in_array($operator, ['is_empty', 'is_not_empty'], true)
                    ? null
                    : Str::limit((string) $value, 2000, ''),
            ];
        }

        return $clean;
    }

    /**
     * @param  array<int, mixed>  $rawTargets
     * @return list<array{membership_id: int, weight: int, is_active: bool, daily_cap: ?int, monthly_cap: ?int}>
     */
    private function normalizeTargets(int $tenantId, array $rawTargets, string $method): array
    {
        $publicIds = [];
        foreach ($rawTargets as $t) {
            if (is_array($t) && ! empty($t['member']) && is_string($t['member'])) {
                $publicIds[] = trim($t['member']);
            }
        }
        $publicIds = array_values(array_unique($publicIds));
        if ($publicIds === []) {
            return [];
        }

        // Only people who can open a lead may receive one.
        $membersByPublicId = LeadHandlers::constrain(DB::table('memberships as m'), 'm')
            ->where('m.tenant_id', $tenantId)
            ->where('m.status', 'active')
            ->whereIn('m.public_id', $publicIds)
            ->get(['m.id', 'm.public_id'])
            ->keyBy('public_id');

        $seen = [];
        $clean = [];
        $activeWeightSum = 0;
        $activeCount = 0;

        foreach ($rawTargets as $t) {
            if (! is_array($t) || empty($t['member']) || ! is_string($t['member'])) {
                continue;
            }
            $pub = trim($t['member']);
            $member = $membersByPublicId->get($pub);
            if ($member === null || isset($seen[(int) $member->id])) {
                continue;
            }
            $seen[(int) $member->id] = true;

            $isActive = array_key_exists('is_active', $t) ? (bool) $t['is_active'] : true;
            $weight = max(0, min(100, (int) ($t['weight'] ?? 0)));
            $dailyCap = isset($t['daily_cap']) && $t['daily_cap'] !== ''
                ? max(1, min(100000, (int) $t['daily_cap']))
                : null;
            $monthlyCap = isset($t['monthly_cap']) && $t['monthly_cap'] !== ''
                ? max(1, min(1000000, (int) $t['monthly_cap']))
                : null;

            if ($isActive) {
                $activeCount++;
                $activeWeightSum += $weight;
            }

            $clean[] = [
                'membership_id' => (int) $member->id,
                'weight' => $weight,
                'is_active' => $isActive,
                'daily_cap' => $dailyCap,
                'monthly_cap' => $monthlyCap,
            ];
        }

        if ($activeCount === 0) {
            throw ValidationException::withMessages([
                'targets' => 'Tick at least one active team member to receive leads.',
            ]);
        }

        if ($method === 'percentage' && $activeCount === 1) {
            foreach ($clean as &$row) {
                if ($row['is_active']) {
                    $row['weight'] = 100;
                }
            }
            unset($row);
        } elseif ($method === 'percentage' && $activeWeightSum !== 100) {
            throw ValidationException::withMessages([
                'targets' => "Percentage shares for active reps must add up to 100% (currently {$activeWeightSum}%).",
            ]);
        }

        return $clean;
    }

    /**
     * @return array{
     *   matched: bool,
     *   rule_id: ?int,
     *   rule_name: ?string,
     *   method: ?string,
     *   assignee_id: ?int,
     *   queued: bool,
     *   outcome: string,
     *   matched_summary: list<array<string, mixed>>,
     *   send_email: bool
     * }
     */
    private function emptyResolution(string $outcome): array
    {
        return [
            'matched' => false,
            'rule_id' => null,
            'rule_name' => null,
            'method' => null,
            'assignee_id' => null,
            'queued' => false,
            'outcome' => $outcome,
            'matched_summary' => [],
            'send_email' => false,
        ];
    }
}
