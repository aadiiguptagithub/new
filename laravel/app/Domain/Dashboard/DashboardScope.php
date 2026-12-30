<?php

namespace App\Domain\Dashboard;

/**
 * Whose work, over which period. A member id narrows that part to one person; null counts everybody.
 *
 * A visit or a BOQ hangs on a lead, and more than one person works on a lead. "By" names what ties it
 * to the member: they hold the lead (owner), they were sent on its visit (visitor) or they build its
 * BOQ (maker).
 */
final readonly class DashboardScope
{
    /**
     * @param  int|null  $leads  membership id the leads are assigned to
     * @param  int|null  $caller  user id that made the calls
     * @param  int|null  $visits  membership id
     * @param  list<string>  $visitsBy
     * @param  int|null  $boqs  membership id
     * @param  list<string>  $boqsBy
     */
    public function __construct(
        public DashboardPeriod $period,
        public ?int $leads,
        public ?int $caller,
        public ?int $visits,
        public array $visitsBy,
        public ?int $boqs,
        public array $boqsBy,
    ) {}

    /** The same period for everybody: what a team table compares. */
    public function everybody(): self
    {
        return new self($this->period, null, null, null, $this->visitsBy, null, $this->boqsBy);
    }
}
