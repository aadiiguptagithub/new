<?php

namespace Tests\Support;

/** The steps a site visit needs before Start and before Final Submit. */
trait VisitSteps
{
    /** The client confirmed on call, so the visit can be started. */
    protected function confirmVisit(string $visitUrl): void
    {
        $this->postJson($visitUrl.'/workflow/confirm', ['confirm_status' => 'confirmed', 'confirm_method' => 'call'])->assertOk();
    }

    /** Marks Reached Site, which Final Submit needs. */
    protected function reachSite(string $visitUrl): void
    {
        $this->postJson($visitUrl.'/workflow/reach', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
    }
}
