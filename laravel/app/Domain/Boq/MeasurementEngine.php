<?php

namespace App\Domain\Boq;

class MeasurementEngine
{
    public const METHODS = ['manual', 'length', 'area_lw', 'area_lh', 'volume', 'formula'];

    /** The calculations that suit each kind of unit, the usual one first. Counted units take a direct quantity. */
    public const METHODS_BY_TYPE = [
        'length' => ['length', 'formula'],
        'area' => ['area_lw', 'area_lh', 'formula'],
        'volume' => ['volume', 'formula'],
        'count' => [],
        'manual' => [],
    ];

    public const LENGTH_FACTORS = ['mm' => '0.001', 'cm' => '0.01', 'm' => '1', 'in' => '0.0254', 'ft' => '0.3048'];

    /** Units whose size is known, written without dots, spaces or capitals (see unitKey). */
    public const UNIT_FACTORS = [
        'length' => [
            'rft' => '0.3048', 'ft' => '0.3048', 'feet' => '0.3048', 'foot' => '0.3048', 'lft' => '0.3048', 'rnft' => '0.3048',
            'rm' => '1', 'm' => '1', 'rmt' => '1', 'mtr' => '1', 'rmtr' => '1', 'lm' => '1', 'metre' => '1', 'meter' => '1',
            'mm' => '0.001', 'cm' => '0.01', 'in' => '0.0254', 'inch' => '0.0254', 'inches' => '0.0254',
        ],
        'area' => [
            'sqft' => '0.09290304', 'sft' => '0.09290304', 'sqfeet' => '0.09290304', 'ft2' => '0.09290304', 'sqin' => '0.00064516',
            'sqyd' => '0.83612736', 'sqm' => '1', 'sqmt' => '1', 'sqmtr' => '1', 'smt' => '1', 'm2' => '1', 'sqcm' => '0.0001', 'sqmm' => '0.000001',
        ],
        'volume' => [
            'cuft' => '0.028316846592', 'cft' => '0.028316846592', 'ft3' => '0.028316846592',
            'cum' => '1', 'cbm' => '1', 'cumt' => '1', 'm3' => '1',
        ],
    ];

    private const KINDS = [0 => 'a plain number', 1 => 'a length', 2 => 'an area', 3 => 'a volume'];

    private const FIELDS = ['L' => 'Length', 'W' => 'Width', 'H' => 'Height', 'Q' => 'Quantity', 'N' => 'Repeats'];

    /** "Sq. Ft", "sq.ft" and "SQFT" are one unit. */
    public static function unitKey(string $code): string
    {
        return str_replace(['.', ' ', '-', '_'], '', mb_strtolower(trim($code)));
    }

    /** Metres, m² or m³ in one unit, or null when the unit is the studio's own and its size must be typed. */
    public static function knownSize(string $type, string $code): ?string
    {
        return self::UNIT_FACTORS[$type][self::unitKey($code)] ?? null;
    }

    public function measure(array $rows, string $method, array $unit, string $dimensionUnit = 'ft', ?string $formula = null, ?string $customFactor = null, string $multiplier = '1'): array
    {
        if (! in_array($method, self::METHODS, true) || ! isset(self::LENGTH_FACTORS[$dimensionUnit]) || count($rows) < 1 || count($rows) > 100) {
            throw new MeasurementRefused('Choose a calculation formula and a dimension unit from the list, with 1 to 100 measurement rows.', 'method');
        }
        $multiplier = DecimalMath::field($multiplier, '1000', 'Multiplier', 'multiplier');
        if (bccomp($multiplier, '0', 4) === 0) {
            throw new MeasurementRefused('Multiplier: enter a number above 0.', 'multiplier');
        }
        $dimension = match ($unit['measurement_type']) {
            'length' => 1, 'area' => 2, 'volume' => 3, 'count', 'manual' => 0, default => throw new \DomainException('Unsupported unit type.')
        };
        $expected = match ($method) {
            'length' => 1, 'area_lw', 'area_lh' => 2, 'volume' => 3, default => $dimension
        };
        if ($expected !== $dimension) {
            throw new MeasurementRefused($dimension === 0
                ? 'The unit '.$unit['code'].' is counted, not measured by size. Use Direct Quantity.'
                : 'The unit '.$unit['code'].' is '.self::KINDS[$dimension].', but the calculation formula gives '.self::KINDS[$expected].'. Choose another formula or unit.', 'method');
        }
        $factor = $method === 'manual' || $dimension === 0 ? '1' : $this->unitSize($unit, $customFactor);
        $expression = match ($method) {
            'manual' => 'Q*N', 'length' => 'L*N', 'area_lw' => 'L*W*N', 'area_lh' => 'L*H*N', 'volume' => 'L*W*H*N',
            'formula' => trim((string) $formula) === '' ? throw new MeasurementRefused('Custom formula: type a formula, for example L * W * N.', 'formula') : $formula,
        };
        $tokens = $this->tokens($expression);
        $sum = '0';
        $details = [];
        $place = 0;
        foreach ($rows as $index => $row) {
            $place++;
            $at = count($rows) > 1 ? 'Measurement '.$place : null;
            $variables = [];
            foreach (self::FIELDS as $variable => $label) {
                $variables[$variable] = $this->variable($row[$variable] ?? null, $variable, in_array($variable, $tokens, true),
                    ($at === null ? '' : $at.', ').$label, 'rows.'.$index.'.'.$variable, $method, $dimension, $dimensionUnit, $factor);
            }
            [$value, $power] = $this->evaluate($tokens, $variables);
            if ($method !== 'manual' && $power !== $dimension) {
                throw new MeasurementRefused($dimension === 0
                    ? 'Custom formula: '.$unit['code'].' is counted, so the sizes must cancel out, for example L / W * N. Or use Direct Quantity.'
                    : 'Custom formula: it gives '.(self::KINDS[$power] ?? 'a size with too many dimensions').', but the unit '.$unit['code'].' is '.self::KINDS[$dimension].'. Try '.[1 => 'L * N', 2 => 'L * W * N', 3 => 'L * W * H * N'][$dimension].'.', 'formula');
            }
            $quantity = $method === 'manual' ? $value : DecimalMath::divide($value, $factor);
            if (bccomp($quantity, '0', DecimalMath::SCALE) < 0) {
                throw new MeasurementRefused(($at === null ? 'The' : $at.': the').' quantity comes out below 0. Check what the formula takes away.', 'formula');
            }
            DecimalMath::bounded($quantity, '999999999');
            $sum = bcadd($sum, $quantity, DecimalMath::SCALE);
            $details[] = DecimalMath::round($quantity, 4);
        }
        $quantity = DecimalMath::round(DecimalMath::bounded(DecimalMath::multiply($sum, $multiplier), '999999999'), 4);

        return ['quantity' => $quantity, 'row_quantities' => $details, 'unit' => $unit['code'], 'unit_to_si' => $factor, 'dimension_unit' => $dimensionUnit, 'method' => $method, 'multiplier' => $multiplier, 'formula' => $expression];
    }

    private function unitSize(array $unit, ?string $customFactor): string
    {
        $known = self::knownSize($unit['measurement_type'], (string) $unit['code']);
        if ($known !== null) {
            return $known;
        }
        $label = 'Size of 1 '.$unit['code'];
        if ($customFactor === null || trim($customFactor) === '') {
            $si = ['length' => 'metres', 'area' => 'square metres (m²)', 'volume' => 'cubic metres (m³)'][$unit['measurement_type']];
            throw new MeasurementRefused($label.': enter how many '.$si.' one '.$unit['code'].' is.', 'custom_unit_to_si');
        }
        $size = DecimalMath::field($customFactor, '1000000', $label, 'custom_unit_to_si', 12);
        if (bccomp($size, '0', DecimalMath::SCALE) === 0) {
            throw new MeasurementRefused($label.': enter a number above 0.', 'custom_unit_to_si');
        }

        return $size;
    }

    /** @return array{string, int} the value in SI units (as typed for a direct quantity) and its dimension */
    private function variable(mixed $typed, string $variable, bool $used, string $label, string $field, string $method, int $dimension, string $dimensionUnit, string $factor): array
    {
        if ($typed === null || $typed === '') {
            if ($used && $variable !== 'N') {
                throw new MeasurementRefused($label.': enter a number, for example 12.5'.($variable === 'Q' ? '.' : ' or 7\'6".'), $field);
            }
            $typed = $variable === 'N' ? '1' : '0';
        }
        if (in_array($variable, ['L', 'W', 'H'], true)) {
            try {
                $inches = is_string($typed) ? FeetAndInches::inches($typed) : null;
            } catch (\DomainException $error) {
                throw new MeasurementRefused($label.': '.$error->getMessage(), $field);
            }

            return [$inches !== null
                ? DecimalMath::multiply($inches, self::LENGTH_FACTORS['in'])
                : DecimalMath::multiply(DecimalMath::field($typed, '1000000', $label, $field), self::LENGTH_FACTORS[$dimensionUnit]), 1];
        }
        $value = DecimalMath::field($typed, $variable === 'Q' ? '999999999' : '1000000', $label, $field);
        if ($method === 'manual' || $variable === 'N') {
            return [$value, 0];
        }

        // In a formula Q is an amount in the catalogue unit, such as an opening to take away.
        return [DecimalMath::multiply($value, $factor), $dimension];
    }

    /** @return list<string> */
    private function tokens(string $formula): array
    {
        $text = strtoupper(strtr($formula, ['×' => '*', '÷' => '/', '−' => '-', '–' => '-', '²' => '^2', '³' => '^3', '[' => '(', ']' => ')']));
        $text = str_replace('X', '*', $text);
        if (strlen($text) > 160 || preg_match('/\A[0-9.LWHQN+*\/()^\-\s]+\z/', $text) !== 1) {
            throw new MeasurementRefused('Custom formula: use only L, W, H, Q, N, numbers, brackets and + - * /.', 'formula');
        }
        preg_match_all('/[0-9]+(?:\.[0-9]+)?|\S/', $text, $matches);
        if (count($matches[0]) > 80) {
            throw new MeasurementRefused('Custom formula: it is too long. Use another measurement row instead.', 'formula');
        }

        return $matches[0];
    }

    /** @return array{string, int} */
    private function evaluate(array $tokens, array $variables): array
    {
        $index = 0;
        $value = $this->expression($tokens, $index, $variables, 0);
        if ($index !== count($tokens)) {
            $this->unexpected($tokens[$index]);
        }

        return $value;
    }

    private function expression(array $tokens, int &$index, array $variables, int $depth): array
    {
        $left = $this->term($tokens, $index, $variables, $depth);
        while (in_array($tokens[$index] ?? '', ['+', '-'], true)) {
            $operator = $tokens[$index++];
            $right = $this->term($tokens, $index, $variables, $depth);
            if ($left[1] !== $right[1]) {
                throw new MeasurementRefused(($left[1] === 0 || $right[1] === 0)
                    ? 'Custom formula: a plain number cannot be '.($operator === '+' ? 'added to' : 'taken from').' '.(self::KINDS[max($left[1], $right[1])] ?? 'a size').'. Use Q for it, for example L * W '.$operator.' Q, and type the number in Quantity.'
                    : 'Custom formula: '.(self::KINDS[$left[1]] ?? 'a size').' and '.(self::KINDS[$right[1]] ?? 'a size').' cannot be '.($operator === '+' ? 'added.' : 'subtracted.'), 'formula');
            }
            $left[0] = $operator === '+' ? bcadd($left[0], $right[0], DecimalMath::SCALE) : bcsub($left[0], $right[0], DecimalMath::SCALE);
        }

        return $left;
    }

    /** Multiplication and division; "2L" and "2(L+W)" multiply without a sign. */
    private function term(array $tokens, int &$index, array $variables, int $depth): array
    {
        $left = $this->power($tokens, $index, $variables, $depth);
        while (true) {
            $next = $tokens[$index] ?? '';
            $implied = $next === '(' || isset($variables[$next]);
            if (! $implied && ! in_array($next, ['*', '/'], true)) {
                return $left;
            }
            $index += $implied ? 0 : 1;
            $right = $this->power($tokens, $index, $variables, $depth);
            if ($next === '/' && bccomp($right[0], '0', DecimalMath::SCALE) === 0) {
                throw new MeasurementRefused('Custom formula: it divides by zero.', 'formula');
            }
            $left = $next === '/'
                ? [DecimalMath::divide($left[0], $right[0]), $left[1] - $right[1]]
                : [DecimalMath::multiply($left[0], $right[0]), $left[1] + $right[1]];
        }
    }

    /** L^2 or L^3. */
    private function power(array $tokens, int &$index, array $variables, int $depth): array
    {
        $base = $this->factor($tokens, $index, $variables, $depth);
        if (($tokens[$index] ?? '') !== '^') {
            return $base;
        }
        $times = $tokens[++$index] ?? '';
        if (! in_array($times, ['2', '3'], true)) {
            throw new MeasurementRefused('Custom formula: only ^2 and ^3 can be used.', 'formula');
        }
        $index++;
        $value = $base[0];
        for ($step = 1; $step < (int) $times; $step++) {
            $value = DecimalMath::multiply($value, $base[0]);
        }

        return [$value, $base[1] * (int) $times];
    }

    private function factor(array $tokens, int &$index, array $variables, int $depth): array
    {
        if ($depth > 12) {
            throw new MeasurementRefused('Custom formula: too many brackets inside each other.', 'formula');
        }
        $token = $tokens[$index++] ?? '';
        if ($token === '(') {
            $value = $this->expression($tokens, $index, $variables, $depth + 1);
            if (($tokens[$index++] ?? '') !== ')') {
                throw new MeasurementRefused('Custom formula: a closing bracket is missing.', 'formula');
            }

            return $value;
        }
        if ($token === '-' || $token === '+') {
            $value = $this->factor($tokens, $index, $variables, $depth + 1);

            return [$token === '-' ? bcsub('0', $value[0], DecimalMath::SCALE) : $value[0], $value[1]];
        }
        if (isset($variables[$token])) {
            return $variables[$token];
        }
        if (preg_match('/\A[0-9]/', $token) !== 1) {
            $this->unexpected($token);
        }

        return [DecimalMath::field($token, '1000000', 'Custom formula, number '.$token, 'formula'), 0];
    }

    private function unexpected(string $token): never
    {
        throw new MeasurementRefused($token === '' ? 'Custom formula: it is not finished.' : 'Custom formula: check it near "'.$token.'".', 'formula');
    }
}
