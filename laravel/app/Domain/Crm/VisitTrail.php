<?php

namespace App\Domain\Crm;

use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Where a visitor is between Start and Final Submit. Their phone reports every five minutes while
 * the app is open; Start, Reached and Final Submit are kept on the same path. The people who assign
 * and review visits read it; nobody else does.
 */
final class VisitTrail
{
    /** How often the phone reports, in seconds. */
    public const INTERVAL_SECONDS = 300;

    /** The server keeps one reported point per this many seconds for a visit, however often a phone asks. */
    public const MIN_GAP_SECONDS = 240;

    /** A visit left open is not followed for longer than this after Start. */
    public const TRACK_HOURS = 12;

    /** After this long without a point the visitor is shown as "not seen". */
    public const STALE_SECONDS = 900;

    public const KEEP_DAYS = 30;

    public function __construct(private TenantContext $context, private SiteVisitWorkflow $visits) {}

    /** Start, Reached, Final Submit and a GPS check-in go on the path as they happen. */
    public function step(object $task, int $memberId, array $point, string $source): void
    {
        $this->store($task, $memberId, $point, $source);
        if ($source === 'start') {
            // One visit starting is the moment this studio's old paths are cleared, besides the daily clean-up.
            DB::table('site_visit_locations')->where('tenant_id', $this->context->id())
                ->where('recorded_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
        }
    }

    /**
     * A point reported by the phone of the visitor on this visit.
     *
     * @return array{active:bool,stored:bool,last_sent_at:?string,next_in:int}
     */
    public function report(object $task, object $membership, array $point): array
    {
        abort_unless($this->sharesLocation($membership, $task), 403, 'Only the visitor on this site visit shares their location.');
        if (! $this->isFollowed($task)) {
            return ['active' => false, 'stored' => false, 'last_sent_at' => null, 'next_in' => 0];
        }
        $last = $this->lastPoint((int) $task->id);
        $age = $last === null ? null : (int) CarbonImmutable::parse($last->recorded_at, 'UTC')->diffInSeconds(now('UTC'));
        if ($age !== null && $age < self::MIN_GAP_SECONDS) {
            return [
                'active' => true, 'stored' => false,
                'last_sent_at' => CarbonImmutable::parse($last->recorded_at, 'UTC')->toIso8601String(),
                'next_in' => self::INTERVAL_SECONDS - $age,
            ];
        }
        $this->store($task, (int) ($membership->membership_id ?? $membership->id), $point, 'track');

        return ['active' => true, 'stored' => true, 'last_sent_at' => now('UTC')->toIso8601String(), 'next_in' => self::INTERVAL_SECONDS];
    }

    /** The visitor on the visit is the only one whose phone reports; the Owner counts once they have taken the visit over. */
    public function sharesLocation(?object $membership, object $task): bool
    {
        $memberId = (int) ($membership->membership_id ?? $membership->id ?? 0);

        return $membership !== null && $memberId > 0 && (int) ($task->assignee_id ?? 0) === $memberId
            && $this->visits->canRunVisit($membership, $task);
    }

    /** Started, not yet submitted, still open, and started recently enough to be followed. */
    public function isFollowed(object $task): bool
    {
        return $task->state === 'open' && $task->visit_started_at !== null && $task->visit_submitted_at === null
            && CarbonImmutable::parse($task->visit_started_at, 'UTC')->greaterThanOrEqualTo(now('UTC')->subHours(self::TRACK_HOURS));
    }

    /** The path is for whoever assigns or reviews visits (Site Visitor Lead, Owner), and for the visitor's own visit. */
    public function canWatch(?object $membership, object $task): bool
    {
        return $this->watchesAll($membership) || $this->sharesLocation($membership, $task);
    }

    public function watchesAll(?object $membership): bool
    {
        return $membership !== null && ($this->visits->canAssign($membership) || $this->visits->canReview($membership));
    }

    /**
     * The whole path of one visit, oldest first, with where the visitor was last seen.
     *
     * @return array{in_progress:bool,stale_after:int,points:list<array<string,mixed>>,last_seen:?array<string,mixed>}
     */
    public function path(object $task): array
    {
        $points = DB::table('site_visit_locations')->where('tenant_id', $this->context->id())->where('task_id', $task->id)
            ->orderBy('id')->limit(600)->get(['lat', 'lng', 'accuracy_m', 'source', 'recorded_at'])
            ->map(fn (object $row): array => $this->present($row))->all();

        return [
            'in_progress' => $this->isFollowed($task),
            'stale_after' => self::STALE_SECONDS,
            'points' => $points,
            'last_seen' => $points === [] ? null : $points[array_key_last($points)],
        ];
    }

    /** The last point of a visit, or null when its phone never reported. */
    public function lastSeen(object $task): ?array
    {
        $last = $this->lastPoint((int) $task->id);

        return $last === null ? null : $this->present($last);
    }

    /**
     * Every visit that is on right now, newest start first, each with where its visitor was last seen.
     *
     * @return list<array<string,mixed>>
     */
    public function live(): array
    {
        $tenantId = $this->context->id();
        $visits = DB::table('lead_tasks as task')
            ->join('leads as lead', fn ($join) => $join->on('lead.id', '=', 'task.lead_id')->on('lead.tenant_id', '=', 'task.tenant_id'))
            ->leftJoin('memberships as member', fn ($join) => $join->on('member.id', '=', 'task.assignee_id')->on('member.tenant_id', '=', 'task.tenant_id'))
            ->leftJoin('users as visitor', 'visitor.id', '=', 'member.user_id')
            ->where('task.tenant_id', $tenantId)->where('task.kind', 'site_visit')->where('task.state', 'open')
            ->whereNotNull('task.visit_started_at')->whereNull('task.visit_submitted_at')->whereNull('lead.archived_at')
            ->where('task.visit_started_at', '>=', now('UTC')->subHours(self::TRACK_HOURS))
            ->orderByDesc('task.visit_started_at')->orderByDesc('task.id')->limit(100)
            ->get(['task.id', 'task.public_id', 'task.visit_started_at', 'task.visit_report', 'task.location',
                'lead.public_id as lead_public_id', 'lead.name as lead_name', 'visitor.name as visitor']);
        if ($visits->isEmpty()) {
            return [];
        }
        $lastIds = DB::table('site_visit_locations')->where('tenant_id', $tenantId)->whereIn('task_id', $visits->pluck('id'))
            ->groupBy('task_id')->selectRaw('MAX(id) as id')->pluck('id');
        $last = DB::table('site_visit_locations')->where('tenant_id', $tenantId)->whereIn('id', $lastIds)
            ->get(['task_id', 'lat', 'lng', 'accuracy_m', 'source', 'recorded_at'])->keyBy('task_id');

        return $visits->map(function (object $visit) use ($last): array {
            $report = json_decode($visit->visit_report ?? '{}', true) ?: [];
            $point = $last->get($visit->id);

            return [
                'task' => $visit->public_id,
                'visitor' => $visit->visitor ?: 'Visitor',
                'client' => $visit->lead_name,
                'location' => $visit->location,
                'started_at' => CarbonImmutable::parse($visit->visit_started_at, 'UTC')->toIso8601String(),
                'reached' => isset($report['reached_location']['lat']),
                'last_seen' => $point === null ? null : $this->present($point),
                'href' => route('workspace.site-visits.show', [$visit->lead_public_id, $visit->public_id, 'section' => 'report']),
            ];
        })->all();
    }

    /** The visit this member is on right now, for the "live location is on" line on every page. */
    public function ongoingFor(int $memberId): ?object
    {
        // Asked on every page: a member with no point of their own in the last hours is on no visit, and
        // that is known from this small table without reading leads or visits. Start is always a point.
        $recent = DB::table('site_visit_locations')->where('tenant_id', $this->context->id())->where('member_id', $memberId)
            ->where('recorded_at', '>=', now('UTC')->subHours(self::TRACK_HOURS))->orderByDesc('id')->limit(40)->pluck('task_id')->unique();
        if ($recent->isEmpty()) {
            return null;
        }
        $visit = DB::table('lead_tasks as task')
            ->join('leads as lead', fn ($join) => $join->on('lead.id', '=', 'task.lead_id')->on('lead.tenant_id', '=', 'task.tenant_id'))
            ->where('task.tenant_id', $this->context->id())->where('task.kind', 'site_visit')->where('task.state', 'open')
            ->whereIn('task.id', $recent->all())
            ->where('task.assignee_id', $memberId)->whereNotNull('task.visit_started_at')->whereNull('task.visit_submitted_at')
            ->where('task.visit_started_at', '>=', now('UTC')->subHours(self::TRACK_HOURS))
            ->orderByDesc('task.visit_started_at')->orderByDesc('task.id')
            ->first(['task.id', 'task.public_id', 'lead.public_id as lead_public_id', 'lead.name as lead_name']);
        if ($visit === null) {
            return null;
        }
        $last = $this->lastPoint((int) $visit->id);
        $visit->last_sent_at = $last === null ? null : CarbonImmutable::parse($last->recorded_at, 'UTC')->toIso8601String();

        return $visit;
    }

    /** Removes every point older than 30 days, in every studio, and the coordinates kept on the visits themselves. Run every hour. */
    public static function prune(): int
    {
        self::forgetVisitPoints();
        self::forgetTimelinePoints();
        $removed = 0;
        do {
            $batch = DB::table('site_visit_locations')->where('recorded_at', '<', now()->subDays(self::KEEP_DAYS))->limit(5000)->delete();
            $removed += $batch;
        } while ($batch === 5000);

        return $removed;
    }

    /**
     * Start, Reached and Final Submit of a visit: after 30 days the coordinates go. That the step was done, when, by
     * whom, how far from the site and the visitor's reason stay, for the visit report.
     */
    private static function forgetVisitPoints(): void
    {
        $steps = ['checkin_location', 'reached_location', 'checkout_location'];
        $cutoff = CarbonImmutable::now('UTC')->subDays(self::KEEP_DAYS);
        $kept = array_map(static fn (string $step): string => "'$.{$step}.lat'", $steps);
        DB::table('lead_tasks')->where('kind', 'site_visit')->where('created_at', '<', $cutoff)->whereNotNull('visit_report')
            ->whereRaw("JSON_CONTAINS_PATH(visit_report, 'one', ".implode(', ', $kept).')')
            ->select('id')->chunkById(200, static function ($visits) use ($steps, $cutoff): void {
                foreach ($visits as $visit) {
                    DB::transaction(static function () use ($visit, $steps, $cutoff): void {
                        $task = DB::table('lead_tasks')->where('id', $visit->id)->lockForUpdate()->first(['id', 'visit_report', 'location_lat', 'location_lng']);
                        $report = $task === null ? null : json_decode((string) $task->visit_report, true);
                        if (! is_array($report)) {
                            return;
                        }
                        $changed = false;
                        foreach ($steps as $step) {
                            $point = $report[$step] ?? null;
                            if (! is_array($point) || ! isset($point['lat']) || CarbonImmutable::parse($point['captured_at'] ?? $cutoff)->greaterThan($cutoff)) {
                                continue;
                            }
                            $distance = $point['site_distance_m'] ?? SiteVisitWorkflow::distanceFromSite($task, $point);
                            unset($point['lat'], $point['lng']);
                            $report[$step] = $point + ($distance === null ? [] : ['site_distance_m' => $distance]) + ['gps_removed_at' => now('UTC')->toIso8601String()];
                            $changed = true;
                        }
                        if ($changed) {
                            DB::table('lead_tasks')->where('id', $task->id)->update(['visit_report' => json_encode($report, JSON_THROW_ON_ERROR)]);
                        }
                    }, 3);
                }
            });
    }

    /** The same coordinates in the lead's timeline. Studio by studio, so the index on kind and time is used. */
    private static function forgetTimelinePoints(): void
    {
        $studios = DB::table('lead_tasks')->where('kind', 'site_visit')->whereNotNull('visit_started_at')->distinct()->pluck('tenant_id');
        foreach ($studios as $studio) {
            do {
                $changed = DB::table('lead_activity')->where('tenant_id', $studio)
                    ->whereIn('kind', ['visit.started', 'visit.reached', 'visit.checkin', 'visit.submitted'])
                    ->where('created_at', '<', now()->subDays(self::KEEP_DAYS))
                    ->whereRaw("JSON_CONTAINS_PATH(details, 'one', '$.gps_lat')")->limit(2000)
                    ->update(['details' => DB::raw("JSON_REMOVE(details, '$.gps_lat', '$.gps_lng')")]);
            } while ($changed === 2000);
        }
    }

    private function store(object $task, int $memberId, array $point, string $source): void
    {
        DB::table('site_visit_locations')->insert([
            'tenant_id' => $this->context->id(), 'task_id' => $task->id, 'member_id' => $memberId > 0 ? $memberId : null,
            'lat' => round((float) $point['lat'], 7), 'lng' => round((float) $point['lng'], 7),
            'accuracy_m' => isset($point['accuracy_m']) ? max(0, (int) $point['accuracy_m']) : null,
            'source' => $source, 'recorded_at' => now('UTC'),
        ]);
    }

    private function lastPoint(int $taskId): ?object
    {
        return DB::table('site_visit_locations')->where('tenant_id', $this->context->id())->where('task_id', $taskId)
            ->orderByDesc('id')->first(['lat', 'lng', 'accuracy_m', 'source', 'recorded_at']);
    }

    /** @return array{lat:float,lng:float,accuracy_m:?int,source:string,at:string} */
    private function present(object $row): array
    {
        return [
            'lat' => (float) $row->lat, 'lng' => (float) $row->lng,
            'accuracy_m' => $row->accuracy_m === null ? null : (int) $row->accuracy_m,
            'source' => (string) $row->source,
            'at' => CarbonImmutable::parse($row->recorded_at, 'UTC')->toIso8601String(),
        ];
    }
}
