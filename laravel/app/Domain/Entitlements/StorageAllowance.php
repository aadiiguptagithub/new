<?php

namespace App\Domain\Entitlements;

use InvalidArgumentException;

final class StorageAllowance
{
    public const PATTERN = '/\A\d{1,4}(?:\.\d{1,9})?\z/';

    public static function bytes(string $gigabytes): int
    {
        if (! preg_match(self::PATTERN, $gigabytes)) {
            throw new InvalidArgumentException('Enter storage in GB with up to nine decimal places.');
        }
        [$whole, $fraction] = array_pad(explode('.', $gigabytes, 2), 2, '');
        $bytes = (int) $whole * 1000000000 + (int) str_pad($fraction, 9, '0');
        if ($bytes > 1099511627776) {
            throw new InvalidArgumentException('The storage allowance exceeds the supported limit.');
        }

        return $bytes;
    }

    public static function gigabytes(int $bytes): string
    {
        $fraction = rtrim(str_pad((string) ($bytes % 1000000000), 9, '0', STR_PAD_LEFT), '0');

        return intdiv($bytes, 1000000000).($fraction === '' ? '' : '.'.$fraction);
    }

    /**
     * Plain label for people, e.g. "5 GB" or "250 MB". Storage is sold in decimal units
     * (1 GB = 1,000,000,000 bytes), so every screen must use this and never divide by 1024.
     */
    public static function label(int $bytes): string
    {
        $trim = fn (float $value, int $precision): string => rtrim(rtrim(number_format($value, $precision, '.', ''), '0'), '.');

        return match (true) {
            $bytes >= 1000000000 => $trim($bytes / 1000000000, 2).' GB',
            $bytes >= 1000000 => $trim($bytes / 1000000, 1).' MB',
            $bytes > 0 => max(1, (int) round($bytes / 1000)).' KB',
            default => '0 MB',
        };
    }

    public static function displayGigabytes(int $bytes, int $precision = 2): string
    {
        $rounded = number_format(round($bytes / 1000000000, $precision), $precision, '.', '');

        return str_contains($rounded, '.') ? rtrim(rtrim($rounded, '0'), '.') : $rounded;
    }
}
