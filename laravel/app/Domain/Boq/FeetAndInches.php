<?php

namespace App\Domain\Boq;

/**
 * Sizes written the way a tape is read on site: 7'6", 7' 6 1/2", 7ft 6in, 6". They mean the same
 * whatever dimension unit the row is set to.
 */
final class FeetAndInches
{
    private const FRACTION = '(?:\s+|-)?(?<top>\d{1,2})\/(?<bottom>2|4|8|16|32)';

    /** The size in inches, or null when the text is not written in feet and inches. */
    public static function inches(string $text): ?string
    {
        $text = trim(strtr($text, ['′' => "'", '’' => "'", '‘' => "'", '″' => '"', '”' => '"', '“' => '"', "''" => '"', '½' => ' 1/2', '¼' => ' 1/4', '¾' => ' 3/4']));
        $feet = '(?<feet>\d{1,6}(?:\.\d{1,4})?)\s*(?:\'|ft\.?|feet|foot)';
        $inches = '(?:(?<whole>\d{1,7}(?:\.\d{1,4})?)(?:'.self::FRACTION.')?)';
        $mark = '\s*(?:"|in\.?|inch|inches)';
        if (preg_match('/\A'.$feet.'(?:\s*-?\s*'.$inches.'(?:'.$mark.')?)?\z/i', $text, $part, PREG_UNMATCHED_AS_NULL) !== 1
            && preg_match('/\A'.$inches.$mark.'\z/i', $text, $part, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }
        $size = $part['whole'] ?? '0';
        if (isset($part['top'])) {
            if (str_contains($size, '.') || (int) $part['top'] >= (int) $part['bottom']) {
                return null;
            }
            $size = bcadd($size, bcdiv($part['top'], $part['bottom'], 5), 5);
        }
        if (! isset($part['feet'])) {
            return bcadd($size, '0', 5);
        }
        if (bccomp($size, '12', 5) >= 0) {
            throw new \DomainException('write inches below 12 after the feet, for example 7\'6".');
        }

        return bcadd(bcmul($part['feet'], '12', 5), $size, 5);
    }
}
