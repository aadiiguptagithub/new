<?php

namespace App\Domain\Crm;

use Carbon\CarbonImmutable;

/**
 * A studio's office time (India). The Owner sets it in Workspace settings; until then it is
 * 10:00 am to 7:00 pm. Times are "HH:MM" on a 24-hour clock, so they compare correctly as text.
 */
final readonly class OfficeHours
{
    public const DEFAULT_OPENS = '10:00';

    public const DEFAULT_CLOSES = '19:00';

    public function __construct(public string $opens = self::DEFAULT_OPENS, public string $closes = self::DEFAULT_CLOSES) {}

    public function openingOn(CarbonImmutable $day): CarbonImmutable
    {
        return $day->setTimeFromTimeString($this->opens);
    }

    /** The moment itself when the office is open then, otherwise the next opening. */
    public function nextOpenMoment(CarbonImmutable $from): CarbonImmutable
    {
        $time = $from->format('H:i');

        return match (true) {
            $time < $this->opens => $this->openingOn($from),
            $time > $this->closes => $this->openingOn($from->addDay()),
            default => $from,
        };
    }
}
