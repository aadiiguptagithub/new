<?php

namespace App\Domain\Crm;

use App\Support\WorkScheduleClock;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * When the follow-up chosen on a call is due.
 *
 * A follow-up is a call to the client, so the quick choices land inside the studio's office time:
 * "In 1 Hour" late in the evening means the next morning. A custom date is the caller's own
 * decision and is kept as given, as long as it has not passed.
 */
final class FollowUpTime
{
    private const HOURS_AHEAD = ['1h' => 1, '2h' => 2];

    /** Choices that mean "on that morning", with the days to wait. */
    private const DAYS_AHEAD = ['tomorrow' => 1, '2d' => 2, '3d' => 3, 'next' => 7];

    /** @return CarbonImmutable|null the due moment in UTC, or null for "No follow-up" */
    public static function resolve(string $choice, ?string $customDate, OfficeHours $office): ?CarbonImmutable
    {
        $now = CarbonImmutable::now(WorkScheduleClock::TIMEZONE);

        $due = match (true) {
            $choice === 'none' => null,
            $choice === 'custom' => self::custom($customDate, $now),
            isset(self::HOURS_AHEAD[$choice]) => $office->nextOpenMoment($now->addHours(self::HOURS_AHEAD[$choice])),
            $choice === 'week' => $office->openingOn($now->addDays(max(1, 6 - $now->dayOfWeek))),
            default => $office->openingOn($now->addDays(self::DAYS_AHEAD[$choice] ?? 1)),
        };

        return $due?->utc();
    }

    private static function custom(?string $customDate, CarbonImmutable $now): CarbonImmutable
    {
        if (blank($customDate)) {
            throw ValidationException::withMessages(['follow_up_custom' => 'Choose a follow-up date and time.']);
        }
        $due = CarbonImmutable::parse($customDate, WorkScheduleClock::TIMEZONE);
        if ($due->lessThanOrEqualTo($now)) {
            throw ValidationException::withMessages(['follow_up_custom' => 'Choose a follow-up time that has not passed.']);
        }

        return $due;
    }
}
