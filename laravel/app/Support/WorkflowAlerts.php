<?php

namespace App\Support;

use App\Domain\Crm\SiteVisitWorkflow;
use App\Domain\Identity\Permission;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Bell events of the road from a new lead to the BOQ hand-over. Each event goes to the people it
 * concerns and to nobody else:
 *
 *  - whoever handles the lead: the lead was given to them, its visit was assigned, submitted, reviewed or cancelled;
 *  - the visitor of a visit: it was assigned to them, its time changed, its review came back, it was cancelled;
 *  - the visit desk (Site Visitor Lead; the Owner while the studio has nobody else for it): a visit waits for a
 *    visitor, a visit waits for review, a visitor asked to hand a visit over or moved it, a visit was cancelled;
 *  - whoever handles the lead, or gives leads out while it has no owner: the same person sent an enquiry again;
 *  - whoever gives out leads (Owner, Manager): a lead has no owner;
 *  - the BOQ desk, the BOQ Maker and the lead's handler: everything from the BOQ request to the project (see BoqFlowAlerts).
 *
 * Nobody is told about a step they took themselves. Everything is read from what the workflow already
 * records, so an event disappears by itself once it no longer applies (a visit that got its visitor is no
 * longer "waiting for a visitor").
 */
final class WorkflowAlerts
{
    public const EVENT_DAYS = 7;

    /** How many steps the bell lists. */
    public const LIMIT = 12;

    /** An event rings only this long after it happened, so an old one never rings late. */
    private const ALERT_MINUTES = 120;

    private const VISIT_EVENTS = [
        'task.scheduled', 'task.rescheduled', 'task.cancelled', 'task.reassign_requested', 'task.reassign_approved',
        'visit.submitted', 'visit.reviewed',
    ];

    public function __construct(private SiteVisitWorkflow $visits) {}

    /**
     * @param  object  $membership  the signed-in member (membership_id, membership_public_id, tenant_id, role, custom role fields)
     * @return list<array<string, mixed>> newest first
     */
    public function for(object $membership, int $userId, int $limit = self::LIMIT): array
    {
        $viewer = $this->viewer($membership, $userId);
        $items = [
            ...$this->visitEvents($viewer),
            ...($viewer->handlesLeads ? $this->leadsReceived($viewer) : []),
            ...($viewer->handlesLeads ? $this->repeatEnquiries($viewer) : []),
            ...($viewer->givesOutLeads ? $this->leadsWithoutOwner($viewer) : []),
            ...app(BoqFlowAlerts::class)->for($membership, $userId, $viewer->assignsVisits || $viewer->reviewsVisits),
        ];
        usort($items, static fn (array $a, array $b): int => [$b['at'], $b['key']] <=> [$a['at'], $a['key']]);

        return array_map(static function (array $item): array {
            unset($item['at']);

            return $item;
        }, array_slice($items, 0, $limit));
    }

    /** Open leads that nobody handles: the running total behind the "no owner" events. */
    public static function leadsWithoutOwnerQuery(int $tenantId): Builder
    {
        return DB::table('leads as lead')
            ->join('lead_statuses as status', fn ($join) => $join->on('status.id', '=', 'lead.status_id')->on('status.tenant_id', '=', 'lead.tenant_id'))
            ->where('lead.tenant_id', $tenantId)->whereNull('lead.assignee_id')->whereNull('lead.archived_at')
            ->where('status.stage', '<>', 'closed');
    }

    /** Whether leads without an owner are this member's business: they see every lead and may give leads out. */
    public static function givesOutLeads(object $membership): bool
    {
        return Permission::ViewAllLeads->allowedForMembership($membership) && Permission::EditLeads->allowedForMembership($membership);
    }

    private function viewer(object $membership, int $userId): object
    {
        $assigns = $this->visits->canAssign($membership);
        $reviews = $this->visits->canReview($membership);
        // The Owner may do everything, but the daily visit desk rings for the Owner only while nobody else runs it.
        $atDesk = ($assigns || $reviews) && ($membership->role !== 'owner' || ! $this->visits->hasVisitDesk());

        return (object) [
            'tenant' => (int) $membership->tenant_id,
            'member' => (int) ($membership->membership_id ?? 0),
            'memberRef' => (string) ($membership->membership_public_id ?? ''),
            'user' => $userId,
            'handlesLeads' => Permission::EditLeads->allowedForMembership($membership),
            'givesOutLeads' => self::givesOutLeads($membership),
            'opensVisits' => $this->visits->canAccessSiteVisits($membership),
            'assignsVisits' => $atDesk && $assigns,
            'reviewsVisits' => $atDesk && $reviews,
            'membership' => $membership,
        ];
    }

    /** Steps on site visits, each turned into the line this member needs to read, if any. */
    private function visitEvents(object $viewer): array
    {
        $atDesk = $viewer->assignsVisits || $viewer->reviewsVisits;
        $events = DB::table('lead_activity as event')
            ->join('leads as lead', fn ($join) => $join->on('lead.id', '=', 'event.lead_id')->on('lead.tenant_id', '=', 'event.tenant_id'))
            ->leftJoin('users as actor', 'actor.id', '=', 'event.user_id')
            ->where('event.tenant_id', $viewer->tenant)->whereIn('event.kind', self::VISIT_EVENTS)
            ->where('event.created_at', '>', now()->subDays(self::EVENT_DAYS))
            ->where(fn (Builder $others) => $others->whereNull('event.user_id')->orWhere('event.user_id', '<>', $viewer->user))
            ->whereNull('lead.archived_at')
            // Away from the visit desk a member only hears about their own leads and their own visits.
            ->when(! $atDesk, fn (Builder $rows) => $rows->where(fn (Builder $own) => $own->where('lead.assignee_id', $viewer->member)
                ->orWhereExists(fn (Builder $visit) => $visit->from('lead_tasks as own_visit')->whereColumn('own_visit.lead_id', 'event.lead_id')
                    ->where('own_visit.tenant_id', $viewer->tenant)->where('own_visit.kind', 'site_visit')->where('own_visit.assignee_id', $viewer->member))))
            ->orderByDesc('event.id')->limit(80)
            ->get(['event.id', 'event.kind', 'event.details', 'event.created_at', 'actor.name as actor_name',
                'lead.public_id as lead_id', 'lead.url_reference as lead_url_reference', 'lead.name as lead_name', 'lead.assignee_id as handler_id'])
            ->each(function (object $event): void {
                $event->details = json_decode((string) $event->details, true) ?: [];
            });
        $visits = $this->visitsOf($viewer->tenant, $events->pluck('details.task')->filter()->unique()->values()->all());

        $items = [];
        foreach ($events as $event) {
            $visit = $visits->get((string) ($event->details['task'] ?? ''));
            $line = $visit === null ? null : $this->visitLine($event, $visit, $viewer);
            // A visit moved three times is one line, the latest; the events come newest first.
            if ($line !== null && ! isset($items[$line['type'].':'.$visit->public_id])) {
                $items[$line['type'].':'.$visit->public_id] = $this->item($event, $visit, $viewer, $line);
            }
        }

        return array_values($items);
    }

    /** @param  list<string>  $ids */
    private function visitsOf(int $tenantId, array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }

        return DB::table('lead_tasks as visit')
            ->leftJoin('memberships as member', fn ($join) => $join->on('member.id', '=', 'visit.assignee_id')->on('member.tenant_id', '=', 'visit.tenant_id'))
            ->leftJoin('users as visitor', 'visitor.id', '=', 'member.user_id')
            ->where('visit.tenant_id', $tenantId)->where('visit.kind', 'site_visit')->whereIn('visit.public_id', $ids)
            ->get(['visit.id', 'visit.public_id', 'visit.assignee_id', 'visit.state', 'visit.starts_at', 'visit.location', 'visit.visit_report',
                'visit.visit_review_state', 'visit.visit_review_remarks', 'visit.reassign_request_state', 'visit.reassign_request_reason',
                'member.public_id as assignee_ref', 'visitor.name as visitor_name'])
            ->keyBy('public_id');
    }

    /**
     * What one recorded step means to this member, or null when it is none of their business (any more).
     *
     * @return array{type: string, tag: string, title: string, meta: string}|null
     */
    private function visitLine(object $event, object $visit, object $viewer): ?array
    {
        $details = $event->details;
        if (($details['kind'] ?? 'site_visit') !== 'site_visit') {
            return null;
        }
        $lead = (string) $event->lead_name;
        $open = $visit->state === 'open';
        $isVisitor = (int) $visit->assignee_id === $viewer->member;
        $isHandler = (int) $event->handler_id === $viewer->member;
        $visitor = $visit->visitor_name ?: 'a visitor';
        $when = DisplayTime::format($visit->starts_at, 'd M, g:i a', true);
        $place = trim((string) $visit->location);
        $whenAndWhere = $place !== '' ? $when.' · '.$place : $when;

        switch ($event->kind) {
            case 'task.scheduled':
            case 'task.reassign_approved':
            case 'task.rescheduled':
                if (! $open) {
                    return null;
                }
                $changed = $event->kind === 'task.rescheduled' ? $this->changes($details) : ['assignee'];
                $given = in_array('assignee', $changed, true) && ! empty($details['assignee']) && $details['assignee'] === $visit->assignee_ref;
                if ($given && $isVisitor) {
                    return ['type' => 'assigned', 'tag' => 'Site visit assigned', 'title' => 'Site visit assigned to you: '.$lead, 'meta' => $whenAndWhere];
                }
                if (in_array('time', $changed, true) && $isVisitor) {
                    $was = empty($details['previous_starts_at']) ? '' : ' (was '.DisplayTime::format($details['previous_starts_at'], 'd M, g:i a').')';

                    return ['type' => 'moved', 'tag' => 'Visit time changed', 'title' => 'Site visit time changed: '.$lead, 'meta' => 'Now '.$when.$was];
                }
                if ($given && $isHandler) {
                    return ['type' => 'assigned', 'tag' => 'Site visit assigned', 'title' => 'Site visit assigned to '.$visitor.': '.$lead, 'meta' => $whenAndWhere];
                }
                if ($event->kind === 'task.scheduled' && $viewer->assignsVisits && $visit->assignee_id === null) {
                    return ['type' => 'new', 'tag' => 'New site visit', 'title' => 'New site visit to assign: '.$lead, 'meta' => $whenAndWhere];
                }
                // The visitor agreed another time with the client while confirming the visit.
                if ($event->kind === 'task.rescheduled' && isset($details['method']) && $viewer->assignsVisits) {
                    $why = trim((string) ($details['reschedule_reason'] ?? ''));

                    return ['type' => 'moved', 'tag' => 'Visit moved', 'title' => ($event->actor_name ?: 'The visitor').' moved the site visit: '.$lead, 'meta' => 'Now '.$when.($why !== '' ? ' · '.$why : '')];
                }

                return null;

            case 'task.reassign_requested':
                if (! $open || $visit->reassign_request_state !== 'pending' || ! $viewer->assignsVisits) {
                    return null;
                }
                $why = trim((string) ($details['reason'] ?? $visit->reassign_request_reason ?? ''));

                return ['type' => 'handover', 'tag' => 'Visit change asked', 'title' => ($event->actor_name ?: 'The visitor').' asked to hand over the site visit: '.$lead, 'meta' => $why !== '' ? $why : $whenAndWhere];

            case 'task.cancelled':
                if ($visit->state !== 'cancelled' || ! ($isVisitor || $isHandler || $viewer->assignsVisits || $viewer->reviewsVisits)) {
                    return null;
                }
                $report = json_decode((string) $visit->visit_report, true) ?: [];
                $why = trim((string) ($report['confirmation']['reason'] ?? ''));

                return ['type' => 'cancelled', 'tag' => 'Site visit cancelled', 'title' => 'Site visit cancelled: '.$lead, 'meta' => $why !== '' ? $why : 'Was planned for '.$when];

            case 'visit.submitted':
                $toReview = $visit->visit_review_state === 'pending' && $viewer->reviewsVisits && $this->visits->canReviewVisit($viewer->membership, $visit);
                if (! $toReview && ! $isHandler) {
                    return null;
                }
                $answer = $this->boqAnswer($visit);
                $reach = SiteVisitWorkflow::reachCheck($visit);
                $far = match (true) {
                    $reach === null => '',
                    $reach['far'] => ' · Reached '.$reach['label'].' from the site',
                    $reach['rough'] !== null => ' · Reached GPS was only rough',
                    default => '',
                };

                return $toReview
                    ? ['type' => 'submitted', 'tag' => 'Visit to review', 'title' => 'Site visit submitted, review it: '.$lead, 'meta' => trim('By '.$visitor.$far.($isHandler && $answer !== '' ? ' · '.$answer : ''))]
                    // Whoever handles the lead reads what the client said once the visit is approved, as on the lead page.
                    : ['type' => 'submitted', 'tag' => 'Site visit submitted', 'title' => 'Site visit submitted: '.$lead, 'meta' => trim('By '.$visitor.($visit->visit_review_state === 'approved' && $answer !== '' ? ' · '.$answer : ''))];

            case 'visit.reviewed':
                if (! $isVisitor && ! $isHandler) {
                    return null;
                }
                $approved = ($details['decision'] ?? '') === 'approved';
                $remarks = trim((string) ($details['remarks'] ?? ''));
                if ($isVisitor) {
                    return ['type' => 'reviewed', 'tag' => 'Visit review', 'title' => ($approved ? 'Your site visit was approved: ' : 'Follow-up visit asked: ').$lead,
                        'meta' => $remarks !== '' ? $remarks : ($approved ? 'Reviewed by '.($event->actor_name ?: 'the reviewer') : 'The reviewer asked for a follow-up visit')];
                }

                return ['type' => 'reviewed', 'tag' => 'Visit review', 'title' => ($approved ? 'Site visit approved: ' : 'Follow-up visit asked: ').$lead,
                    'meta' => $approved ? 'You can turn BOQ on once the client says yes' : ($remarks !== '' ? $remarks : 'The reviewer asked for a follow-up visit')];
        }

        return null;
    }

    /**
     * What a reschedule changed. Older entries did not say, so for them only a different time counts.
     *
     * @return list<string>
     */
    private function changes(array $details): array
    {
        if (is_array($details['changed'] ?? null)) {
            return array_values($details['changed']);
        }
        $before = $details['previous_starts_at'] ?? null;
        $after = $details['starts_at'] ?? null;

        return $before !== null && $after !== null && ! CarbonImmutable::parse($before, 'UTC')->equalTo(CarbonImmutable::parse($after, 'UTC')) ? ['time'] : [];
    }

    /** The client's answer about the BOQ, as the lead's handler should read it. */
    private function boqAnswer(object $visit): string
    {
        $decision = SiteVisitWorkflow::boqDecision($visit);
        if ($decision === null) {
            return '';
        }
        $extra = match ($decision['answer']) {
            'later' => empty($decision['follow_up_at']) ? '' : ' · answer expected '.DisplayTime::format($decision['follow_up_at'], 'd M, g:i a'),
            'no' => empty($decision['reason']) ? '' : ' · '.Str::limit((string) $decision['reason'], 60),
            default => '',
        };

        return 'Client on the BOQ: '.SiteVisitWorkflow::BOQ_ANSWERS[$decision['answer']].$extra;
    }

    /** @param  array{type: string, tag: string, title: string, meta: string}  $line */
    private function item(object $event, object $visit, object $viewer, array $line): array
    {
        $leadRef = FriendlyUrl::ref($event->lead_url_reference ?? null, (string) $event->lead_id, (string) $event->lead_name);

        return [
            'key' => 'flow:'.$event->id,
            'alert' => $this->fresh($event->created_at),
            'icon' => 'pin',
            'tag' => $line['tag'],
            'title' => $line['title'],
            'meta' => $line['meta'],
            'time' => DisplayTime::format($event->created_at, 'd M, g:i a'),
            'at' => (string) $event->created_at,
            // Site visit people open the visit itself; whoever handles the lead reads the report on the lead page.
            'href' => $viewer->opensVisits
                ? route('workspace.site-visits.show', ['lead' => $event->lead_id, 'task' => $visit->public_id])
                : route('workspace.leads.site-visit', ['lead' => $leadRef, 'visit' => $visit->public_id]),
        ];
    }

    /** Leads that were given to this member by somebody else, or by auto-distribution. */
    private function leadsReceived(object $viewer): array
    {
        $since = now()->subDays(self::EVENT_DAYS);
        // The newest of these entries tells who put the lead where it is now.
        $latest = DB::table('lead_activity')->where('tenant_id', $viewer->tenant)
            ->whereIn('kind', ['lead.created', 'lead.assigned', 'lead.auto_assigned'])->where('created_at', '>', $since)
            ->groupBy('lead_id')->selectRaw('MAX(id) AS id');

        return DB::table('lead_activity as event')->joinSub($latest, 'latest', 'latest.id', '=', 'event.id')
            ->join('leads as lead', fn ($join) => $join->on('lead.id', '=', 'event.lead_id')->on('lead.tenant_id', '=', 'event.tenant_id'))
            ->leftJoin('users as actor', 'actor.id', '=', 'event.user_id')
            ->where('event.tenant_id', $viewer->tenant)->where('lead.assignee_id', $viewer->member)->whereNull('lead.archived_at')
            ->where(fn (Builder $others) => $others->whereNull('event.user_id')->orWhere('event.user_id', '<>', $viewer->user))
            ->orderByDesc('event.id')->limit(5)
            ->get(['event.id', 'event.kind', 'event.created_at', 'actor.name as actor_name', 'lead.public_id as lead_id', 'lead.url_reference as lead_url_reference', 'lead.name as lead_name', 'lead.phone'])
            ->map(fn (object $event): array => [
                'key' => 'flow:'.$event->id,
                'alert' => $this->fresh($event->created_at),
                'icon' => 'user',
                'tag' => 'New lead',
                'title' => 'New lead assigned to you: '.$event->lead_name,
                'meta' => $event->kind === 'lead.auto_assigned' || $event->actor_name === null ? 'Assigned automatically' : 'Assigned by '.$event->actor_name,
                'time' => DisplayTime::format($event->created_at, 'd M, g:i a'),
                'at' => (string) $event->created_at,
                'href' => route('workspace.leads.show', FriendlyUrl::ref($event->lead_url_reference ?? null, (string) $event->lead_id, (string) $event->lead_name)),
            ])->all();
    }

    /** Leads that sent an enquiry again: for their handler, or for the people who give leads out while they have none. */
    private function repeatEnquiries(object $viewer): array
    {
        $latest = DB::table('lead_activity')->where('tenant_id', $viewer->tenant)
            ->where('kind', 'lead.resubmitted')->where('created_at', '>', now()->subDays(self::EVENT_DAYS))
            ->groupBy('lead_id')->selectRaw('MAX(id) AS id');

        return DB::table('lead_activity as event')->joinSub($latest, 'latest', 'latest.id', '=', 'event.id')
            ->join('leads as lead', fn ($join) => $join->on('lead.id', '=', 'event.lead_id')->on('lead.tenant_id', '=', 'event.tenant_id'))
            ->leftJoin('users as actor', 'actor.id', '=', 'event.user_id')
            ->where('event.tenant_id', $viewer->tenant)->whereNull('lead.archived_at')
            ->where(fn (Builder $mine) => $mine->where('lead.assignee_id', $viewer->member)
                ->when($viewer->givesOutLeads, fn (Builder $all) => $all->orWhereNull('lead.assignee_id')))
            ->where(fn (Builder $others) => $others->whereNull('event.user_id')->orWhere('event.user_id', '<>', $viewer->user))
            // Whoever got the lead after it asked again hears about a new lead instead.
            ->whereNotExists(fn (Builder $given) => $given->selectRaw('1')->from('lead_activity as given')->whereColumn('given.lead_id', 'event.lead_id')
                ->where('given.tenant_id', $viewer->tenant)->whereIn('given.kind', ['lead.assigned', 'lead.auto_assigned'])->whereColumn('given.id', '>', 'event.id'))
            ->orderByDesc('event.id')->limit(5)
            ->get(['event.id', 'event.created_at', 'event.body', 'event.details', 'actor.name as actor_name', 'lead.public_id as lead_id',
                'lead.url_reference as lead_url_reference', 'lead.name as lead_name', 'lead.assignee_id as handler_id'])
            ->map(function (object $event): array {
                $details = json_decode((string) $event->details, true) ?: [];
                $times = (int) ($details['submission_count'] ?? 2);
                $said = Str::limit(Str::squish((string) $event->body), 60);

                return [
                    'key' => 'flow:'.$event->id,
                    'alert' => $this->fresh($event->created_at),
                    'icon' => 'user',
                    'tag' => 'Repeat enquiry',
                    'title' => ($event->handler_id === null ? 'Enquiry again, lead has no owner: ' : 'Your lead sent an enquiry again: ').$event->lead_name,
                    'meta' => ($event->actor_name === null ? 'Enquiry '.$times : 'Added by '.$event->actor_name).($said !== '' ? ' · '.$said : ''),
                    'time' => DisplayTime::format($event->created_at, 'd M, g:i a'),
                    'at' => (string) $event->created_at,
                    'href' => route('workspace.leads.show', FriendlyUrl::ref($event->lead_url_reference ?? null, (string) $event->lead_id, (string) $event->lead_name)),
                ];
            })->all();
    }

    /** New leads that nobody handles, for the people who give leads out. */
    private function leadsWithoutOwner(object $viewer): array
    {
        // A lead that was filled in days ago is still news at the moment it comes in.
        $cameIn = fn (): Builder => DB::table('lead_activity as came')->whereColumn('came.lead_id', 'lead.id')
            ->where('came.tenant_id', $viewer->tenant)->where('came.kind', 'lead.created');
        $since = now()->subDays(self::EVENT_DAYS);

        return self::leadsWithoutOwnerQuery($viewer->tenant)
            ->where(fn (Builder $recent) => $recent->where('lead.created_at', '>', $since)
                ->orWhereExists($cameIn()->where('came.created_at', '>', $since)))
            // A lead this member has just typed in themselves is not news to them.
            ->whereNotExists(fn (Builder $own) => $own->from('lead_activity as made')->whereColumn('made.lead_id', 'lead.id')
                ->where('made.tenant_id', $viewer->tenant)->where('made.kind', 'lead.created')->where('made.user_id', $viewer->user))
            ->orderByDesc('lead.id')->limit(5)
            ->selectSub($cameIn()->selectRaw('MIN(came.created_at)'), 'came_at')
            ->addSelect(['lead.id', 'lead.public_id', 'lead.url_reference', 'lead.name', 'lead.source', 'lead.created_at', 'lead.distribution_queued_at'])->get()
            ->map(fn (object $lead): array => [
                'key' => 'no-owner:'.$lead->public_id,
                'alert' => $this->fresh($lead->came_at ?? $lead->created_at),
                'icon' => 'group',
                'tag' => 'Lead without owner',
                'title' => 'Lead has no owner: '.$lead->name,
                'meta' => $lead->distribution_queued_at !== null ? 'Waiting in the auto-distribution queue' : 'Assign it to a team member',
                'time' => DisplayTime::format($lead->created_at, 'd M, g:i a'),
                'at' => (string) $lead->created_at,
                'href' => route('workspace.leads.show', FriendlyUrl::ref($lead->url_reference ?? null, (string) $lead->public_id, (string) $lead->name)),
            ])->all();
    }

    private function fresh(\DateTimeInterface|string|null $happenedAt): bool
    {
        return $happenedAt !== null && CarbonImmutable::parse($happenedAt, 'UTC')->greaterThan(now()->subMinutes(self::ALERT_MINUTES));
    }
}
