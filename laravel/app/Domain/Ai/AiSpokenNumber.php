<?php

namespace App\Domain\Ai;

/**
 * Reads the number out of what somebody said: "50 thousand", "dhai lakh", "Flat 5, 320 sqft", "5 feet 6 inches".
 * A range ("10-12") or several possible numbers give no value: a wrong number in a measurement is worse than none.
 */
final class AiSpokenNumber
{
    public const RANGE = 'range';

    public const SEVERAL = 'several';

    private const TIMES = [
        'hundred' => 100, 'sau' => 100, 'सौ' => 100, 'सो' => 100,
        'k' => 1000, 'thousand' => 1000, 'thousands' => 1000, 'hazaar' => 1000, 'hazar' => 1000, 'hajar' => 1000, 'hajaar' => 1000, 'hazzar' => 1000, 'हजार' => 1000,
        'lakh' => 100000, 'lakhs' => 100000, 'lac' => 100000, 'lacs' => 100000, 'laakh' => 100000, 'लाख' => 100000, 'million' => 1000000, 'millions' => 1000000, 'mn' => 1000000,
        'cr' => 10000000, 'crore' => 10000000, 'crores' => 10000000, 'karod' => 10000000, 'karor' => 10000000, 'करोड' => 10000000,
    ];

    private const ENGLISH = [
        'zero' => 0, 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12,
        'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17, 'eighteen' => 18, 'nineteen' => 19, 'twenty' => 20, 'thirty' => 30, 'forty' => 40, 'fifty' => 50,
        'sixty' => 60, 'seventy' => 70, 'eighty' => 80, 'ninety' => 90,
    ];

    /** Many of these are ordinary words too ("do", "teen", "saath"): they count only before a multiplier or a unit. */
    private const HINDI = [
        'ek' => 1, 'do' => 2, 'teen' => 3, 'tin' => 3, 'char' => 4, 'chaar' => 4, 'paanch' => 5, 'panch' => 5, 'chhe' => 6, 'che' => 6, 'chah' => 6, 'chhah' => 6, 'saat' => 7, 'aath' => 8, 'nau' => 9,
        'das' => 10, 'dus' => 10, 'gyarah' => 11, 'barah' => 12, 'baarah' => 12, 'terah' => 13, 'chaudah' => 14, 'pandrah' => 15, 'solah' => 16, 'satrah' => 17, 'atharah' => 18, 'unnis' => 19,
        'bees' => 20, 'bis' => 20, 'pachees' => 25, 'pachis' => 25, 'pacchis' => 25, 'pachchis' => 25, 'tees' => 30, 'paintees' => 35, 'chalis' => 40, 'chaalis' => 40, 'paintalis' => 45,
        'pachas' => 50, 'pachaas' => 50, 'saath' => 60, 'sath' => 60, 'sattar' => 70, 'pachhattar' => 75, 'pachattar' => 75, 'assi' => 80, 'nabbe' => 90,
        'dedh' => 1.5, 'dhai' => 2.5, 'dhaai' => 2.5, 'adhai' => 2.5, 'aadha' => 0.5, 'adha' => 0.5, 'half' => 0.5, 'a' => 1, 'an' => 1, 'sava' => 1.25, 'sawa' => 1.25, 'paun' => 0.75, 'pauna' => 0.75,
        'एक' => 1, 'दो' => 2, 'तीन' => 3, 'चार' => 4, 'पांच' => 5, 'पाँच' => 5, 'छह' => 6, 'छः' => 6, 'छे' => 6, 'सात' => 7, 'आठ' => 8, 'नौ' => 9, 'दस' => 10, 'बारह' => 12, 'पंद्रह' => 15,
        'बीस' => 20, 'पच्चीस' => 25, 'तीस' => 30, 'चालीस' => 40, 'पचास' => 50, 'साठ' => 60, 'सत्तर' => 70, 'पचहत्तर' => 75, 'अस्सी' => 80, 'नब्बे' => 90, 'डेढ' => 1.5, 'ढाई' => 2.5, 'आधा' => 0.5, 'सवा' => 1.25,
    ];

    /** Said before a number: "saadhe teen lakh" is three and a half. */
    private const SHIFT = ['saadhe' => 0.5, 'sadhe' => 0.5, 'saade' => 0.5, 'sade' => 0.5, 'साढे' => 0.5, 'sava' => 0.25, 'sawa' => 0.25, 'सवा' => 0.25, 'paune' => -0.25, 'पौने' => -0.25];

    /** What a unit measures, and how many feet or square feet one of it is. */
    private const UNITS = [
        'area' => ['/\A(?:sq\.?\s*(?:ft|feet|foot|fit)|square\s*(?:feet|foot|ft|fit)|sqft|sft|वर्ग\s*फ(?:ीट|ुट))/u' => 1.0, '/\A(?:sq\.?\s*(?:mtr|mtrs|meters?|metres?|m)|square\s*(?:meters?|metres?)|sqm|sqmt)\b/u' => 10.7639, '/\A(?:sq\.?\s*(?:yards?|yds?)|square\s*yards?|gaj|gaz|गज)/u' => 9.0],
        'length' => ['/\A(?:running\s*(?:feet|foot|ft)|rft|rmt|r\.?\s*ft)\b/u' => 1.0, '/\A(?:feet|foot|ft|fit|फीट|फुट|\')/u' => 1.0, '/\A(?:inches|inch|in\b(?!\s+(?:the|a|this|total|all|my|our))|इंच|")/u' => 0.0833333333, '/\A(?:mm|millimet(?:er|re)s?)\b/u' => 0.0032808399, '/\A(?:cms?|centimet(?:er|re)s?)\b/u' => 0.032808399, '/\A(?:m|mtrs?|met(?:er|re)s?|मीटर)(?![\p{L}])/u' => 3.2808399],
        'money' => ['/\A(?:rupees?|rupaye|rupay|rupaiye|rs|inr|रुपये|रुपए|\/-)/u' => 1.0],
        'other' => ['/\A(?:%|percent|per\s*cent|kgs?|tons?|hp|kw|watts?|litres?|liters?|ltrs?|days?|din|weeks?|months?|mahine|years?|saal)/u' => 1.0],
    ];

    /** A number after one of these is a name, not a measure: "Flat 5", "Sector 21". */
    private const NAMED_BEFORE = '/(?:\b(?:flat|house|plot|room|tower|block|wing|floor|level|sector|phase|unit|shop|office|door|gate|lane|road|ward|building|bldg|villa|apartment|apt|makan|gali|number|num|no|nos|type|option|part|item|point|serial|sr|pin|pincode)\s*(?:number|no)?|#)\s*[.:#\-]?\s*(?:[a-z]\s*-\s*)?\z/u';

    private const NAMED_AFTER = '/\A(?:st|nd|rd|th|vi|va|bhk|rk)\b|\A\s*-?\s*(?:bhk|rk|floors?|manzil|storeys?|stories)\b/u';

    /** A number that is still being read. */
    private const NOTHING = ['total' => 0.0, 'current' => null, 'start' => 0, 'end' => 0, 'currentStart' => 0, 'totalEnd' => 0, 'limit' => INF, 'hundred' => false, 'scaled' => false, 'words' => false];

    /**
     * @param  string  $label  the question the number answers: its unit decides between several numbers
     * @return array{value: ?string, why: ?string} why there is no value, although numbers were said
     */
    public static function read(string $text, string $label = ''): array
    {
        $text = self::plain($text);
        $label = self::plain($label);
        $found = self::joinSizes(self::numbers($text, $label), $text);
        $found = self::joinRanges($found, $text);
        if ($found === []) {
            return ['value' => null, 'why' => null];
        }
        $chosen = self::choose($found, $label);
        if ($chosen === null || $chosen['why'] !== null) {
            return ['value' => null, 'why' => $chosen['why'] ?? self::SEVERAL];
        }

        return ['value' => self::written(self::inUnitOf($label, $chosen)), 'why' => null];
    }

    private static function plain(string $text): string
    {
        $text = strtr($text, ['०' => '0', '१' => '1', '२' => '2', '३' => '3', '४' => '4', '५' => '5', '६' => '6', '७' => '7', '८' => '8', '९' => '9',
            '½' => ' 1/2', '¼' => ' 1/4', '¾' => ' 3/4', '–' => '-', '—' => '-', '−' => '-', '’' => "'", '‘' => "'", '′' => "'", '`' => "'", '″' => '"', '”' => '"', '“' => '"', "''" => '"', '×' => 'x', '²' => '',
            "\u{095B}" => 'ज', "\u{095C}" => 'ड', "\u{095D}" => 'ढ', "\u{093C}" => '', "\u{00A0}" => ' ']);
        $text = mb_strtolower($text);
        // 12,50,000 and 45,000 are one number; "5, 320" and "10,12" are two.
        $text = (string) preg_replace_callback('/(?<![\d,.])\d{1,3}(?:,\d{2,3})*,\d{3}(?![\d,])/', fn (array $n): string => str_replace(',', '', $n[0]), $text);
        // 2 1/2 and 3/4, but not 30/12/2026.
        $text = (string) preg_replace_callback('~(?<![\d/.])(?:(\d+)\s+)?(\d)/([2348])(?![\d/])~', fn (array $n): string => $n[2] < $n[3] ? (string) ((float) ($n[1] ?: 0) + $n[2] / $n[3]) : $n[0], $text);

        return (string) preg_replace_callback('/(\d+(?:\.\d+)?)\s+and\s+(?:a\s+)?half\b/', fn (array $n): string => (string) ((float) $n[1] + 0.5), $text);
    }

    /**
     * Every number of the text, with its multipliers worked in and its unit.
     *
     * @return list<array{value: float, start: int, end: int, after: int, kind: ?string, feet: float, named: bool, scaled: bool, why: ?string}>
     */
    private static function numbers(string $text, string $label): array
    {
        preg_match_all('/\d+(?:\.\d+)?|[\p{L}\p{M}]+/u', $text, $parts, PREG_OFFSET_CAPTURE);
        $tokens = $parts[0];
        $found = [];
        $n = self::NOTHING;

        foreach ($tokens as $i => [$word, $at]) {
            $open = $n['current'] !== null || $n['total'] > 0;
            $gap = $open ? substr($text, $n['end'], max(0, $at - $n['end'])) : null;
            $near = $gap !== null && (preg_match('/\A(?:\s|\band\b|\baur\b)*\z/u', $gap) === 1 || ($gap === '-' && ! ctype_digit($word[0])));
            $times = self::TIMES[$word] ?? (in_array($word, ['l', 'lk'], true) && $gap === '' && self::kindOf($label) === 'money' ? 100000 : null);
            if ($times !== null && ($n['current'] !== null || ! in_array($word, ['cr', 'k', 'mn'], true))) {
                if (! $near) {
                    $found = self::closed($found, $n, $text);
                    $n = ['current' => 1.0, 'start' => $at] + self::NOTHING;
                }
                $n = self::multiplied($found, $n, $times, $at + strlen($word), $text);

                continue;
            }

            [$number, $words] = self::numberAt($tokens, $i, $text);
            if ($number === null) {
                // "and" and "aur" may stand inside a number; any other word ends it.
                if (! in_array($word, ['and', 'aur'], true)) {
                    $found = self::closed($found, $n, $text);
                    $n = self::NOTHING;
                }

                continue;
            }
            $current = $n['current'];
            $joins = $near && ($current === null
                ? $number < $n['limit']
                : ($n['hundred'] ? $number < 100 : $words && $n['words'] && $current >= 20 && $current < 100 && fmod($current, 10) === 0.0 && $number < 10));
            if (! $joins) {
                $found = self::closed($found, $n, $text);
                $n = ['start' => $at] + self::NOTHING;
                $current = null;
            }
            $n = ['current' => ($current ?? 0.0) + $number, 'currentStart' => $current === null ? $at : $n['currentStart'], 'hundred' => false, 'end' => $at + strlen($word), 'words' => $words] + $n;
        }

        return self::closed($found, $n, $text);
    }

    /**
     * @param  list<array{value: float, start: int, end: int, after: int, kind: ?string, feet: float, named: bool, scaled: bool, why: ?string}>  $found
     * @param  array{total: float, current: ?float, start: int, end: int, currentStart: int, totalEnd: int, limit: float, hundred: bool, scaled: bool, words: bool}  $n
     * @return array{total: float, current: ?float, start: int, end: int, currentStart: int, totalEnd: int, limit: float, hundred: bool, scaled: bool, words: bool}
     */
    private static function multiplied(array &$found, array $n, int $times, int $end, string $text): array
    {
        if ($times === 100) {
            return ['current' => ($n['current'] ?? 1.0) * 100, 'hundred' => true, 'end' => $end, 'scaled' => true] + $n;
        }
        if ($n['current'] !== null && $n['total'] > 0 && $times >= $n['limit']) {
            // "10 lakh 12 lakh": the second one is a number of its own.
            $found[] = self::describe($n['total'], $n['start'], $n['totalEnd'], true, $text);
            $n = ['total' => 0.0, 'start' => $n['currentStart']] + $n;
        }

        return ['total' => $n['current'] === null ? $n['total'] * $times : $n['total'] + $n['current'] * $times, 'current' => null, 'hundred' => false,
            'limit' => (float) $times, 'totalEnd' => $end, 'end' => $end, 'scaled' => true] + $n;
    }

    /**
     * @param  list<array{value: float, start: int, end: int, after: int, kind: ?string, feet: float, named: bool, scaled: bool, why: ?string}>  $found
     * @param  array{total: float, current: ?float, start: int, end: int, currentStart: int, totalEnd: int, limit: float, hundred: bool, scaled: bool, words: bool}  $n
     * @return list<array{value: float, start: int, end: int, after: int, kind: ?string, feet: float, named: bool, scaled: bool, why: ?string}>
     */
    private static function closed(array $found, array $n, string $text): array
    {
        if ($n['current'] !== null || $n['total'] > 0) {
            $found[] = self::describe($n['total'] + ($n['current'] ?? 0), $n['start'], $n['end'], $n['scaled'], $text);
        }

        return $found;
    }

    /**
     * The number this word stands for, or null.
     *
     * @param  list<array{0: string, 1: int}>  $tokens
     * @return array{0: ?float, 1: bool}
     */
    private static function numberAt(array $tokens, int $i, string $text): array
    {
        [$word, $at] = $tokens[$i];
        $before = $tokens[$i - 1][0] ?? '';
        $shift = self::SHIFT[$before] ?? 0;
        if (ctype_digit($word[0])) {
            return [(float) $word + $shift, false];
        }
        if (isset(self::ENGLISH[$word])) {
            return [self::ENGLISH[$word] + $shift, true];
        }
        if (! isset(self::HINDI[$word])) {
            return [null, false];
        }
        $next = $tokens[$i + 1][0] ?? '';
        if (isset(self::SHIFT[$word]) && (ctype_digit($next[0] ?? '') || isset(self::ENGLISH[$next]) || isset(self::HINDI[$next]))) {
            return [null, false];
        }
        $after = $tokens[$i + 2][0] ?? '';
        $measured = isset(self::TIMES[$next]) || isset(self::TIMES[$before]) || (in_array($next, ['se', 'to', 'ya', 'से', 'या'], true) && isset(self::HINDI[$after])) || (! in_array($word, ['a', 'an'], true) && self::unitAt($text, $at + strlen($word))[0] !== null);
        if (! $measured && (count($tokens) > 1 + (int) ($shift !== 0) || in_array($word, ['a', 'an'], true))) {
            return [null, false];
        }

        return [self::HINDI[$word] + $shift, true];
    }

    /** @return array{value: float, start: int, end: int, after: int, kind: ?string, feet: float, named: bool, scaled: bool, why: ?string} */
    private static function describe(float $value, int $start, int $end, bool $scaled, string $text): array
    {
        $head = substr($text, 0, $start);
        // A minus belongs to the number when nothing else stands before it.
        if (preg_match('/(?:\A|[\s(:=])-\z/', $head) === 1 && preg_match('/\d\s*-\z/', $head) !== 1) {
            [$value, $start, $head] = [-$value, $start - 1, substr($head, 0, -1)];
        }
        [$kind, $feet, $after] = self::unitAt($text, $end);
        if ($kind === null && preg_match('/(?:₹|\brs\.?|\binr)\s*\z/u', $head) === 1) {
            $kind = 'money';
        }
        $named = $kind === null && ! $scaled && (preg_match(self::NAMED_BEFORE, $head) === 1 || preg_match(self::NAMED_AFTER, substr($text, $end)) === 1);

        return ['value' => $value, 'start' => $start, 'end' => $end, 'after' => $after, 'kind' => $kind, 'feet' => $feet, 'named' => $named, 'scaled' => $scaled, 'why' => null];
    }

    /** @return array{0: ?string, 1: float, 2: int} kind of unit, feet per unit, and where the text goes on */
    private static function unitAt(string $text, int $at): array
    {
        $rest = substr($text, $at);
        preg_match('/\A[\s-]*/', $rest, $gap);
        // "10-12": the dash is not a gap before a unit there, because no unit follows it.
        $rest = substr($rest, strlen($gap[0]));
        foreach (self::UNITS as $kind => $units) {
            foreach ($units as $pattern => $feet) {
                if (preg_match($pattern, $rest, $unit) === 1) {
                    return [$kind, $feet, $at + strlen($gap[0]) + strlen($unit[0])];
                }
            }
        }

        return [null, 1.0, $at];
    }

    /**
     * "5 feet 6 inches" and 5'6" are one length.
     *
     * @param  list<array{value: float, start: int, end: int, after: int, kind: ?string, feet: float, named: bool, scaled: bool, why: ?string}>  $found
     * @return list<array{value: float, start: int, end: int, after: int, kind: ?string, feet: float, named: bool, scaled: bool, why: ?string}>
     */
    private static function joinSizes(array $found, string $text): array
    {
        $result = [];
        foreach ($found as $number) {
            $last = $result === [] ? null : $result[array_key_last($result)];
            if ($last !== null && $last['kind'] === 'length' && $last['feet'] === 1.0 && preg_match('/\A[\s-]*(?:and|aur)?\s*\z/u', substr($text, $last['after'], $number['start'] - $last['after'])) === 1) {
                $inches = $number['kind'] === 'length' && $number['feet'] < 0.09 && $number['feet'] > 0.08;
                $bare = $number['kind'] === null && ! $number['scaled'] && str_ends_with(rtrim(substr($text, 0, $last['after'])), "'") && $number['value'] < 12;
                if ($inches || $bare) {
                    $last['value'] += $number['value'] / 12;
                    $last['end'] = $number['end'];
                    $last['after'] = $number['after'];
                    $result[array_key_last($result)] = $last;

                    continue;
                }
            }
            $result[] = $number;
        }

        return $result;
    }

    /**
     * "10-12", "10 to 12", "10 lakh se 12 lakh" and "between 10 and 12" are one answer without one value; so is "10 x 12 ft".
     *
     * @param  list<array{value: float, start: int, end: int, after: int, kind: ?string, feet: float, named: bool, scaled: bool, why: ?string}>  $found
     * @return list<array{value: float, start: int, end: int, after: int, kind: ?string, feet: float, named: bool, scaled: bool, why: ?string}>
     */
    private static function joinRanges(array $found, string $text): array
    {
        $result = [];
        foreach ($found as $number) {
            $last = $result === [] ? null : $result[array_key_last($result)];
            if ($last !== null && ! $last['named']) {
                $between = substr($text, $last['after'], max(0, $number['start'] - $last['after']));
                $spread = str_contains(substr($text, 0, $last['start']), 'between') ? '|and|aur' : '';
                $sizes = preg_match('/\A\s*(?:x|\*|by|into|cross|गुणा)\s*\z/u', $between) === 1;
                if ($sizes || preg_match('/\A\s*(?:-|to|se|till|until|upto|up to|or|ya|या|से|\.{2,}'.$spread.')\s*(?:₹|rs\.?)?\s*\z/u', $between) === 1 || ($number['value'] < 0 && trim($between) === '')) {
                    $result[array_key_last($result)] = ['why' => $sizes ? self::SEVERAL : self::RANGE, 'end' => $number['end'], 'after' => $number['after'], 'kind' => $last['kind'] ?? $number['kind'],
                        'scaled' => $last['scaled'] || $number['scaled']] + $last;

                    continue;
                }
            }
            $result[] = $number;
        }

        return $result;
    }

    /**
     * @param  non-empty-list<array{value: float, start: int, end: int, after: int, kind: ?string, feet: float, named: bool, scaled: bool, why: ?string}>  $found
     * @return array{value: float, start: int, end: int, after: int, kind: ?string, feet: float, named: bool, scaled: bool, why: ?string}|null
     */
    private static function choose(array $found, string $label): ?array
    {
        if (count($found) === 1) {
            return $found[0];
        }
        $kind = self::kindOf($label);
        $choices = [
            // What the question asks for, then what was measured, then what is no name of something.
            fn (array $n): bool => $kind !== null && ($n['kind'] === $kind || ($kind === 'money' && $n['scaled'] && $n['kind'] === null)),
            fn (array $n): bool => $kind === null && $n['named'] && self::namedLike($label),
            fn (array $n): bool => ! $n['named'] && ($n['kind'] !== null || $n['scaled']),
            fn (array $n): bool => ! $n['named'],
        ];
        foreach ($choices as $fits) {
            $left = array_values(array_filter($found, $fits));
            if (count($left) === 1) {
                return $left[0];
            }
            if (count($left) > 1) {
                return null;
            }
        }

        return null;
    }

    private static function namedLike(string $label): bool
    {
        return preg_match('/\b(?:number|no|bhk|floor|flat|tower|block|plot|sector|unit)\b/u', $label) === 1;
    }

    /** What a question asks for, as far as its words tell. */
    private static function kindOf(string $label): ?string
    {
        return match (true) {
            preg_match('/budget|price|cost|amount|rate\b|rupee|₹|\binr\b|\brs\b|money|paisa|kharch|value/u', $label) === 1 => 'money',
            preg_match('/sq\.?\s*(?:ft|feet|m\b|mtr|yard)|square|sqft|sqm|\barea\b|carpet|built[ -]?up|size|gaj/u', $label) === 1 => 'area',
            preg_match('/height|width|length|depth|thick|running|\brft\b|\bft\b|feet|inch|\bmm\b|\bcm\b|lambai|chaudai|unchai/u', $label) === 1 => 'length',
            default => null,
        };
    }

    /**
     * The value in the unit the question names, when the person used another one.
     *
     * @param  array{value: float, start: int, end: int, after: int, kind: ?string, feet: float, named: bool, scaled: bool, why: ?string}  $number
     */
    private static function inUnitOf(string $label, array $number): float
    {
        if ($number['scaled'] && preg_match('/\b(?:in\s+)?(lakhs?|lacs?|crores?|cr|thousands?|hazaar|k)\b/u', $label, $times) === 1) {
            return $number['value'] / self::TIMES[$times[1]];
        }
        if ($number['kind'] !== 'area' && $number['kind'] !== 'length') {
            return $number['value'];
        }
        // The unit stands in brackets or at the end of the question: "Height (mm)", "Area in sq m".
        preg_match_all('/[\p{L}.]+(?:\s*(?:ft|feet|foot|m|mtr|meters?|metres?|yards?))?/u', $label, $words);
        foreach (array_reverse($words[0]) as $word) {
            foreach (self::UNITS[$number['kind']] as $pattern => $feet) {
                if (preg_match($pattern, $word, $unit) === 1 && $unit[0] === $word && $feet !== $number['feet']) {
                    return round($number['value'] * $number['feet'] / $feet, 2);
                }
                if (isset($unit[0]) && $unit[0] === $word) {
                    return $number['value'];
                }
            }
        }

        return $number['value'];
    }

    private static function written(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');

        return $text === '-0' || $text === '' ? '0' : $text;
    }
}
