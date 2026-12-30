<?php

namespace App\Support;

/**
 * Numbers the way people type them: "1,200", "5,00,000.50", "₹ 1450", ".5", "05". A number written with
 * correct thousands or lakh grouping is read as the plain number. Anything else is left exactly as typed,
 * so the validation that follows refuses it instead of guessing ("1,5" is not 15).
 */
final class GroupedNumber
{
    private const GROUPED = '/\A(?:\d{1,3}(?:,\d{3})+|\d{1,2}(?:,\d{2})*,\d{3})(?:\.\d*)?\z/';

    private const PLAIN = '/\A(?:\d+(?:\.\d*)?|\.\d+)\z/';

    /** @param  bool  $percent  the field is a percentage, so "20%" is 20 */
    public static function plain(mixed $value, bool $percent = false): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $text = preg_replace(['/\A\s*(?:₹|Rs\.?|INR)?\s*|\s+\z/iu', '/(?<=\d)\s*\/-\z/'], '', $value) ?? $value;
        if ($percent) {
            $text = preg_replace('/(?<=[\d.])\s*%\z/', '', $text) ?? $text;
        }
        if (preg_match(self::GROUPED, $text) === 1) {
            return self::canonical(str_replace(',', '', $text));
        }

        return preg_match(self::PLAIN, $text) === 1 ? self::canonical($text) : $value;
    }

    /**
     * The same input with the number fields read as plain numbers. A field whose name ends in "percent"
     * may carry its % sign.
     *
     * @param  array<array-key, mixed>  $input
     * @param  list<string>  $fields  dot paths; * stands for every key at that level
     * @return array<array-key, mixed>
     */
    public static function in(array $input, array $fields): array
    {
        foreach ($fields as $field) {
            $input = self::walk($input, explode('.', $field), str_ends_with($field, 'percent'));
        }

        return $input;
    }

    /** ".5" is 0.5, "05" is 5 and "5." is 5. */
    private static function canonical(string $number): string
    {
        [$whole, $fraction] = array_pad(explode('.', $number, 2), 2, '');
        $whole = ltrim($whole, '0');

        return ($whole === '' ? '0' : $whole).($fraction === '' ? '' : '.'.$fraction);
    }

    /** @param  list<string>  $path */
    private static function walk(mixed $node, array $path, bool $percent): mixed
    {
        if ($path === []) {
            return self::plain($node, $percent);
        }
        if (! is_array($node)) {
            return $node;
        }
        $key = array_shift($path);
        foreach ($key === '*' ? array_keys($node) : (array_key_exists($key, $node) ? [$key] : []) as $at) {
            $node[$at] = self::walk($node[$at], $path, $percent);
        }

        return $node;
    }
}
