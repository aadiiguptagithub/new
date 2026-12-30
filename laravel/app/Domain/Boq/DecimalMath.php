<?php

namespace App\Domain\Boq;

class DecimalMath
{
    public const SCALE = 24;

    public static function input(mixed $value, string $maximum = '999999999999', int $places = 4): string
    {
        $fraction = $places === 0 ? '' : '(?:\.[0-9]{1,'.$places.'})?';
        if (! is_string($value) || ! preg_match('/\A(?:0|[1-9][0-9]*)'.$fraction.'\z/', $value)
            || strlen($value) > 40 || bccomp($value, $maximum, self::SCALE) > 0) {
            throw new \DomainException('Enter a number of 0 or more, without a minus sign or letters'.($places === 0 ? '' : ', with up to '.$places.' decimal places').'. The largest allowed is '.$maximum.'.');
        }

        return $value;
    }

    /** The same check for a named form field, so the message says which one to correct. */
    public static function field(mixed $value, string $maximum, string $label, string $field, int $places = 4): string
    {
        try {
            return self::input($value, $maximum, $places);
        } catch (\DomainException) {
            $number = is_string($value) && preg_match('/\A[0-9]{1,30}(?:\.[0-9]+)?\z/', $value) === 1;
            throw new MeasurementRefused($label.': '.match (true) {
                $number && bccomp($value, $maximum, self::SCALE) > 0 => 'the largest allowed is '.$maximum.'.',
                $number && str_contains($value, '.') => 'use up to '.$places.' decimals.',
                default => 'enter a number of 0 or more, for example 12.5.',
            }, $field);
        }
    }

    public static function round(string $value, int $places): string
    {
        $negative = bccomp($value, '0', self::SCALE) < 0;
        $absolute = $negative ? substr($value, 1) : $value;
        $rounded = bcadd($absolute, '0.'.str_repeat('0', $places).'5', $places);

        return $negative && bccomp($rounded, '0', $places) !== 0 ? '-'.$rounded : $rounded;
    }

    public static function multiply(string $a, string $b): string
    {
        return bcmul($a, $b, self::SCALE);
    }

    public static function divide(string $a, string $b): string
    {
        if (bccomp($b, '0', self::SCALE) === 0) {
            throw new \DomainException('Division by zero is not allowed.');
        }

        return bcdiv($a, $b, self::SCALE);
    }

    public static function bounded(string $value, string $maximum): string
    {
        if (bccomp($value, '0', self::SCALE) < 0 || bccomp($value, $maximum, self::SCALE) > 0) {
            throw new \DomainException('The result is too large. The largest allowed is '.$maximum.'.');
        }

        return $value;
    }
}
