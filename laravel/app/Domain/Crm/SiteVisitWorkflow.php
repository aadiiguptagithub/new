<?php

namespace App\Domain\Crm;

use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Tenancy\WorkspaceRoles;
use App\Models\User;
use App\Support\FriendlyUrl;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SiteVisitWorkflow
{
    public const OVERDUE_GRACE_MINUTES = 30;

    public const CONFIRMATION_STATUSES = [
        'confirmed' => 'Confirmed',
        'reconfirm' => 'Re-confirm',
        'reschedule' => 'Reschedule',
        'cancelled' => 'Cancelled',
    ];

    public const CONFIRMATION_METHODS = [
        'call' => 'Call',
        'whatsapp' => 'WhatsApp',
    ];

    public const CONFIRMATION_REASONS = [
        'Client confirmed visit',
        'Not picked',
        'Switched off / unreachable',
        'Wanted to reschedule',
        'Client cancelled / not interested',
        'Other',
    ];

    /** What the visitor records at Final Submit, after asking the client whether the BOQ should be made. */
    public const BOQ_ANSWERS = [
        'yes' => 'Yes, make the BOQ',
        'later' => 'Will tell later',
        'no' => 'No BOQ needed',
    ];

    /** The Site Visitor Lead and the Owner always review; other roles are switched on in settings. */
    private const FIXED_REVIEWERS = ['owner', 'site_visitor_lead'];

    /** A Reached GPS further than this from the site pin needs the visitor's reason. It never blocks the visit. */
    public const FAR_FROM_SITE_METERS = 500;

    /** How much of the phone's own GPS error is forgiven on top of that. */
    public const GPS_ERROR_ALLOWANCE_METERS = 500;

    /** A phone that knows its place no better than this has only guessed the area: Reached needs the visitor's reason. */
    public const ROUGH_GPS_METERS = 5000;

    public function __construct(private TenantContext $context, private LeadDirectory $leads) {}

    public function settings(): array
    {
        $values = app(WorkspaceSettings::class)->read(fresh: true);
        $configured = $values['values']['site_visit']['reviewer_roles'] ?? [];
        $chosen = array_intersect($configured, array_keys($this->roleChoices()));

        return ['reviewer_roles' => array_values(array_unique([...self::FIXED_REVIEWERS, ...$chosen]))];
    }

    public function roleChoices(): array
    {
        $roles = [
            'site_visitor_lead' => WorkspaceRoles::BUILTIN_ROLES['site_visitor_lead']['name'],
            'owner' => WorkspaceRoles::BUILTIN_ROLES['owner']['name'],
        ];
        foreach (app(WorkspaceRoles::class)->listRoles() as $role) {
            $perms = is_array($role->permissions_list ?? null) ? $role->permissions_list : [];
            if (in_array(Permission::ReviewSiteVisits->value, $perms, true)) {
                $roles['custom:'.$role->public_id] = $role->name;
            }
        }

        return $roles;
    }

    public function saveSettings(User $actor, array $data): void
    {
        DB::transaction(function () use ($actor, $data): void {
            Gate::forUser($actor)->authorize(Permission::ManageCompany->value);
            $tenant = $this->context->id();
            DB::table('tenants')->where('id', $tenant)->lockForUpdate()->firstOrFail();
            $current = app(WorkspaceSettings::class)->read(fresh: true);
            if ((int) $data['revision'] !== (int) $current['revision']) {
                throw ValidationException::withMessages(['revision' => 'Settings changed. Reload before saving.']);
            }
            if (array_diff($data['reviewer_roles'], array_keys($this->roleChoices())) !== []) {
                throw ValidationException::withMessages(['reviewer_roles' => 'Only Site Visitor Lead, Owner/Admin, or custom roles with Site Visit Review permission can review visits.']);
            }
            $values = $current['values'];
            $values['site_visit'] = ['reviewer_roles' => array_values(array_unique([...self::FIXED_REVIEWERS, ...$data['reviewer_roles']]))];
            DB::table('workspace_settings')->upsert([
                'tenant_id' => $tenant, 'revision' => $current['revision'] + 1,
                'preferences' => json_encode($values, JSON_THROW_ON_ERROR), 'updated_by' => $actor->id,
                'created_at' => now(), 'updated_at' => now(),
            ], ['tenant_id'], ['revision', 'preferences', 'updated_by', 'updated_at']);
        }, 3);
    }

    /** @param  (Closure(): list<string>)|null  $reviewerRoles  the studio's reviewer roles, when many members are checked at once */
    public function canReview(?object $membership, ?Closure $reviewerRoles = null): bool
    {
        if ($membership === null || $membership->role === 'site_visitor') {
            return false;
        }
        if ($membership->role === 'owner') {
            return true;
        }
        $custom = empty($membership->custom_role_id) ? null : ($membership->custom_role_ref ?? DB::table('workspace_roles')
            ->where('tenant_id', $this->context->id())->where('id', $membership->custom_role_id)->value('public_id'));
        if ($custom === null && $membership->role === 'site_visitor_lead') {
            return true;
        }
        $key = $custom === null ? (string) $membership->role : 'custom:'.$custom;
        if (! in_array($key, $reviewerRoles === null ? $this->settings()['reviewer_roles'] : $reviewerRoles(), true)) {
            return false;
        }

        return Permission::ReviewSiteVisits->allowedForMembership($membership);
    }

    public function canAssign(?object $membership): bool
    {
        return $membership !== null && Permission::AssignSiteVisits->allowedForMembership($membership);
    }

    public function canAccessSiteVisits(?object $membership): bool
    {
        return $membership !== null && (
            Permission::EditSiteVisits->allowedForMembership($membership)
            || Permission::AssignSiteVisits->allowedForMembership($membership)
            || $this->canReview($membership)
        );
    }

    public function canHandleVisit(?object $membership, object $task): bool
    {
        if ($membership === null || ! Permission::EditSiteVisits->allowedForMembership($membership)) {
            return false;
        }
        $memberId = (int) ($membership->membership_id ?? $membership->id ?? 0);

        return (empty($membership->custom_role_id) && in_array($membership->role, ['site_visitor_lead', 'owner'], true))
            || ($memberId > 0 && (int) ($task->assignee_id ?? 0) === $memberId);
    }

    /**
     * Going on site (Start, Reached, GPS check-in, Final Submit) is for the assigned visitor. The
     * Owner may step in on any visit. A Site Visitor Lead assigns and reviews but does not go on site.
     */
    public function canRunVisit(?object $membership, object $task): bool
    {
        if (! $this->canHandleVisit($membership, $task)) {
            return false;
        }

        return $membership->role === 'owner' || $this->isAssignee($membership, $task);
    }

    /** Nobody approves their own visit while somebody else is there to review it. */
    public function canReviewVisit(?object $membership, object $task): bool
    {
        if (! $this->canReview($membership)) {
            return false;
        }

        return ! $this->isAssignee($membership, $task) || ! $this->hasOtherReviewer((int) ($membership->membership_id ?? $membership->id));
    }

    public function authorizeWork(object $task, int $actor): void
    {
        abort_unless($this->canHandleVisit($this->membershipOf($actor, lock: true), $task), 403);
        abort_unless($task->state === 'open' && $task->visit_submitted_at === null, 422, 'Closed visit files are read-only.');
    }

    private function isAssignee(object $membership, object $task): bool
    {
        $memberId = (int) ($membership->membership_id ?? $membership->id ?? 0);

        return $memberId > 0 && (int) ($task->assignee_id ?? 0) === $memberId;
    }

    private function hasOtherReviewer(int $exceptMemberId): bool
    {
        $roles = $this->reviewerRolesOnce();

        return DB::table('memberships as member')->join('users as user', 'user.id', '=', 'member.user_id')
            ->leftJoin('workspace_roles as role', fn ($join) => $join->on('role.id', '=', 'member.custom_role_id')->on('role.tenant_id', '=', 'member.tenant_id'))
            ->where('member.tenant_id', $this->context->id())->where('member.id', '<>', $exceptMemberId)
            ->where('member.status', 'active')->where('user.status', 'active')
            ->where(fn ($reviewers) => $reviewers->whereIn('member.role', self::FIXED_REVIEWERS)->orWhereNotNull('member.custom_role_id'))
            ->get(['member.id', 'member.role', 'member.custom_role_id', 'role.public_id as custom_role_ref', 'role.permissions as custom_role_permissions'])
            ->contains(fn (object $other): bool => $this->canReview($other, $roles));
    }

    /** Whether somebody other than the Owner assigns or reviews visits here: a Site Visitor Lead, or a role set up for it. */
    public function hasVisitDesk(): bool
    {
        $roles = $this->reviewerRolesOnce();

        return DB::table('memberships as member')->join('users as user', 'user.id', '=', 'member.user_id')
            ->leftJoin('workspace_roles as role', fn ($join) => $join->on('role.id', '=', 'member.custom_role_id')->on('role.tenant_id', '=', 'member.tenant_id'))
            ->where('member.tenant_id', $this->context->id())->where('member.role', '<>', 'owner')
            ->where('member.status', 'active')->where('user.status', 'active')
            ->get(['member.id', 'member.role', 'member.custom_role_id', 'role.public_id as custom_role_ref', 'role.permissions as custom_role_permissions'])
            ->contains(fn (object $other): bool => $this->canAssign($other) || $this->canReview($other, $roles));
    }

    /** The reviewer roles, read when the first member needs them and then kept for the rest of the list. */
    private function reviewerRolesOnce(): Closure
    {
        $roles = null;

        return function () use (&$roles): array {
            return $roles ??= $this->settings()['reviewer_roles'];
        };
    }

    /** The acting user's active membership, with the permissions of a custom role when they hold one. */
    private function membershipOf(int $userId, bool $lock = false): ?object
    {
        return DB::table('memberships as member')->join('users as user', 'user.id', '=', 'member.user_id')
            ->leftJoin('workspace_roles as role', fn ($join) => $join->on('role.id', '=', 'member.custom_role_id')->on('role.tenant_id', '=', 'member.tenant_id'))
            ->where('member.tenant_id', $this->context->id())->where('member.user_id', $userId)
            ->where('member.status', 'active')->where('user.status', 'active')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first(['member.id', 'member.role', 'member.custom_role_id', 'role.permissions as custom_role_permissions']);
    }

    /** The member doing a step on site; refuses anyone who may not run this visit. */
    private function fieldMember(object $task, int $userId): object
    {
        $membership = $this->membershipOf($userId);
        abort_unless($this->canRunVisit($membership, $task), 403, 'Only the assigned Site Visitor or the Owner can do this step on site.');

        return $membership;
    }

    public function task(string $leadRef, string $taskRef): array
    {
        $lead = FriendlyUrl::isRawUlid($leadRef) ? $this->leads->find($leadRef, lock: true) : $this->leads->findByUrlReference($leadRef);
        $task = FriendlyUrl::where(DB::table('lead_tasks')->where('tenant_id', $this->context->id())
            ->where('lead_id', $lead->id)->where('kind', 'site_visit'), $taskRef)->lockForUpdate()->firstOrFail();

        return [$lead, $task];
    }

    /** @return array{status:string,method:string,reason:string|null,notes:string|null,recorded_at:string,recorded_by:string,recorded_by_id:int} */
    /** One site visit of a lead, only to read: nothing is locked. */
    public function visit(string $leadRef, string $taskRef): object
    {
        $lead = FriendlyUrl::isRawUlid($leadRef) ? $this->leads->find($leadRef) : $this->leads->findByUrlReference($leadRef);

        return FriendlyUrl::where(DB::table('lead_tasks')->where('tenant_id', $this->context->id())
            ->where('lead_id', $lead->id)->where('kind', 'site_visit'), $taskRef)->firstOrFail();
    }

    public function confirm(object $lead, object $task, array $data, User $actor): array
    {
        if ($task->state !== 'open' || $task->visit_started_at !== null || $task->visit_submitted_at !== null) {
            throw ValidationException::withMessages(['visit' => 'Confirmation can only be updated before a visit is started.']);
        }
        $status = (string) ($data['confirm_status'] ?? '');
        $method = (string) ($data['confirm_method'] ?? 'call');
        $presetReason = trim((string) ($data['confirm_reason'] ?? ''));
        $customReason = trim((string) ($data['custom_reason'] ?? ''));
        $finalReason = $presetReason === 'Other'
            ? ($customReason !== '' ? $customReason : 'Other')
            : ($customReason !== '' && $presetReason !== '' ? $presetReason.' — '.$customReason : ($customReason !== '' ? $customReason : ($presetReason !== '' ? $presetReason : null)));
        $notes = trim((string) ($data['confirm_notes'] ?? '')) ?: null;
        if ($status === 'cancelled' && $finalReason === null) {
            throw ValidationException::withMessages(['confirm_reason' => 'Give the reason the visit was cancelled.']);
        }

        $entry = [
            'status' => $status,
            'method' => $method,
            'reason' => $finalReason,
            'notes' => $notes,
            'recorded_at' => now('UTC')->toIso8601String(),
            'recorded_by' => $actor->name,
            'recorded_by_id' => $actor->id,
        ];

        $report = json_decode($task->visit_report ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $history = is_array($report['confirmation_history'] ?? null) ? $report['confirmation_history'] : [];
        $history[] = $entry;
        $report['confirmation'] = $entry;
        $report['confirmation_history'] = array_slice($history, -15);

        if ($status === 'reschedule') {
            $newStartsUtc = CarbonImmutable::parse((string) $data['starts_at'], 'Asia/Kolkata')->utc()->toDateTimeString();
            app(LeadWork::class)->requireVisitDay($newStartsUtc);
            $newLocation = trim((string) ($data['location'] ?? '')) !== '' ? trim((string) $data['location']) : (string) ($task->location ?? '');
            $updates = [
                'starts_at' => $newStartsUtc,
                'location' => $newLocation,
                'reschedule_count' => (int) ($task->reschedule_count ?? 0) + 1,
                'previous_starts_at' => $task->starts_at,
                'rescheduled_at' => now(),
                'reschedule_reason' => mb_substr($finalReason ?: 'Rescheduled during confirmation', 0, 255),
                'visit_report' => json_encode($report, JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ];
            if ($notes !== null) {
                $updates['notes'] = $notes;
            }
            DB::table('lead_tasks')->where('tenant_id', $this->context->id())->where('id', $task->id)->update($updates);
            $this->leads->activity($lead, $actor->id, 'task.rescheduled', details: [
                'task' => $task->public_id,
                'kind' => 'site_visit',
                'previous_starts_at' => $task->starts_at,
                'starts_at' => $newStartsUtc,
                'method' => $method,
                'reschedule_reason' => $updates['reschedule_reason'],
            ]);

            return $entry;
        }

        DB::table('lead_tasks')->where('tenant_id', $this->context->id())->where('id', $task->id)->update([
            'visit_report' => json_encode($report, JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]);

        if ($status === 'cancelled') {
            app(LeadWork::class)->finish($lead->public_id, $task->public_id, 'cancelled', $actor->id);
        }

        $this->leads->activity($lead, $actor->id, 'visit.confirm', details: [
            'task' => $task->public_id,
            'status' => $status,
            'method' => $method,
            'reason' => $finalReason,
        ]);

        return $entry;
    }

    /** @return array{lat:float,lng:float,accuracy_m:int|null,captured_at:string,captured_by:string,captured_by_id:int,source:string} */
    public function reach(object $lead, object $task, array $data, User $actor): array
    {
        $member = $this->fieldMember($task, $actor->id);

        if ($task->state !== 'open' || $task->visit_started_at === null || $task->visit_submitted_at !== null) {
            throw ValidationException::withMessages(['visit' => 'Start the visit before marking Reached Site.']);
        }
        $report = json_decode($task->visit_report ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        if (is_array($report['reached_location'] ?? null)) {
            // Reached happens once. A second press, from an old tab or a slow phone, must not wipe the first place and its reason.
            return $report['reached_location'];
        }
        $reached = $this->buildLocationPayload($data, $actor->id, 'reach', $actor->name);
        if ($reached === null) {
            throw ValidationException::withMessages([
                'gps_lat' => 'Reached Site mark karne ke liye Location ON karna zaroori hai.',
            ]);
        }
        // The address may be wrong, so a far GPS is never refused: the visitor says why and the reviewer sees it.
        $distance = self::distanceFromSite($task, $reached);
        if ($distance !== null) {
            $reached['site_distance_m'] = $distance;
            $reached['far_from_site'] = self::isFarFromSite($distance, $reached['accuracy_m']);
        }
        $reached['rough_gps'] = (int) $reached['accuracy_m'] > self::ROUGH_GPS_METERS;
        if (($reached['far_from_site'] ?? false) || $reached['rough_gps']) {
            $reason = trim((string) ($data['reach_reason'] ?? ''));
            if ($reason === '') {
                throw ValidationException::withMessages([
                    'reach_reason' => ($reached['far_from_site'] ?? false)
                        ? 'Your GPS is about '.self::distanceLabel($distance).' from the site address. Write why, then mark Reached Site again.'
                        : 'Your phone only knows its place to within '.self::distanceLabel((int) $reached['accuracy_m']).'. Turn on precise location and try again in the open, or write why, then mark Reached Site again.',
                ]);
            }
            $reached['far_reason'] = mb_substr($reason, 0, 500);
        }
        $report['reached_location'] = $reached;
        DB::table('lead_tasks')->where('tenant_id', $this->context->id())->where('id', $task->id)->update([
            'visit_report' => json_encode($report, JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]);
        app(VisitTrail::class)->step($task, (int) $member->id, $reached, 'reach');
        $this->leads->activity($lead, $actor->id, 'visit.reached', details: [
            'task' => $task->public_id,
            'gps_lat' => $reached['lat'],
            'gps_lng' => $reached['lng'],
            'gps_accuracy_m' => $reached['accuracy_m'],
        ] + ($distance === null ? [] : ['site_distance_m' => $distance, 'far_from_site' => $reached['far_from_site']])
            + ($reached['rough_gps'] ? ['rough_gps' => true] : []));

        return $reached;
    }

    public function start(object $lead, object $task, int $actor, array $data = []): void
    {
        $member = $this->fieldMember($task, $actor);

        if ($task->state !== 'open') {
            throw ValidationException::withMessages(['visit' => 'Only an open visit can be started.']);
        }
        if ($task->visit_started_at !== null) {
            return;
        }
        if ($lead->archived_at !== null) {
            throw ValidationException::withMessages(['visit' => 'This lead is archived. Restore it before starting the visit.']);
        }
        $report = json_decode($task->visit_report ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        if (($report['confirmation']['status'] ?? null) !== 'confirmed') {
            throw ValidationException::withMessages(['visit' => 'Confirm the visit with the client by call or WhatsApp before starting.']);
        }
        $checkin = $this->buildLocationPayload($data, $actor, 'start');
        if ($checkin === null) {
            throw ValidationException::withMessages([
                'gps_lat' => 'Location ON karna zaroori hai. Bina live GPS coordinates ke Site Visit start nahi ho sakta.',
            ]);
        }
        $report = array_replace($report, ['questions' => [], 'answers' => [], 'remarks' => null]);
        $report['checkin_location'] = $checkin;
        $updates = ['visit_started_at' => now(), 'visit_report' => json_encode($report, JSON_THROW_ON_ERROR), 'updated_at' => now()];
        $takenOver = (int) ($task->assignee_id ?? 0) !== (int) $member->id;
        if ($takenOver) {
            // The Owner stepped in, so the visit is theirs from here on.
            $updates['assignee_id'] = $member->id;
            $updates['on_behalf_of_id'] = (int) ($task->on_behalf_of_id ?? 0) === (int) $member->id ? null : $task->on_behalf_of_id;
            if (($task->reassign_request_state ?? null) === 'pending') {
                $updates['reassign_request_state'] = 'approved';
            }
        }
        DB::table('lead_tasks')->where('tenant_id', $this->context->id())->where('id', $task->id)->update($updates);
        app(VisitTrail::class)->step($task, (int) $member->id, $checkin, 'start');
        $details = [
            'task' => $task->public_id,
            'started_at' => now()->toIso8601String(),
            'gps_lat' => $checkin['lat'],
            'gps_lng' => $checkin['lng'],
        ] + ($takenOver ? ['taken_over' => true] : []);
        if ($checkin['accuracy_m'] !== null) {
            $details['gps_accuracy_m'] = $checkin['accuracy_m'];
        }
        $this->leads->activity($lead, $actor, 'visit.started', details: $details);
    }

    /** @return array{lat:float,lng:float,accuracy_m:int|null,captured_at:string,captured_by:string,captured_by_id:int,source:string} */
    public function recordCheckin(object $lead, object $task, array $data, User $actor): array
    {
        $member = $this->fieldMember($task, $actor->id);

        if ($task->state !== 'open' || $task->visit_submitted_at !== null) {
            throw ValidationException::withMessages(['visit' => 'GPS check-in can only be captured on an open visit.']);
        }
        $checkin = $this->buildLocationPayload($data, $actor->id, 'manual', $actor->name);
        if ($checkin === null) {
            throw ValidationException::withMessages(['gps_lat' => 'Valid GPS coordinates are required.']);
        }
        $report = json_decode($task->visit_report ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $report['checkin_location'] = $checkin;
        DB::table('lead_tasks')->where('tenant_id', $this->context->id())->where('id', $task->id)->update([
            'visit_report' => json_encode($report, JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]);
        if ($task->visit_started_at !== null) {
            app(VisitTrail::class)->step($task, (int) $member->id, $checkin, 'checkin');
        }
        $this->leads->activity($lead, $actor->id, 'visit.checkin', details: [
            'task' => $task->public_id,
            'gps_lat' => $checkin['lat'],
            'gps_lng' => $checkin['lng'],
            'gps_accuracy_m' => $checkin['accuracy_m'],
        ]);

        return $checkin;
    }

    public function submit(object $lead, object $task, array $data, int $actor): void
    {
        if ($task->visit_submitted_at !== null) {
            return;
        }
        $member = $this->fieldMember($task, $actor);
        if ($task->state !== 'open' || $task->visit_started_at === null) {
            throw ValidationException::withMessages(['visit' => 'Start the visit before Final Submit.']);
        }
        $report = json_decode($task->visit_report ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        if (! isset($report['reached_location'])) {
            throw ValidationException::withMessages(['visit' => 'Mark Reached Site before Final Submit.']);
        }
        $answers = array_key_exists('answers', $data) ? ($data['answers'] ?? []) : ($report['answers'] ?? []);
        $allowed = array_map('strval', array_keys($report['questions'] ?? []));
        if (array_diff(array_map('strval', array_keys($answers)), $allowed) !== []) {
            throw ValidationException::withMessages(['answers' => 'Use the questions provided for this visit.']);
        }
        $report['answers'] = $answers;
        $report['remarks'] = array_key_exists('remarks', $data) ? $data['remarks'] : ($report['remarks'] ?? null);
        $checkout = $this->buildLocationPayload($data, $actor, 'submit');
        if ($checkout === null) {
            throw ValidationException::withMessages([
                'gps_lat' => 'Final Submit ke liye Location ON karna zaroori hai. Bina live GPS coordinates ke Site Visit submit nahi ho sakta.',
            ]);
        }
        $report['checkout_location'] = $checkout;
        $decision = $this->boqAnswer($data, $actor);
        if ($decision['answer'] === 'later') {
            $decision['follow_up_for'] = $this->scheduleBoqFollowUp($lead, $task, $decision, $report['remarks'], $actor);
        }
        $report['boq_decision'] = $decision;
        $seconds = max(0, (int) CarbonImmutable::parse($task->visit_started_at, 'UTC')->diffInSeconds(now('UTC')));
        $status = app(SiteVisitStatuses::class)->resolve($data['state'] ?? 'complete');
        if ($status === null || $status['state'] !== 'complete') {
            throw ValidationException::withMessages(['state' => 'Choose a completed visit status.']);
        }
        DB::table('lead_tasks')->where('tenant_id', $this->context->id())->where('id', $task->id)->update([
            'visit_submitted_at' => now(), 'visit_duration_seconds' => $seconds,
            'visit_report' => json_encode($report, JSON_THROW_ON_ERROR), 'visit_review_state' => 'pending',
            'visit_status_id' => $status['visit_status_id'], 'updated_at' => now(),
        ]);
        app(LeadWork::class)->finish($lead->public_id, $task->public_id, 'complete', $actor);
        app(VisitTrail::class)->step($task, (int) $member->id, $checkout, 'submit');
        $details = [
            'task' => $task->public_id,
            'duration_seconds' => $seconds,
            'submitted_at' => now()->toIso8601String(),
            'gps_lat' => $checkout['lat'],
            'gps_lng' => $checkout['lng'],
            'boq_answer' => $decision['answer'],
        ];
        $this->leads->activity($lead, $actor, 'visit.submitted', details: $details);
    }

    /** The visitor's recorded answer on a visit, or null when the visit has none (not submitted, or an older visit). */
    public static function boqDecision(?object $visit): ?array
    {
        $report = $visit === null ? null : json_decode((string) ($visit->visit_report ?? ''), true);
        $decision = is_array($report) ? ($report['boq_decision'] ?? null) : null;

        return is_array($decision) && isset(self::BOQ_ANSWERS[$decision['answer'] ?? '']) ? $decision : null;
    }

    /**
     * Final Submit needs the client's answer about the BOQ: yes, later (with the date they will tell), or no (with why).
     *
     * @return array{answer:string,follow_up_at:string|null,reason:string|null,recorded_at:string,recorded_by:string,recorded_by_id:int}
     */
    private function boqAnswer(array $data, int $actor): array
    {
        $answer = (string) ($data['boq_answer'] ?? '');
        if (! isset(self::BOQ_ANSWERS[$answer])) {
            throw ValidationException::withMessages(['boq_answer' => 'Ask the client whether they want the BOQ and choose their answer before Final Submit.']);
        }
        $followUpAt = null;
        if ($answer === 'later') {
            $chosen = trim((string) ($data['boq_follow_up_at'] ?? ''));
            if ($chosen === '') {
                throw ValidationException::withMessages(['boq_follow_up_at' => 'Choose the date and time the client will give their answer.']);
            }
            $followUp = CarbonImmutable::parse($chosen, 'Asia/Kolkata')->utc();
            if (! $followUp->isFuture()) {
                throw ValidationException::withMessages(['boq_follow_up_at' => 'Choose a date and time that is still to come.']);
            }
            $followUpAt = $followUp->toIso8601String();
        }
        $reason = $answer === 'no' ? (trim((string) ($data['boq_reason'] ?? '')) ?: null) : null;
        if ($answer === 'no' && $reason === null) {
            throw ValidationException::withMessages(['boq_reason' => 'Write why the client does not want the BOQ.']);
        }

        return [
            'answer' => $answer,
            'follow_up_at' => $followUpAt,
            'reason' => $reason,
            'recorded_at' => now('UTC')->toIso8601String(),
            'recorded_by' => (string) (DB::table('users')->where('id', $actor)->value('name') ?? 'Team member'),
            'recorded_by_id' => $actor,
        ];
    }

    /**
     * "Will tell later" becomes a follow-up for whoever handles the lead, or for the Owner when nobody
     * does, carrying the visit remark. Returns who got it; null when the lead takes no new work.
     */
    private function scheduleBoqFollowUp(object $lead, object $task, array $decision, ?string $remarks, int $actor): ?string
    {
        $work = app(LeadWork::class);
        $handler = $lead->assignee_id === null ? null : $work->members()->where('member.id', $lead->assignee_id)->first();
        $handler ??= $work->members()->where('member.role', 'owner')->orderBy('member.id')->first();
        if ($handler === null) {
            return null;
        }
        try {
            $work->schedule($lead->public_id, [
                'kind' => 'follow_up', 'task_type' => 'lead_follow_up', 'title' => 'BOQ decision · after site visit',
                'starts_at' => CarbonImmutable::parse($decision['follow_up_at'])->utc()->toDateTimeString(),
                'assignee' => $handler->public_id,
                'notes' => "On the site visit the client said they will decide on the BOQ later.\nVisit remark: ".(trim((string) $remarks) ?: 'none'),
                'request_key' => 'visit-boq-follow-up:'.$task->public_id,
            ], $actor);
        } catch (PlanConflict) {
            // An archived or closed lead takes no new work; the answer itself stays on the visit report.
            return null;
        }

        return (string) $handler->name;
    }

    /** @return array{lat:float,lng:float,accuracy_m:int|null,captured_at:string,captured_by:string,captured_by_id:int,source:string}|null */
    private function buildLocationPayload(array $data, int $actor, string $source, ?string $actorName = null): ?array
    {
        if (! isset($data['gps_lat'], $data['gps_lng']) || ! is_numeric($data['gps_lat']) || ! is_numeric($data['gps_lng'])) {
            return null;
        }
        $lat = round((float) $data['gps_lat'], 7);
        $lng = round((float) $data['gps_lng'], 7);
        // 0, 0 is a point in the sea that a phone or a script gives when it knows nothing.
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || (abs($lat) < 0.01 && abs($lng) < 0.01)) {
            return null;
        }
        $accuracy = isset($data['gps_accuracy']) && is_numeric($data['gps_accuracy'])
            ? max(0, (int) round((float) $data['gps_accuracy']))
            : null;
        $name = $actorName ?: (string) (DB::table('users')->where('id', $actor)->value('name') ?? 'Team member');

        return [
            'lat' => $lat,
            'lng' => $lng,
            'accuracy_m' => $accuracy,
            'captured_at' => now('UTC')->toIso8601String(),
            'captured_by' => $name,
            'captured_by_id' => $actor,
            'source' => $source,
        ];
    }

    /** How far a GPS point is from the visit's site pin, in metres. Null when the visit has no pin to compare with. */
    public static function distanceFromSite(object $task, array $point): ?int
    {
        $lat = $task->location_lat ?? null;
        $lng = $task->location_lng ?? null;
        if (! is_numeric($lat) || ! is_numeric($lng) || ! is_numeric($point['lat'] ?? null) || ! is_numeric($point['lng'] ?? null)) {
            return null;
        }

        return self::distanceMeters((float) $point['lat'], (float) $point['lng'], (float) $lat, (float) $lng);
    }

    /** Far means beyond the limit even after the phone's own GPS error is taken off. */
    public static function isFarFromSite(int $distance, ?int $accuracy): bool
    {
        return $distance > self::FAR_FROM_SITE_METERS + min(max(0, (int) $accuracy), self::GPS_ERROR_ALLOWANCE_METERS);
    }

    public static function distanceLabel(int $meters): string
    {
        return $meters >= 1000 ? number_format($meters / 1000, 1).' km' : $meters.' m';
    }

    /**
     * What the Reached GPS says against the site pin, for the reviewer: the distance, whether it is
     * far, whether the phone only guessed its place, and the visitor's reason. The distance is null when the
     * visit has no pin to compare with. Null when the visit is not reached.
     *
     * @return array{distance_m:?int,label:?string,far:bool,rough:?string,reason:?string}|null
     */
    public static function reachCheck(?object $task): ?array
    {
        $report = $task === null ? [] : (json_decode($task->visit_report ?? '{}', true) ?: []);
        $reached = is_array($report['reached_location'] ?? null) ? $report['reached_location'] : [];
        if ($reached === []) {
            return null;
        }
        $distance = isset($reached['site_distance_m']) ? (int) $reached['site_distance_m'] : self::distanceFromSite($task, $reached);
        $accuracy = isset($reached['accuracy_m']) ? (int) $reached['accuracy_m'] : null;

        return [
            'distance_m' => $distance,
            'label' => $distance === null ? null : self::distanceLabel($distance),
            'far' => $distance !== null && (bool) ($reached['far_from_site'] ?? self::isFarFromSite($distance, $accuracy)),
            'rough' => ($reached['rough_gps'] ?? false) ? ($accuracy === null ? 'a rough area' : self::distanceLabel($accuracy)) : null,
            'reason' => isset($reached['far_reason']) ? (string) $reached['far_reason'] : null,
        ];
    }

    public static function distanceMeters(float $lat1, float $lng1, float $lat2, float $lng2): int
    {
        $earthRadius = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return (int) round($earthRadius * 2 * atan2(sqrt($a), sqrt(max(0.0, 1 - $a))));
    }
}
