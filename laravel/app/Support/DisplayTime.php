<?php

namespace App\Support;

use App\Domain\Platform\Actions\PlatformSettings;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use DateTimeZone;

final class DisplayTime
{
    /** @var array<string, true>|null */
    private static ?array $validZones = null;

    public static function timezone(): string
    {
        $configured = app(PlatformSettings::class)->read('general')['display_timezone'] ?? 'Asia/Kolkata';
        if (! is_string($configured) || $configured === '') {
            return 'Asia/Kolkata';
        }

        if (self::$validZones === null) {
            self::$validZones = array_fill_keys(DateTimeZone::listIdentifiers(), true);
        }

        return isset(self::$validZones[$configured]) ? $configured : 'Asia/Kolkata';
    }

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone());
    }

    public static function mysqlOffset(): string
    {
        return self::now()->format('P');
    }

    public static function parse(DateTimeInterface|string|null $utc): ?CarbonImmutable
    {
        if ($utc === null || $utc === '') {
            return null;
        }

        $parsed = $utc instanceof DateTimeInterface
            ? CarbonImmutable::instance($utc)
            : CarbonImmutable::parse($utc, 'UTC');

        return $parsed->setTimezone(self::timezone());
    }

    public static function format(DateTimeInterface|string|null $utc, string $format = 'd M Y, g:i a', bool $withZone = false): string
    {
        $dt = self::parse($utc);
        if ($dt === null) {
            return '—';
        }

        $formatted = $dt->format($format);

        return $withZone ? $formatted.' '.$dt->format('T') : $formatted;
    }

    /** A moment as a list of recent work names it: "Today, 25 Dec · 12:30 pm". */
    public static function moment(DateTimeInterface|string|null $utc): string
    {
        $at = self::parse($utc);
        if ($at === null) {
            return '—';
        }
        $day = match (true) {
            $at->isToday() => 'Today, '.$at->format('d M'),
            $at->isYesterday() => 'Yesterday, '.$at->format('d M'),
            $at->isTomorrow() => 'Tomorrow, '.$at->format('d M'),
            default => $at->format('d M Y'),
        };

        return $day.' · '.$at->format('g:i a');
    }

    /** The UTC moment a picked calendar day starts in the display timezone (stored times are UTC). */
    public static function dayStartUtc(string $date): string
    {
        return CarbonImmutable::parse($date, self::timezone())->startOfDay()->utc()->toDateTimeString();
    }

    /** The UTC moment the day after a picked calendar day starts: filter with "<" to include the whole day. */
    public static function dayEndUtc(string $date): string
    {
        return CarbonImmutable::parse($date, self::timezone())->addDay()->startOfDay()->utc()->toDateTimeString();
    }

    public static function formatInr(float|int $amount): string
    {
        $negative = $amount < 0;
        $num = (string) (int) round(abs((float) $amount));
        $len = strlen($num);
        if ($len <= 3) {
            return ($negative ? '-' : '').$num;
        }
        $last3 = substr($num, -3);
        $rest = substr($num, 0, -3);
        $grouped = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest) ?? $rest;

        return ($negative ? '-' : '').$grouped.','.$last3;
    }
}
