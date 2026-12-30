<?php

namespace App\Domain\Crm;

use Carbon\CarbonImmutable;

/**
 * The short status labels of a site visit, as shown on the visit page and on the lead page.
 * "tone" is the colour name the stylesheets know (sv-client-status--{tone}, data-visit-status).
 */
final class SiteVisitBadges
{
    /**
     * Where the visit itself stands.
     *
     * @return array{label: string, tone: string}
     */
    public static function progress(?object $visit): array
    {
        return match (true) {
            $visit === null => ['label' => 'No visits yet', 'tone' => 'cancelled'],
            $visit->state === 'complete' => ['label' => 'Completed', 'tone' => 'complete'],
            $visit->state === 'cancelled' => ['label' => 'Cancelled', 'tone' => 'cancelled'],
            ! empty($visit->visit_started_at) => ['label' => 'In progress', 'tone' => 'active'],
            default => ['label' => 'Scheduled', 'tone' => 'scheduled'],
        };
    }

    /**
     * Where the review of the submitted report stands.
     *
     * @return array{label: string, tone: string}
     */
    public static function review(?object $visit): array
    {
        return match ($visit?->visit_review_state) {
            'pending' => ['label' => 'Pending review', 'tone' => 'scheduled'],
            'approved' => ['label' => 'Approved', 'tone' => 'complete'],
            'needs_follow_up' => ['label' => 'Needs follow-up', 'tone' => 'follow-up'],
            default => ['label' => 'Not submitted for review', 'tone' => 'neutral'],
        };
    }

    /**
     * One line of a lead's visit history: progress and review in a single label.
     *
     * @return array{label: string, tone: string}
     */
    public static function history(object $visit): array
    {
        return match (true) {
            $visit->state === 'complete' && $visit->visit_review_state === 'needs_follow_up' => ['label' => 'Needs follow-up', 'tone' => 'follow-up'],
            $visit->state === 'complete' && $visit->visit_review_state === 'pending' => ['label' => 'Pending review', 'tone' => 'review'],
            $visit->state === 'complete' => ['label' => 'Completed', 'tone' => 'completed'],
            $visit->state === 'cancelled' => ['label' => 'Cancelled', 'tone' => 'cancelled'],
            ! empty($visit->visit_started_at) => ['label' => 'In progress', 'tone' => 'active'],
            (int) ($visit->reschedule_count ?? 0) > 0 => ['label' => 'Rescheduled', 'tone' => 'rescheduled'],
            default => ['label' => 'Pending', 'tone' => 'pending'],
        };
    }

    /**
     * How far one visit is on its way from booking to approved report, as the dashboard lists it. The
     * tone is one of the badge component.
     *
     * @param  object  $visit  a row of DashboardRecords::visitLines()
     * @return array{label: string, tone: string}
     */
    public static function step(object $visit): array
    {
        return match (true) {
            $visit->visit_review_state === 'approved' => ['label' => 'Report approved', 'tone' => 'success'],
            $visit->visit_review_state === 'needs_follow_up' => ['label' => 'Needs follow-up', 'tone' => 'warning'],
            $visit->visit_submitted_at !== null => ['label' => 'Report sent', 'tone' => 'success'],
            $visit->state === 'complete' => ['label' => 'Completed', 'tone' => 'success'],
            (bool) $visit->reached => ['label' => 'On site', 'tone' => 'warning'],
            $visit->visit_started_at !== null => ['label' => 'On the way', 'tone' => 'warning'],
            CarbonImmutable::parse($visit->starts_at, 'UTC')->lessThan(now('UTC')->subMinutes(SiteVisitWorkflow::OVERDUE_GRACE_MINUTES)) => ['label' => 'Overdue', 'tone' => 'danger'],
            (bool) $visit->confirmed => ['label' => 'Confirmed', 'tone' => 'success'],
            default => ['label' => 'Not confirmed', 'tone' => 'neutral'],
        };
    }
}
