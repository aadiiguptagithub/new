<?php

namespace App\Domain\Dashboard;

use App\Domain\Boq\BoqDesk;
use App\Domain\Boq\BoqLeadScope;
use App\Domain\Crm\SiteVisitWorkflow;
use App\Domain\Identity\Permission;

/**
 * What the signed-in member may see on the dashboard, read from their permissions so that a custom
 * role gets the dashboard of the work it really does.
 */
final readonly class DashboardAccess
{
    public const VIEWS = ['admin' => 'Admin View', 'calling' => 'Calling View', 'site' => 'Site & Design'];

    private function __construct(
        public int $memberId,
        public int $userId,
        /** Opens the leads. */
        public bool $leads,
        /** Sees everybody's leads and numbers, not only their own. */
        public bool $team,
        /** Opens the site visits section. */
        public bool $visits,
        /** Gives visits to visitors, and so sees all of them. */
        public bool $assignsVisits,
        public bool $reviewsVisits,
        /** Sees BOQs, quotations and their amounts. */
        public bool $boq,
        /** Runs the BOQ desk. */
        public bool $desk,
        /** Builds BOQs, but sees only the leads given to them. */
        public bool $maker,
        public bool $company,
    ) {}

    public static function of(object $membership, int $userId, SiteVisitWorkflow $visits): self
    {
        $may = static fn (Permission $permission): bool => $permission->allowedForMembership($membership);
        $leads = $may(Permission::EditLeads);

        return new self(
            memberId: (int) $membership->membership_id,
            userId: $userId,
            leads: $leads,
            team: $leads && $may(Permission::ViewAllLeads),
            visits: $visits->canAccessSiteVisits($membership),
            assignsVisits: $visits->canAssign($membership),
            reviewsVisits: $visits->canReview($membership),
            boq: $may(Permission::ViewBoq) || $may(Permission::EditBoq),
            desk: BoqDesk::runs($membership),
            maker: BoqLeadScope::appliesTo($membership),
            company: $may(Permission::ManageCompany),
        );
    }

    /** @return array<string, string> the views this member can switch between, the first one being theirs by default */
    public function views(): array
    {
        return array_intersect_key(self::VIEWS, array_filter([
            'admin' => $this->team,
            'calling' => $this->leads,
            'site' => $this->visits || $this->boq,
        ]));
    }

    /** Whether the view shows a whole team, so that one member of it can be picked out. */
    public function seesTeam(string $view): bool
    {
        return $this->team || ($view === 'site' && ($this->assignsVisits || $this->desk));
    }

    /** Whether the member opens the page and the calls of a lead this co-worker holds. */
    public function opensLead(?int $holderId): bool
    {
        return $this->leads && ($this->team || $holderId === $this->memberId);
    }

    /** Reads the site visits of the whole team. */
    public function seesAllVisits(): bool
    {
        return $this->team || $this->assignsVisits;
    }

    /**
     * Whose reports the member reads. A reviewer reads every submitted report, also when the other
     * visits of the team are closed to them.
     */
    public function reports(DashboardScope $scope): DashboardScope
    {
        return $this->reviewsVisits && ! $this->seesTeam('site') ? $scope->everybody() : $scope;
    }

    /** Whose work the view counts. $picked is the co-worker chosen in the team filter, if any. */
    public function scope(string $view, DashboardPeriod $period, ?object $picked = null): DashboardScope
    {
        $member = $picked === null ? null : (int) $picked->id;
        $user = $picked === null ? null : (int) $picked->user_id;
        $own = $this->team ? $member : $this->memberId;

        return new DashboardScope(
            period: $period,
            leads: $own,
            caller: $this->team ? $user : $this->userId,
            visits: $view === 'site' && $this->assignsVisits ? $member : $own,
            visitsBy: ['admin' => ['owner', 'visitor'], 'calling' => ['owner'], 'site' => ['visitor']][$view],
            // In Site & Design whoever is not a maker and may open BOQs reads all of them, as in the BOQ Builder.
            boqs: match (true) {
                $view !== 'site' => $own,
                $this->maker => $this->memberId,
                default => $member,
            },
            boqsBy: match (true) {
                $view === 'admin' => ['owner', 'visitor', 'maker'],
                $view === 'calling' => ['owner'],
                $this->maker => ['maker'],
                default => ['visitor', 'maker'],
            },
        );
    }
}
