<?php

namespace App\Support;

use App\Domain\Dashboard\DashboardAccess;
use App\Domain\Dashboard\DashboardNumbers;

/** A card of the dashboard that says what waits, the popup it opens and the page with the full list. */
final readonly class DashboardAlert
{
    /** name => [kind of rows, alert or queue behind it, colour, icon, title, note, what the moment of a lead is] */
    private const ALERTS = [
        'unassigned' => ['leads', 'unassigned', 'amber', 'user-off', 'Unassigned', 'Assign or call directly', 'Received'],
        'untouched' => ['leads', 'untouched', 'orange', 'phone-off', 'Untouched (24h+)', 'No call yet', 'Received'],
        'overdue' => ['leads', 'overdue', 'rose', 'clock', 'Overdue Follow-ups', 'Call or send reminder', 'Follow-up was due'],
        'due-today' => ['leads', 'today', 'teal', 'calendar', 'Due Today', 'Follow-ups for today', 'Follow-up'],
        'visits-booked' => ['leads', 'visit_scheduled', 'teal', 'pin', 'Visits Booked', 'Site visit still to come', 'Site visit'],
        'boq-ready' => ['leads', 'boq_ready', 'green', 'calculator', 'Ready for BOQ', 'Visit done, turn BOQ on', 'Report approved'],
        'visits-unassigned' => ['visits', 'unassigned', 'amber', 'user-off', 'Unassigned Visits', 'Give to a site visitor'],
        'visits-upcoming' => ['visits', 'upcoming', 'teal', 'calendar', 'Upcoming Visits', 'From tomorrow on'],
        'visits-today' => ['visits', 'today', 'teal', 'pin', 'Today’s Visits', 'Not started yet'],
        'visits-overdue' => ['visits', 'overdue', 'rose', 'clock', 'Overdue Visits', 'Start or reschedule'],
        'report-due' => ['visits', 'report_due', 'orange', 'clipboard', 'SV Report Due', 'Site visit pending report'],
        'report-done' => ['visits', 'report_done', 'green', 'check', 'SV Report Done', 'Submitted today'],
        'report-review' => ['visits', 'review', 'green', 'check', 'Reports to Review', 'Approve or send back'],
        'boq-waiting' => ['boqs', 'waiting', 'amber', 'user-off', 'Waiting for a Maker', 'Give the BOQ to someone'],
        'boq-building' => ['boqs', 'building', 'amber', 'calculator', 'To Build', 'Not quoted yet'],
        'boq-review' => ['boqs', 'review', 'orange', 'eye', 'In Review', 'Quotation is being checked'],
        'boq-returned' => ['boqs', 'returned', 'rose', 'history', 'Sent Back', 'Changes asked for'],
        'boq-approved' => ['boqs', 'approved', 'teal', 'send', 'Ready to Send', 'Approved quotation'],
        'boq-final' => ['boqs', 'final', 'green', 'check', 'Final, No Project', 'Create client & project'],
    ];

    private function __construct(
        public string $name,
        public string $rows,
        public string $key,
        public string $tone,
        public string $icon,
        public string $title,
        public string $note,
        public string $moment = '',
    ) {}

    public static function named(string $name): ?self
    {
        return isset(self::ALERTS[$name]) ? new self($name, ...self::ALERTS[$name]) : null;
    }

    /** Whether this member's dashboard may show the alert. */
    public function visibleTo(DashboardAccess $access): bool
    {
        return match ($this->rows) {
            'leads' => $access->leads && ($this->key !== 'unassigned' || $access->team),
            'visits' => match ($this->key) {
                'review' => $access->reviewsVisits,
                'unassigned' => $access->seesAllVisits(),
                default => $access->visits || $access->team,
            },
            default => $access->boq && ($this->key !== 'waiting' || $access->desk),
        };
    }

    /**
     * The page with the full list, or null when the member has no such page.
     *
     * @param  array<string, string>  $query  DashboardPage::query()
     */
    public function page(DashboardAccess $access, array $query): ?string
    {
        $member = $query['member'] ?? null;
        // Only Site & Design picks a member as visitor; elsewhere the visits of the leads they hold count too.
        $visitor = $member !== null && $query['view'] === 'site' ? ['visitor' => $member] : [];

        return match (true) {
            $this->rows === 'leads' => route('workspace.leads.index', DashboardNumbers::LEAD_ALERTS[$this->key] + ($member !== null && $this->key !== 'unassigned' ? ['assignee' => $member] : [])),
            $this->rows === 'boqs' => route('workspace.boq.index', ['show' => $this->key]),
            ! $access->visits => null,
            default => match ($this->key) {
                'report_due' => route('workspace.site-visits.active', $visitor),
                'report_done' => route('workspace.site-visits.completed', $visitor),
                'review' => route('workspace.site-visits.reviews', $visitor),
                default => route('workspace.site-visits.index', ['state' => $this->key] + $visitor),
            },
        };
    }
}
