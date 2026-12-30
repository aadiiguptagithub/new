<?php

namespace App\Domain\Ai;

/**
 * A rate the AI estimated carries this note as the first line of its specification, so it is recognised wherever
 * the item is shown: the rate list, the rate picker and the BOQ. It goes when somebody deletes the note or saves
 * another rate, and it is never printed on the client's quotation.
 */
final class AiRateMark
{
    public const NOTE = 'AI estimate, to be checked.';

    /** Room of the specification column. */
    private const MAX = 1000;

    public static function has(?string $specification): bool
    {
        return $specification !== null && stripos($specification, self::NOTE) !== false;
    }

    /**
     * Whether the person typed this rate: the whole rate, or its material and labour part.
     *
     * @param  list<string>  $typed
     */
    public static function wasTyped(float $material, float $labour, array $typed): bool
    {
        $words = (string) preg_replace('/(?<=\d),(?=\d{2,3}\b)/', '', implode(' | ', $typed));
        // A size ("8x7 ft") or a count is no rate.
        preg_match_all('/(?<![\d.x×])\d+(?:\.\d+)?(?!\s*[x×*]\s*\d|[\d.]*\d|\s*(?:%|items?\b|mm\b|cm\b|ft\b|feet\b|inch))/iu', $words, $found);
        $numbers = array_map(fn (string $number): int => (int) round((float) $number * 100), $found[0]);
        $has = fn (float $rate): bool => $rate > 0 && in_array((int) round($rate * 100), $numbers, true);

        return $has($material + $labour) || ($has($material) && ($labour <= 0 || $has($labour)));
    }

    public static function add(?string $specification): string
    {
        $text = trim((string) self::strip($specification));

        return $text === '' ? self::NOTE : self::NOTE."\n".mb_substr($text, 0, self::MAX - mb_strlen(self::NOTE) - 1);
    }

    public static function strip(?string $specification): ?string
    {
        if (! self::has($specification)) {
            return $specification;
        }
        $rest = trim(str_ireplace(self::NOTE, '', (string) $specification));

        return $rest === '' ? null : $rest;
    }
}
