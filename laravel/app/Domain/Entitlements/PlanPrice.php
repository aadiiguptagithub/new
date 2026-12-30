<?php

namespace App\Domain\Entitlements;

use InvalidArgumentException;

final class PlanPrice
{
    public const PATTERN = '/\A\d{1,7}(?:\.\d{1,2})?\z/';

    public static function minor(string $decimal): int
    {
        if (! preg_match(self::PATTERN, $decimal)) {
            throw new InvalidArgumentException('Enter a non-negative price with up to seven whole digits and two decimal places.');
        }
        [$whole, $fraction] = array_pad(explode('.', $decimal, 2), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }

    public static function formatIndian(int $minor): string
    {
        $digits = str_pad(ltrim((string) $minor, '-'), 3, '0', STR_PAD_LEFT);
        $grouped = preg_replace('/\B(?=(?:\d{2})*\d{3}$)/', ',', substr($digits, 0, -2));

        return ($minor < 0 ? '-' : '').$grouped.'.'.substr($digits, -2);
    }

    public static function format(int $minor): string
    {
        return number_format(intdiv($minor, 100), 0, '.', ',').'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }
}
