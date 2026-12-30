<?php

namespace App\Support;

/** An amount written out the Indian way, as invoices and quotations state it under the total. */
final class AmountInWords
{
    private const ONES = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve',
        'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];

    private const TENS = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

    /** "Rupees Seventeen Lakh Three Thousand Three Hundred Eighty Four and Twenty Eight Paise Only" */
    public static function rupees(int $minor): string
    {
        $minor = max(0, $minor);
        $rupees = intdiv($minor, 100);
        $paise = $minor % 100;
        $words = $rupees === 1 ? 'Rupee One' : 'Rupees '.($rupees === 0 ? 'Zero' : self::number($rupees));

        return $words.($paise > 0 ? ' and '.self::number($paise).' Paise' : '').' Only';
    }

    private static function number(int $value): string
    {
        $parts = [];
        // Above a crore the crores are counted themselves: 1,250 crore is "One Thousand Two Hundred Fifty Crore".
        foreach ([10_000_000 => 'Crore', 100_000 => 'Lakh', 1_000 => 'Thousand', 100 => 'Hundred'] as $size => $name) {
            if ($value >= $size) {
                $parts[] = self::number(intdiv($value, $size)).' '.$name;
                $value %= $size;
            }
        }
        if ($value >= 20) {
            $parts[] = self::TENS[intdiv($value, 10)];
            $value %= 10;
        }
        if ($value > 0) {
            $parts[] = self::ONES[$value];
        }

        return implode(' ', $parts);
    }
}
