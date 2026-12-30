<?php

namespace App\Domain\Entitlements;

use App\Domain\Platform\Actions\PlatformSettings;

/**
 * What the SaaS Admin decides about a plan besides its versioned prices and limits: whether it is hidden from sale,
 * how many leads a month a version without "Unlimited leads" allows, and how many AI questions a day it includes.
 */
final class PlanExtras
{
    private const SECTION = 'plans';

    /** @return list<int> IDs of published plans nobody can pick for themselves */
    public static function hidden(): array
    {
        return array_map(intval(...), self::read()['hidden'] ?? []);
    }

    public static function isHidden(int $planId): bool
    {
        return in_array($planId, self::hidden(), true);
    }

    public static function hide(int $planId, bool $hidden): void
    {
        self::change(static function (array $extras) use ($planId, $hidden): array {
            $others = array_values(array_filter($extras['hidden'] ?? [], static fn ($id): bool => (int) $id !== $planId));

            return ['hidden' => $hidden ? [...$others, $planId] : $others] + $extras;
        });
    }

    /** Leads a month of one plan version. 0 means the SaaS Admin has set no number, so nothing is stopped. */
    public static function leadsPerMonth(object $version): int
    {
        return ($version->unlimited_leads ?? true) ? 0 : self::savedLeads((int) $version->id);
    }

    /** The number saved with a version, also while its "Unlimited leads" switch is on. */
    public static function savedLeads(int $versionId): int
    {
        return (int) (self::read()['leads'][(string) $versionId] ?? 0);
    }

    public static function setLeadsPerMonth(int $versionId, int $leads): void
    {
        if ($leads === self::savedLeads($versionId)) {
            return;
        }
        self::change(static function (array $extras) use ($versionId, $leads): array {
            $numbers = $extras['leads'] ?? [];
            $numbers[(string) $versionId] = $leads;

            return ['leads' => array_filter($numbers)] + $extras;
        });
    }

    /** Questions a day to the shared AI of the app. null means the SaaS Admin has set no number: the standard limit counts. 0 is none. */
    public static function aiPerDay(int $versionId): ?int
    {
        $number = self::read()['ai'][(string) $versionId] ?? null;

        return $number === null ? null : (int) $number;
    }

    public static function setAiPerDay(int $versionId, ?int $questions): void
    {
        if ($questions === self::aiPerDay($versionId)) {
            return;
        }
        self::change(static function (array $extras) use ($versionId, $questions): array {
            $numbers = $extras['ai'] ?? [];
            $numbers[(string) $versionId] = $questions;

            return ['ai' => array_filter($numbers, static fn ($number): bool => $number !== null)] + $extras;
        });
    }

    /** @return array{hidden?: list<int>, leads?: array<int|string, int>, ai?: array<int|string, int>} */
    private static function read(): array
    {
        return app(PlatformSettings::class)->read(self::SECTION);
    }

    private static function change(\Closure $change): void
    {
        app(PlatformSettings::class)->change(self::SECTION, $change);
    }
}
