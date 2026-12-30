<?php

namespace App\Support;

/** Phone numbers as people really type them: digits of an Indian script, or 0091 in place of +91. */
final class PhoneDigits
{
    /** The character "0" of every script a phone keyboard in India offers; the other nine follow it. */
    private const ZEROS = [0x0660, 0x06F0, 0x0966, 0x09E6, 0x0A66, 0x0AE6, 0x0B66, 0x0BE6, 0x0C66, 0x0CE6, 0x0D66, 0xFF10];

    /** The same text with 0 to 9 in place of the digits of any other script. */
    public static function latin(string $text): string
    {
        if (preg_match('/[^\x00-\x7F]/', $text) !== 1) {
            return $text;
        }

        return preg_replace_callback('/\p{Nd}/u', static function (array $digit): string {
            $code = mb_ord($digit[0], 'UTF-8');
            foreach (self::ZEROS as $zero) {
                if ($code >= $zero && $code <= $zero + 9) {
                    return (string) ($code - $zero);
                }
            }

            return $digit[0];
        }, $text) ?? $text;
    }

    /** What a phone field gets: our digits, and "+" for the 00 that dials abroad. Anything else is left as typed. */
    public static function typed(string $phone): string
    {
        $latin = self::latin($phone);

        return preg_match('/\A\s*00(?=[1-9])([0-9 ().-]{10,})\z/', $latin, $abroad) === 1
            && strlen((string) preg_replace('/\D+/', '', $abroad[1])) >= 10 ? '+'.trim($abroad[1]) : $latin;
    }

    /** The digits two spellings of one number share: an Indian number keeps its ten digits, any other its country code. */
    public static function key(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', self::latin($phone)) ?? '';
        if (strlen($digits) >= 12 && str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        return match (true) {
            strlen($digits) === 11 && $digits[0] === '0' => substr($digits, 1),
            strlen($digits) === 12 && str_starts_with($digits, '91') => substr($digits, 2),
            strlen($digits) === 13 && str_starts_with($digits, '091') => substr($digits, 3),
            default => $digits,
        };
    }
}
