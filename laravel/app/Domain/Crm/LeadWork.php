<?php

namespace App\Domain\Crm;

use App\Domain\Entitlements\EntitlementDenied;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Permission;
use App\Domain\Integrations\IntegrationPlan;
use App\Domain\Tenancy\TenantContext;
use App\Support\FriendlyUrl;
use App\Support\WorkScheduleClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LeadWork
{
    /** What a follow-up can be: a reminder of what to do, when, and by whom. Never a site visit. */
    public const FOLLOW_UP_TYPES = [
        'lead_follow_up' => 'Lead follow-up',
        'client_follow_up' => 'Client follow-up',
        'quotation' => 'Send quotation',
        'other' => 'Other',
        'call' => 'Call',
        'whatsapp' => 'WhatsApp',
    ];

    /** Every type a task can carry; a site visit is made in the Site Visit module only. */
    public const TASK_TYPES = self::FOLLOW_UP_TYPES + ['site_visit' => 'Site visit'];

    public const NOT_A_SITE_VISIT = 'A follow-up is only a reminder and cannot create a site visit. Schedule the visit from the lead\'s Site visits card.';

    public const PRIORITIES = ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High'];

    private const VISIT_PLAN_NOTICE = 'Site Visits are available on Interior Pro and Studio Enterprise plans. Upgrade in Plan & Billing.';

    private const OPEN_VISIT_NOTICE = 'This lead already has an open site visit. Reschedule or finish that visit first.';

    private const VISITOR_ONLY_NOTICE = 'Site visits can only be assigned to a Site Visitor or the Owner.';

    public function __construct(private TenantContext $context, private LeadDirectory $leads) {}

    public function members(): Builder
    {
        return DB::table('memberships as member')->join('users as user', 'user.id', '=', 'member.user_id')
            ->where('member.tenant_id', $this->context->id())->where('member.status', 'active')->where('user.status', 'active')
            ->select(['member.id', 'member.public_id', 'user.name']);
    }

    public function tasks(): Builder
    {
        return DB::table('lead_tasks as task')->where('task.tenant_id', $this->context->id());
    }

    /** Members who can own a lead: Owner, Manager, Sales, or a custom role with CRM & Leads access. */
    public function leadHandlers(): Builder
    {
        return LeadHandlers::constrain($this->members());
    }

    /** Who can be sent on a visit: Site Visitors, and the Owner, who may step in on any visit. */
    public function siteVisitors(): Builder
    {
        return $this->members()->leftJoin('workspace_roles as visitor_role', fn ($join) => $join
            ->on('visitor_role.id', '=', 'member.custom_role_id')->on('visitor_role.tenant_id', '=', 'member.tenant_id'))
            ->where(fn ($query) => $query
                ->where('member.role', 'owner')
                ->orWhere(fn ($builtin) => $builtin->whereNull('member.custom_role_id')
                    ->where('member.role', 'site_visitor'))
                ->orWhere(fn ($custom) => $custom->whereNotNull('member.custom_role_id')
                    ->whereJsonContains('visitor_role.permissions', Permission::EditSiteVisits->value)
                    ->whereRaw('NOT JSON_CONTAINS(COALESCE(visitor_role.permissions, "[]"), ?)', [json_encode(Permission::EditLeads->value)])
                    ->whereRaw('NOT JSON_CONTAINS(COALESCE(visitor_role.permissions, "[]"), ?)', [json_encode(Permission::EditBoq->value)])));
    }

    public function listing(bool $includeArchived = false): Builder
    {
        return $this->tasks()->join('leads as lead', function ($join) {
            $join->on('lead.id', '=', 'task.lead_id')->on('lead.tenant_id', '=', 'task.tenant_id');
        })->when(! $includeArchived, fn ($q) => $q->whereNull('lead.archived_at'))->leftJoin('memberships as member', function ($join) {
            $join->on('member.id', '=', 'task.assignee_id')->on('member.tenant_id', '=', 'task.tenant_id');
        })->leftJoin('users as assignee', 'assignee.id', '=', 'member.user_id')
            ->select(['task.id', 'task.public_id', 'task.kind', 'task.state', 'task.starts_at', 'task.location', 'task.notes',
                'lead.public_id as lead_public_id', 'lead.url_reference as lead_url_reference', 'lead.name as lead_name', 'assignee.name as assignee',
                'member.public_id as assignee_public_id']);
    }

    public function detailedListing(bool $includeArchived = false): Builder
    {
        return $this->listing($includeArchived)
            ->leftJoin('memberships as behalf_member', function ($join) {
                $join->on('behalf_member.id', '=', 'task.on_behalf_of_id')
                    ->on('behalf_member.tenant_id', '=', 'task.tenant_id');
            })
            ->leftJoin('users as behalf_user', 'behalf_user.id', '=', 'behalf_member.user_id')
            ->leftJoin('memberships as req_by_member', function ($join) {
                $join->on('req_by_member.id', '=', 'task.reassign_requested_by_id')
                    ->on('req_by_member.tenant_id', '=', 'task.tenant_id');
            })
            ->leftJoin('users as req_by_user', 'req_by_user.id', '=', 'req_by_member.user_id')
            ->leftJoin('memberships as req_to_member', function ($join) {
                $join->on('req_to_member.id', '=', 'task.reassign_requested_to_id')
                    ->on('req_to_member.tenant_id', '=', 'task.tenant_id');
            })
            ->leftJoin('users as req_to_user', 'req_to_user.id', '=', 'req_to_member.user_id')
            ->leftJoin('memberships as lead_owner_member', function ($join) {
                $join->on('lead_owner_member.id', '=', 'lead.assignee_id')
                    ->on('lead_owner_member.tenant_id', '=', 'lead.tenant_id');
            })
            ->leftJoin('users as lead_owner_user', 'lead_owner_user.id', '=', 'lead_owner_member.user_id')
            ->leftJoin('site_visit_statuses as visit_status', function ($join) {
                $join->on('visit_status.id', '=', 'task.visit_status_id')
                    ->on('visit_status.tenant_id', '=', 'task.tenant_id');
            })
            ->addSelect([
                'task.visit_started_at', 'task.visit_submitted_at', 'task.visit_duration_seconds', 'task.visit_report',
                'task.visit_review_state', 'task.visit_reviewed_at', 'task.visit_review_remarks', 'task.visit_reviewed_by',
                'visit_status.name as visit_status_name',
                'visit_status.public_id as visit_status_public_id',
                'task.title',
                'task.location_lat',
                'task.location_lng',
                'task.on_behalf_of_id',
                'behalf_member.public_id as on_behalf_public_id',
                'behalf_user.name as on_behalf_name',
                'task.reassign_request_state',
                'task.reassign_request_reason',
                'task.reassign_requested_at',
                'req_by_user.name as reassign_requested_by_name',
                'req_to_member.public_id as reassign_requested_to_public_id',
                'req_to_user.name as reassign_requested_to_name',
                'lead_owner_member.public_id as lead_owner_public_id',
                'lead_owner_user.name as lead_owner_name',
                'task.reschedule_count',
                'task.previous_starts_at',
                'task.rescheduled_at',
                'task.reschedule_reason',
                'task.finished_at',
                'task.created_at',
            ]);
    }

    public function schedule(string $leadId, array $fields, int $actor): object
    {
        return DB::transaction(function () use ($leadId, $fields, $actor): object {
            DB::table('tenants')->where('id', $this->context->id())->where('status', 'active')->lockForUpdate()->firstOrFail();
            $lead = $this->leads->find($leadId, lock: true);
            $key = hash('sha256', strtolower($fields['request_key']));
            unset($fields['request_key']);
            ksort($fields);
            $fingerprint = hash('sha256', json_encode([$lead->public_id, $fields], JSON_THROW_ON_ERROR));
            $saved = $this->tasks()->where('task.request_key', $key)->first();
            if ($saved !== null) {
                if (! hash_equals($saved->request_fingerprint, $fingerprint)) {
                    throw new PlanConflict('This request key is already in use for different lead work.');
                }

                return $saved;
            }
            $this->requireWorkableLead($lead);
            $member = null;
            $onBehalfId = null;
            if ($fields['kind'] === 'site_visit') {
                if (! IntegrationPlan::allows($this->context->id(), 'site_visit')) {
                    throw new EntitlementDenied(self::VISIT_PLAN_NOTICE);
                }
                if ($this->hasOpenVisit($lead)) {
                    throw ValidationException::withMessages(['visit' => self::OPEN_VISIT_NOTICE]);
                }
                $this->requireVisitDay($fields['starts_at']);
                if (! empty($fields['assignee'])) {
                    abort_unless(app(SiteVisitWorkflow::class)->canAssign($this->membershipOf($actor)), 403, 'Only Owner/Admin or Site Visitor Lead can assign site visits.');
                    $member = $this->siteVisitors()->where('member.public_id', $fields['assignee'])->first();
                    if ($member === null) {
                        throw ValidationException::withMessages(['assignee' => self::VISITOR_ONLY_NOTICE]);
                    }
                    if (! empty($fields['on_behalf_of'])) {
                        $behalfMember = $this->members()->where('member.public_id', $fields['on_behalf_of'])->firstOrFail();
                        if ((int) $behalfMember->id !== (int) $member->id) {
                            $onBehalfId = (int) $behalfMember->id;
                        }
                    } elseif (! empty($lead->assignee_id) && (int) $lead->assignee_id !== (int) $member->id) {
                        $onBehalfId = (int) $lead->assignee_id;
                    }
                }
            } else {
                $member = $this->members()->where('member.public_id', $fields['assignee'])->firstOrFail();
            }
            $lat = isset($fields['location_lat']) && is_numeric($fields['location_lat']) ? round((float) $fields['location_lat'], 7) : null;
            $lng = isset($fields['location_lng']) && is_numeric($fields['location_lng']) ? round((float) $fields['location_lng'], 7) : null;
            if ($fields['kind'] === 'site_visit' && ($lat === null || $lng === null)) {
                // A map link pasted into the address gives the site pin the Reached GPS is compared with.
                [$lat, $lng] = $this->sitePin($fields['location'] ?? null, $lead) ?? [null, null];
            }

            $id = DB::table('lead_tasks')->insertGetId([
                'public_id' => (string) Str::ulid(), 'tenant_id' => $this->context->id(), 'lead_id' => $lead->id,
                'assignee_id' => $member?->id, 'on_behalf_of_id' => $onBehalfId,
                'kind' => $fields['kind'], 'starts_at' => $fields['starts_at'],
                'location' => $fields['location'] ?? null, 'location_lat' => $lat, 'location_lng' => $lng,
                'notes' => $fields['notes'] ?? null,
                'title' => $fields['title'] ?? null, 'task_type' => $fields['task_type'] ?? null,
                'priority' => $fields['priority'] ?? 'normal',
                'request_key' => $key, 'request_fingerprint' => $fingerprint, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $task = $this->tasks()->where('task.id', $id)->firstOrFail();
            if ($fields['kind'] === 'follow_up') {
                $this->syncLeadCallbackAt((int) $lead->id);
            }
            $this->leads->activity($lead, $actor, 'task.scheduled', details: array_filter([
                'task' => $task->public_id,
                'kind' => $task->kind,
                'starts_at' => $task->starts_at,
                'assignee' => $member?->public_id,
                'on_behalf_of' => $onBehalfId !== null ? ($fields['on_behalf_of'] ?? 'lead_owner') : null,
            ], fn ($v) => $v !== null));
            if ($fields['kind'] === 'site_visit') {
                app(SiteVisitAttachments::class)->ensureDefaultFolders([(int) $task->id]);
                $this->leads->advanceTo((int) $lead->id, 'site_visit_scheduled', $actor);
            }

            return $task;
        }, 3);
    }

    /** Why a new site visit cannot be booked for this lead right now, or null when it can. */
    public function visitBookingBlocker(object $lead): ?string
    {
        return match (true) {
            ! IntegrationPlan::allows($this->context->id(), 'site_visit') => self::VISIT_PLAN_NOTICE,
            $this->hasOpenVisit($lead) => self::OPEN_VISIT_NOTICE,
            default => null,
        };
    }

    /** A visit is booked for today or later, never for a day that has already passed. */
    public function requireVisitDay(string $startsAtUtc, string $field = 'starts_at'): void
    {
        if (CarbonImmutable::parse($startsAtUtc, 'UTC')->lt(WorkScheduleClock::current()->today)) {
            throw ValidationException::withMessages([$field => 'Choose today or a future date for the site visit.']);
        }
    }

    /**
     * The map pin of a visit's address: from the address text, or the pin the client gave with their enquiry when
     * the visit is at that same address.
     *
     * @return array{0:float,1:float}|null
     */
    private function sitePin(?string $location, object $lead): ?array
    {
        $pin = SiteCoordinates::fromText($location);
        if ($pin !== null) {
            return $pin;
        }
        $intake = json_decode((string) ($lead->intake ?? ''), true) ?: [];
        $address = is_string($intake['property_address'] ?? null) ? trim($intake['property_address']) : '';
        if ($address === '' || mb_strtolower(trim((string) $location)) !== mb_strtolower(mb_substr($address, 0, 255))) {
            return null;
        }
        $lat = $intake['property_lat'] ?? null;
        $lng = $intake['property_lng'] ?? null;

        return is_numeric($lat) && is_numeric($lng) ? SiteCoordinates::fromText(sprintf('%.7F, %.7F', $lat, $lng)) : null;
    }

    private function hasOpenVisit(object $lead): bool
    {
        return $this->tasks()->where('task.lead_id', $lead->id)->where('task.kind', 'site_visit')->where('task.state', 'open')->exists();
    }

    /** The acting user's membership, with the permissions of a custom role when they hold one. */
    private function membershipOf(int $userId): ?object
    {
        return DB::table('memberships as member')
            ->leftJoin('workspace_roles as role', fn ($join) => $join->on('role.id', '=', 'member.custom_role_id')->on('role.tenant_id', '=', 'member.tenant_id'))
            ->where('member.tenant_id', $this->context->id())->where('member.user_id', $userId)->where('member.status', 'active')
            ->first(['member.*', 'role.permissions as custom_role_permissions']);
    }

    public function skipSiteVisit(string $leadId, int $actor): void
    {
        DB::transaction(function () use ($leadId, $actor): void {
            $lead = $this->leads->find($leadId, lock: true);
            if ($this->tasks()->where('task.lead_id', $lead->id)->where('task.kind', 'site_visit')
                ->whereIn('task.state', ['open', 'complete'])->exists()) {
                throw new PlanConflict('A site visit is already scheduled or completed.');
            }
            if (! $this->leads->history($lead)->where('kind', 'lead.no_visit')->exists()) {
                $this->leads->activity($lead, $actor, 'lead.no_visit');
            }
        }, 3);
    }

    public function finish(string $leadId, string $taskId, string $state, int $actor): void
    {
        DB::transaction(function () use ($leadId, $taskId, $state, $actor): void {
            $lead = $this->leads->find($leadId, lock: true);
            $query = FriendlyUrl::where($this->tasks()->where('task.lead_id', $lead->id), $taskId, 'task');
            $task = (clone $query)->lockForUpdate()->firstOrFail();
            if ($task->state === $state) {
                return;
            }
            if ($task->state !== 'open') {
                throw new PlanConflict('This task is already closed.');
            }
            if ($task->kind === 'site_visit' && $state === 'complete' && $task->visit_submitted_at === null) {
                throw ValidationException::withMessages(['state' => 'Use Start visit and Final Submit to complete this visit.']);
            }
            if ($task->kind === 'site_visit' && $state === 'cancelled') {
                // The assigned visitor is the one on the phone with the client, so they may record the cancellation too.
                $membership = $this->membershipOf($actor);
                $isAssignee = $membership !== null && (int) $task->assignee_id === (int) $membership->id;
                abort_unless($isAssignee || app(SiteVisitWorkflow::class)->canAssign($membership), 403,
                    'Only Owner/Admin, the Site Visitor Lead or the assigned visitor can cancel a site visit.');
                if ($task->visit_started_at !== null) {
                    throw ValidationException::withMessages(['visit' => 'This visit has started. Use Stop & Submit to finish it.']);
                }
            }
            $query->update(['state' => $state, 'finished_at' => now(), 'updated_at' => now()]);
            if ($task->kind === 'follow_up') {
                $this->syncLeadCallbackAt((int) $lead->id);
            }
            $this->leads->activity($lead, $actor, 'task.'.$state, details: ['task' => $task->public_id, 'kind' => $task->kind]);
            if ($task->kind === 'site_visit' && $state === 'complete') {
                $this->leads->advanceTo((int) $lead->id, 'site_visit_completed', $actor);
            }
            if ($task->kind === 'site_visit' && $state === 'cancelled') {
                $this->leads->undoVisitScheduled((int) $lead->id, $actor);
            }
        }, 3);
    }

    public function editSiteVisit(string $leadId, string $taskId, array $fields, int $actor): void
    {
        DB::transaction(function () use ($leadId, $taskId, $fields, $actor): void {
            $lead = $this->leads->find($leadId, lock: true);
            $visit = FriendlyUrl::where($this->tasks()->where('task.lead_id', $lead->id)->where('task.kind', 'site_visit'), $taskId, 'task')
                ->lockForUpdate()->firstOrFail(['task.assignee_id', 'task.public_id']);
            $activeMember = $this->members()->where('member.id', $visit->assignee_id)->first();
            $assigneePublicId = ! empty($fields['assignee'])
                ? (string) $fields['assignee']
                : ($activeMember !== null ? (string) $activeMember->public_id : '');
            $this->reschedule($lead->public_id, $visit->public_id, ['assignee' => $assigneePublicId] + $fields, $actor);
            if ($fields['state'] !== 'open') {
                $this->finish($lead->public_id, $visit->public_id, $fields['state'], $actor);
            }
            if (array_key_exists('visit_status_id', $fields)) {
                // The studio's own name for this state (null = the built-in one).
                $this->tasks()->where('task.public_id', $visit->public_id)->update(['task.visit_status_id' => $fields['visit_status_id']]);
            }
        }, 3);
    }

    public function snooze(string $leadId, string $taskId, bool $resume, ?int $actor = null): void
    {
        DB::transaction(function () use ($leadId, $taskId, $resume, $actor): void {
            $lead = $this->leads->find($leadId, lock: true);
            $query = FriendlyUrl::where($this->tasks()->where('task.lead_id', $lead->id), $taskId, 'task');
            $task = (clone $query)->lockForUpdate()->firstOrFail();
            if ($task->state !== 'open') {
                throw new PlanConflict('Only open tasks can be snoozed.');
            }
            if ($resume && $task->snoozed_until === null) {
                return;
            }
            $until = $resume ? null : now()->utc()->addHours(2)->toDateTimeString();
            $query->update(['snoozed_until' => $until, 'updated_at' => now()]);
            if ($task->kind === 'follow_up') {
                $this->syncLeadCallbackAt((int) $lead->id);
            }
            $this->leads->activity($lead, $actor, $resume ? 'task.resumed' : 'task.snoozed', details: [
                'task' => $task->public_id, 'kind' => $task->kind, 'snoozed_until' => $until,
            ]);
        });
    }

    public function reschedule(string $leadId, string $taskId, array $fields, int $actor): void
    {
        DB::transaction(function () use ($leadId, $taskId, $fields, $actor): void {
            $lead = $this->leads->find($leadId, lock: true);
            $query = FriendlyUrl::where($this->tasks()->where('task.lead_id', $lead->id), $taskId, 'task');
            $task = (clone $query)->lockForUpdate()->firstOrFail();
            if ($task->state !== 'open') {
                throw new PlanConflict('Only open tasks can be rescheduled.');
            }
            if ($task->kind === 'site_visit') {
                abort_unless(app(SiteVisitWorkflow::class)->canAssign($this->membershipOf($actor)), 403, 'Only Owner/Admin or Site Visitor Lead can change visit schedules.');
            }
            $this->requireWorkableLead($lead);
            if ($task->kind === 'site_visit' && $task->visit_started_at !== null) {
                throw ValidationException::withMessages(['visit' => 'This visit has started. Schedule a separate future visit instead.']);
            }
            $location = $task->kind === 'site_visit' ? trim((string) ($fields['location'] ?? '')) : null;
            if ($task->kind === 'site_visit' && $location === '') {
                throw ValidationException::withMessages(['location' => 'The location field is required for site visits.']);
            }
            if (! empty($fields['assignee'])) {
                if ($task->kind === 'site_visit') {
                    $member = $this->siteVisitors()->where('member.public_id', $fields['assignee'])->first();
                    if ($member === null) {
                        throw ValidationException::withMessages(['assignee' => self::VISITOR_ONLY_NOTICE]);
                    }
                } else {
                    $member = $this->members()->where('member.public_id', $fields['assignee'])->firstOrFail();
                }
            } elseif (! empty($task->assignee_id)) {
                $member = DB::table('memberships')->where('tenant_id', $this->context->id())->where('id', $task->assignee_id)->first(['id', 'public_id']);
            } else {
                $member = null;
            }
            $prevTime = CarbonImmutable::parse((string) $task->starts_at, 'UTC')->format('Y-m-d H:i:s');
            $nextTime = CarbonImmutable::parse((string) $fields['starts_at'], 'UTC')->format('Y-m-d H:i:s');
            $timeChanged = $prevTime !== $nextTime;
            if ($task->kind === 'site_visit' && $timeChanged) {
                $this->requireVisitDay($nextTime);
            }
            $assigneeChanged = (int) ($task->assignee_id ?? 0) !== (int) ($member->id ?? 0);
            $locationChanged = $task->kind === 'site_visit' && trim((string) ($task->location ?? '')) !== (string) $location;

            $updates = [
                'assignee_id' => $member?->id,
                'starts_at' => $fields['starts_at'],
                'snoozed_until' => null,
                'location' => $location,
                'notes' => array_key_exists('notes', $fields) ? $fields['notes'] : $task->notes,
                'updated_at' => now(),
            ];
            if ($task->kind === 'site_visit') {
                if (array_key_exists('location_lat', $fields)) {
                    $updates['location_lat'] = $fields['location_lat'] !== null && is_numeric($fields['location_lat'])
                        ? round((float) $fields['location_lat'], 7) : null;
                }
                if (array_key_exists('location_lng', $fields)) {
                    $updates['location_lng'] = $fields['location_lng'] !== null && is_numeric($fields['location_lng'])
                        ? round((float) $fields['location_lng'], 7) : null;
                }
                if ($locationChanged && ! (is_numeric($fields['location_lat'] ?? null) && is_numeric($fields['location_lng'] ?? null))) {
                    // A new address makes the old pin wrong; a map link in the new address gives the new one.
                    [$updates['location_lat'], $updates['location_lng']] = $this->sitePin($location, $lead) ?? [null, null];
                }
                if (array_key_exists('on_behalf_of', $fields)) {
                    if (! empty($fields['on_behalf_of'])) {
                        $behalfMember = $this->members()->where('member.public_id', $fields['on_behalf_of'])->firstOrFail();
                        $updates['on_behalf_of_id'] = (int) $behalfMember->id !== (int) ($member->id ?? 0) ? (int) $behalfMember->id : null;
                    } else {
                        $updates['on_behalf_of_id'] = (! empty($lead->assignee_id) && (int) $lead->assignee_id !== (int) ($member->id ?? 0))
                            ? (int) $lead->assignee_id
                            : null;
                    }
                } elseif ($assigneeChanged && $member !== null) {
                    $principalId = ! empty($lead->assignee_id) ? (int) $lead->assignee_id : (int) ($task->assignee_id ?? 0);
                    $updates['on_behalf_of_id'] = $principalId > 0 && $principalId !== (int) $member->id ? $principalId : null;
                }
                if ($assigneeChanged && ($task->reassign_request_state ?? null) === 'pending') {
                    $updates['reassign_request_state'] = 'approved';
                }
            }
            if (array_key_exists('title', $fields)) {
                $updates['title'] = trim((string) $fields['title']) !== '' ? mb_substr(trim((string) $fields['title']), 0, 150) : $task->title;
            }
            if ($timeChanged) {
                $updates['reschedule_count'] = (int) ($task->reschedule_count ?? 0) + 1;
                $updates['previous_starts_at'] = $task->starts_at;
                $updates['rescheduled_at'] = now();
            }
            if (array_key_exists('reschedule_reason', $fields) && trim((string) $fields['reschedule_reason']) !== '') {
                $updates['reschedule_reason'] = mb_substr(trim((string) $fields['reschedule_reason']), 0, 255);
            }

            $query->update($updates);
            if ($task->kind === 'follow_up') {
                $this->syncLeadCallbackAt((int) $lead->id);
            }
            if ($timeChanged || $assigneeChanged || $locationChanged) {
                $this->leads->activity($lead, $actor, 'task.rescheduled', details: array_filter([
                    'task' => $task->public_id,
                    'kind' => $task->kind,
                    'previous_starts_at' => $task->starts_at,
                    'starts_at' => $fields['starts_at'],
                    'assignee' => $member?->public_id,
                    'reschedule_reason' => $updates['reschedule_reason'] ?? null,
                    // What this edit changed, so the bell can tell a new visitor from a new time.
                    'changed' => array_keys(array_filter(['time' => $timeChanged, 'assignee' => $assigneeChanged, 'location' => $locationChanged])),
                ], fn ($v) => $v !== null));
            }
        }, 3);
    }

    /**
     * A logged call is the follow-up being done: close the lead's open follow-up tasks so they
     * stop showing as overdue. With $all, every open follow-up is closed because a new one
     * replaces them; otherwise only the ones that are already due.
     * Called while the lead is locked.
     */
    public function completeFollowUpsByCall(object $lead, int $actor, bool $all): int
    {
        $due = $this->tasks()->where('task.lead_id', $lead->id)->where('task.kind', 'follow_up')->where('task.state', 'open')
            ->when(! $all, fn (Builder $open) => $open->whereRaw('GREATEST(task.starts_at, COALESCE(task.snoozed_until, task.starts_at)) <= ?', [now()]))
            ->lockForUpdate()->get(['task.id', 'task.public_id']);
        if ($due->isEmpty()) {
            return 0;
        }
        DB::table('lead_tasks')->where('tenant_id', $this->context->id())->whereIn('id', $due->pluck('id'))
            ->update(['state' => 'complete', 'finished_at' => now(), 'updated_at' => now()]);
        $this->syncLeadCallbackAt((int) $lead->id);
        foreach ($due as $task) {
            $this->leads->activity($lead, $actor, 'task.complete', details: ['task' => $task->public_id, 'kind' => 'follow_up', 'by' => 'call']);
        }

        return $due->count();
    }

    private function requireWorkableLead(object $lead): void
    {
        if ($lead->archived_at !== null) {
            throw new PlanConflict('Restore this archived lead before scheduling or rescheduling work.');
        }
        if ($this->leads->statuses()->where('id', $lead->status_id)->value('stage') === 'closed'
            && ! DB::table('lead_conversions')->where('tenant_id', $this->context->id())->where('lead_id', $lead->id)->exists()) {
            throw new PlanConflict('Reopen this closed lead before scheduling or rescheduling work.');
        }
    }

    /** Points the lead's callback date at its next open follow-up, or clears it when none is left. */
    private function syncLeadCallbackAt(int $leadId): void
    {
        $nextOpenFollowUp = $this->tasks()
            ->where('task.lead_id', $leadId)
            ->where('task.kind', 'follow_up')
            ->where('task.state', 'open')
            ->selectRaw('MIN(GREATEST(task.starts_at, COALESCE(task.snoozed_until, task.starts_at))) AS effective_due')
            ->value('effective_due');

        DB::table('leads')
            ->where('tenant_id', $this->context->id())
            ->where('id', $leadId)
            ->update([
                'callback_at' => $nextOpenFollowUp,
            ]);
    }

    public function requestReassignment(
        string $leadId,
        string $taskId,
        int $requesterMemberId,
        ?string $requestedToPublicId,
        string $reason,
        int $actor
    ): void {
        DB::transaction(function () use ($leadId, $taskId, $requesterMemberId, $requestedToPublicId, $reason, $actor): void {
            $lead = $this->leads->find($leadId, lock: true);
            $query = FriendlyUrl::where($this->tasks()->where('task.lead_id', $lead->id)->where('task.kind', 'site_visit'), $taskId, 'task');
            $task = (clone $query)->lockForUpdate()->firstOrFail();
            if ($task->state !== 'open') {
                throw new PlanConflict('Only open site visits can request reassignment.');
            }
            abort_unless((int) $task->assignee_id === $requesterMemberId, 403, 'Only the assigned visitor can request reassignment.');
            if ($task->visit_started_at !== null) {
                throw ValidationException::withMessages(['visit' => 'A started visit cannot request reassignment. Schedule a future visit instead.']);
            }
            $requestedToId = null;
            if ($requestedToPublicId !== null && $requestedToPublicId !== '') {
                $target = $this->siteVisitors()->where('member.public_id', $requestedToPublicId)->firstOrFail();
                if ((int) $target->id === $requesterMemberId) {
                    throw ValidationException::withMessages(['requested_assignee' => 'Choose another visitor.']);
                }
                $requestedToId = (int) $target->id;
            }
            $cleanReason = mb_substr(trim($reason), 0, 255);
            $query->update([
                'reassign_requested_by_id' => $requesterMemberId,
                'reassign_requested_to_id' => $requestedToId,
                'reassign_request_reason' => $cleanReason,
                'reassign_request_state' => 'pending',
                'reassign_requested_at' => now(),
                'updated_at' => now(),
            ]);
            $this->leads->activity($lead, $actor, 'task.reassign_requested', details: array_filter([
                'task' => $task->public_id,
                'requested_to' => $requestedToPublicId,
                'reason' => $cleanReason,
            ], fn ($v) => $v !== null && $v !== ''));
        }, 3);
    }

    public function reviewReassignment(
        string $leadId,
        string $taskId,
        string $decision,
        ?string $assigneePublicId,
        int $actor
    ): void {
        DB::transaction(function () use ($leadId, $taskId, $decision, $assigneePublicId, $actor): void {
            abort_unless(app(SiteVisitWorkflow::class)->canAssign($this->membershipOf($actor)), 403);
            $lead = $this->leads->find($leadId, lock: true);
            $query = FriendlyUrl::where($this->tasks()->where('task.lead_id', $lead->id)->where('task.kind', 'site_visit'), $taskId, 'task');
            $task = (clone $query)->lockForUpdate()->firstOrFail();
            if ($task->state !== 'open') {
                throw new PlanConflict('Only open site visits can be reassigned.');
            }
            abort_unless($task->reassign_request_state === 'pending', 409, 'This reassignment request has already been handled.');
            if ($task->visit_started_at !== null && $decision === 'approve') {
                throw ValidationException::withMessages(['visit' => 'A started visit cannot be reassigned. Schedule a future visit instead.']);
            }
            if ($decision === 'decline') {
                $query->update([
                    'reassign_request_state' => 'declined',
                    'updated_at' => now(),
                ]);
                $this->leads->activity($lead, $actor, 'task.reassign_declined', details: ['task' => $task->public_id]);

                return;
            }

            $newMember = null;
            if ($assigneePublicId !== null && $assigneePublicId !== '') {
                $newMember = $this->siteVisitors()->where('member.public_id', $assigneePublicId)->firstOrFail();
            } elseif (! empty($task->reassign_requested_to_id)) {
                $newMember = $this->siteVisitors()->where('member.id', $task->reassign_requested_to_id)->firstOrFail();
            }
            if ($newMember === null) {
                throw ValidationException::withMessages(['assignee' => 'Select a substitute team member to assign this site visit.']);
            }
            if ((int) $newMember->id === (int) $task->assignee_id) {
                throw ValidationException::withMessages(['assignee' => 'Choose another visitor.']);
            }

            $principalId = ! empty($task->on_behalf_of_id)
                ? (int) $task->on_behalf_of_id
                : (! empty($lead->assignee_id) ? (int) $lead->assignee_id : (int) $task->assignee_id);
            $onBehalfId = $principalId !== (int) $newMember->id ? $principalId : null;

            $query->update([
                'assignee_id' => $newMember->id,
                'on_behalf_of_id' => $onBehalfId,
                'reassign_request_state' => 'approved',
                'updated_at' => now(),
            ]);
            $this->leads->activity($lead, $actor, 'task.reassign_approved', details: [
                'task' => $task->public_id,
                'assignee' => $newMember->public_id,
            ]);
        }, 3);
    }
}
