<?php

namespace App\Domain\Crm;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a BOQ needs from a lead's site visits, for reading on the lead page and on the lead's BOQ page:
 * the visitor's answers, measurements, questionnaires, remarks and files, with who visited and who approved.
 *
 * A visit's report is given out only once it is reviewed and approved; until then the reader is told
 * where the visit stands and nothing more. GPS proof and tracking stay in the Site Visit module.
 */
final class LeadVisitReport
{
    /** A lead rarely has more than a few visits; this only keeps the page bounded. */
    private const VISITS_SHOWN = 25;

    /** Timeline details that say where the visitor was. */
    private const VISITOR_PLACE = ['gps_lat', 'gps_lng', 'gps_accuracy_m', 'site_distance_m', 'far_from_site', 'rough_gps'];

    /** Timeline details that belong to the visitor's report. */
    private const VISITOR_FINDINGS = ['boq_answer', 'room', 'rows'];

    public function __construct(private LeadDirectory $leads, private LeadWork $work, private SiteVisitAttachments $attachments) {}

    /** A report can be read once the visit is finished and its review ended in approval. */
    public static function isApproved(?object $visit): bool
    {
        return $visit !== null && $visit->state === 'complete' && $visit->visit_review_state === 'approved';
    }

    /** Where a visit stands whose report cannot be read yet, in one sentence. */
    public static function standing(object $visit): string
    {
        return match (true) {
            $visit->state === 'cancelled' => 'This visit was cancelled.',
            $visit->visit_review_state === 'needs_follow_up' => 'The reviewer asked for a follow-up visit.',
            $visit->visit_review_state === 'pending' => 'The visitor has submitted the report. It is waiting for review.',
            $visit->state === 'complete' => 'This visit was closed without a report sent for review.',
            ! empty($visit->visit_started_at) => 'The visit is in progress.',
            default => 'The visit is scheduled.',
        };
    }

    /** What the reader of a visit without a readable report can still expect from it, in one sentence. */
    public static function outlook(object $visit): string
    {
        return match (true) {
            $visit->state === 'cancelled' => 'It has no report to read.',
            $visit->visit_review_state === 'needs_follow_up' => 'The report opens here once a follow-up visit is approved.',
            $visit->state === 'complete' && $visit->visit_review_state !== 'pending' => 'It has no report to read.',
            default => 'The report opens here once the visit is reviewed and approved.',
        };
    }

    /**
     * The details of a lead's timeline entries as this member may read them. Where the visitor was is for the
     * people who follow visits; what the visitor found is for everybody else only once the visit is approved.
     *
     * @param  Collection<int, object>  $entries  rows with kind and details (JSON)
     * @return list<array<string, mixed>> one for each entry, in the same order
     */
    public function timelineDetails(object $lead, Collection $entries, ?object $membership): array
    {
        $details = $entries->map(static fn (object $entry): array => json_decode($entry->details ?? '', true) ?: [])->all();
        $trail = app(VisitTrail::class);
        if ($trail->watchesAll($membership)) {
            return $details;
        }
        $ids = $entries->keys()->filter(static fn (int $i): bool => str_starts_with($entries[$i]->kind, 'visit.'))
            ->map(static fn (int $i): mixed => $details[$i]['task'] ?? null)->filter(static fn (mixed $id): bool => is_string($id))->unique()->values();
        $visits = $ids->isEmpty() ? collect() : DB::table('lead_tasks')->where('tenant_id', $lead->tenant_id)->where('lead_id', $lead->id)
            ->whereIn('public_id', $ids)->get(['public_id', 'state', 'assignee_id', 'visit_review_state'])->keyBy('public_id');
        foreach ($entries as $i => $entry) {
            if (! str_starts_with($entry->kind, 'visit.')) {
                continue;
            }
            $visit = $visits->get($details[$i]['task'] ?? '');
            if ($visit !== null && $trail->sharesLocation($membership, $visit)) {
                continue;
            }
            $details[$i] = array_diff_key($details[$i], array_flip(self::VISITOR_PLACE), self::isApproved($visit) ? [] : array_flip(self::VISITOR_FINDINGS));
        }

        return array_values($details);
    }

    /**
     * The approved report of one visit, with the list of all the lead's visits.
     *
     * Keys: visits (latest first, every state), visit (the approved visit shown; null when there is none),
     * waiting (the visit the reader asked for, or the lead's newest one, when its report is not approved;
     * never null when the lead has a visit and none is shown),
     * approval (who approved the shown visit, when, and the review remark), answers (the questions the visitor
     * answered at Final Submit), summary (the visitor's closing remark), boqDecision, questionnaires, remarks
     * and measurements (newest first), files, folders, and notRequired (who recorded "No visit required").
     *
     * @param  string|null  $visitId  public id of the visit to show; the newest approved visit when none is chosen
     * @return array<string, mixed>
     */
    public function forLead(object $lead, ?string $visitId = null): array
    {
        $visits = $this->visits($lead)->orderByDesc('task.starts_at')->orderByDesc('task.id')->limit(self::VISITS_SHOWN)->get();
        $chosen = $visitId === null
            ? null
            : ($visits->firstWhere('public_id', $visitId) ?? $this->visits($lead)->where('task.public_id', $visitId)->firstOrFail());
        // The visit that speaks for the lead: its newest one, leaving out the cancelled ones unless that is all there is.
        $newest = $visits->first(fn (object $entry): bool => $entry->state !== 'cancelled') ?? $visits->first();

        $visit = $chosen !== null
            ? (self::isApproved($chosen) ? $chosen : null)
            : $visits->first(fn (object $entry): bool => self::isApproved($entry));
        $waiting = $chosen !== null
            ? ($visit === null ? $chosen : null)
            : ($newest !== null && ! self::isApproved($newest) ? $newest : null);

        $report = $visit === null ? [] : (json_decode($visit->visit_report ?? '{}', true) ?: []);
        $taskId = $visit === null ? null : (int) $visit->id;

        return [
            'visits' => $visits,
            'visit' => $visit,
            'waiting' => $waiting,
            'approval' => $visit === null ? null : $this->approval($visit),
            'answers' => $this->answers($report),
            'summary' => trim((string) ($report['remarks'] ?? '')) ?: null,
            'boqDecision' => SiteVisitWorkflow::boqDecision($visit),
            // Newest first, as on the visit page.
            'questionnaires' => array_reverse($report['visitor_questionnaires'] ?? []),
            'remarks' => array_reverse($report['visitor_remarks'] ?? []),
            'measurements' => array_reverse($report['visit_measurements'] ?? []),
            'files' => $taskId === null ? collect() : $this->attachments->forTasks([$taskId])->get($taskId, collect()),
            'folders' => $taskId === null ? collect() : $this->attachments->folders([$taskId])->get($taskId, collect()),
            'notRequired' => $this->notRequiredDecision($lead),
        ];
    }

    /** Who approved the visit, when, and what they wrote. */
    private function approval(object $visit): object
    {
        return (object) [
            'by' => $visit->visit_reviewed_by === null ? null : DB::table('users')->where('id', $visit->visit_reviewed_by)->value('name'),
            'at' => $visit->visit_reviewed_at,
            'remarks' => trim((string) ($visit->visit_review_remarks ?? '')) ?: null,
        ];
    }

    /**
     * The questions the visitor answered at Final Submit, each with its answer.
     *
     * @param  array<string, mixed>  $report
     * @return Collection<int, object{question: string, answer: non-falsy-string|null}&\stdClass>
     */
    private function answers(array $report): Collection
    {
        return collect($report['questions'] ?? [])->values()->map(fn (mixed $question, int $index): object => (object) [
            'question' => (string) $question,
            'answer' => trim((string) ($report['answers'][$index] ?? '')) ?: null,
        ]);
    }

    /** Who recorded "No visit required" on the lead, and when; null when nobody did. */
    private function notRequiredDecision(object $lead): ?object
    {
        $decision = $this->leads->history($lead)->where('kind', 'lead.no_visit')->oldest('id')->first(['user_id', 'created_at']);
        if ($decision === null) {
            return null;
        }

        return (object) [
            'decided_by' => $decision->user_id === null ? null : DB::table('users')->where('id', $decision->user_id)->value('name'),
            'decided_at' => $decision->created_at,
        ];
    }

    private function visits(object $lead): Builder
    {
        return $this->work->detailedListing(includeArchived: true)->where('task.kind', 'site_visit')->where('task.lead_id', $lead->id);
    }
}
