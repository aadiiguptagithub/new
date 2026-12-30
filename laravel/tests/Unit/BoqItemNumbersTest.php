<?php

// BOQ item form · numbers, sizes, formulas and the price, as a member types them.

use App\Domain\Boq\BoqCatalogueService;
use App\Domain\Boq\CostingEngine;
use App\Domain\Boq\FeetAndInches;
use App\Domain\Boq\MeasurementEngine;
use App\Domain\Boq\MeasurementRefused;
use App\Support\GroupedNumber;

/** @return array{code: string, measurement_type: string} */
function itemUnit(string $code): array
{
    $types = ['sqft' => 'area', 'sqm' => 'area', 'slab' => 'area', 'rft' => 'length', 'r.m' => 'length', 'cu.ft' => 'volume', 'nos' => 'count', 'ls' => 'manual'];

    return ['code' => $code, 'measurement_type' => $types[$code]];
}

/** Quantity of one row, or the field and message the form shows. */
function itemQuantity(array $row, string $method, string $unit = 'sqft', ?string $formula = null, string $dimension = 'ft', ?string $size = null, string $multiplier = '1'): string
{
    try {
        return (new MeasurementEngine)->measure([$row], $method, itemUnit($unit), $dimension, $formula, $size, $multiplier)['quantity'];
    } catch (MeasurementRefused $refused) {
        return $refused->field.': '.$refused->getMessage();
    }
}

// ---------------------------------------------------------------- typed numbers

it('reads a number however it is usually typed', function (string $typed, string $read): void {
    expect(GroupedNumber::plain($typed))->toBe($read);
})->with([
    ['.5', '0.5'], ['0.5', '0.5'], ['05', '5'], ['5.', '5'], ['00', '0'], ['007.50', '7.50'], [' 12 ', '12'], ['₹1450', '1450'], ['₹ 1,450.50', '1450.50'],
    ['Rs. 1,45,000', '145000'], ['INR 900', '900'], ['1450/-', '1450'], ['1,450 /-', '1450'], ['0', '0'], ['0.0', '0.0'],
]);

it('leaves anything unclear as it was typed, so it is refused and not guessed', function (string $typed): void {
    expect(GroupedNumber::plain($typed))->toBe($typed);
})->with(['1,5', '1.2.3', '12 5', '-5', '+5', '1e3', '5%', 'abc', '', '.', '1,45', '1..5', '5 sqft']);

it('reads a percent sign only in a percentage field', function (): void {
    $input = ['material_rate' => '20%', 'measurement' => ['tax_percent' => '18%', 'markup_percent' => ' 20 % ', 'discount_percent' => '.5%', 'multiplier' => '2%']];
    $read = GroupedNumber::in($input, ['material_rate', 'measurement.tax_percent', 'measurement.markup_percent', 'measurement.discount_percent', 'measurement.multiplier']);
    expect($read)->toBe(['material_rate' => '20%', 'measurement' => ['tax_percent' => '18', 'markup_percent' => '20', 'discount_percent' => '0.5', 'multiplier' => '2%']]);
});

// ---------------------------------------------------------------- feet and inches

it('reads feet and inches', function (string $typed, string $inches): void {
    expect(FeetAndInches::inches($typed))->not->toBeNull()->and(bccomp((string) FeetAndInches::inches($typed), $inches, 5))->toBe(0);
})->with([
    ['7\'6"', '90'], ["7'", '84'], ["7' 6", '90'], ["7'-6\"", '90'], ['7 ft 6 in', '90'], ['7ft', '84'], ['7 feet 6 inches', '90'], ['6"', '6'], ['6 in', '6'],
    ['7\' 6 1/2"', '90.5'], ['7’6”', '90'], ['7′6″', '90'], ['6½"', '6.5'], ['7\'0"', '84'], ['7\'11"', '95'], ["7.5'", '90'], ["7'6''", '90'], ['3 3/4"', '3.75'], ['0\'6"', '6'],
]);

it('does not take other text for feet and inches', function (string $typed): void {
    expect(FeetAndInches::inches($typed))->toBeNull();
})->with(['7.5', '12', '', 'abc', '7\'6"5', '6 1/3"', '6 5/4"', '\'6"', '7-6']);

it('refuses 12 inches or more after the feet', function (string $typed): void {
    expect(fn () => FeetAndInches::inches($typed))->toThrow(DomainException::class, 'below 12');
})->with(['7\'12"', '7\'15"', '7 ft 12.5 in']);

it('measures the same wall in any way it is written', function (string $length, string $dimension, string $quantity): void {
    expect(itemQuantity(['L' => $length, 'W' => $length], 'area_lw', 'sqft', dimension: $dimension))->toBe($quantity);
})->with([
    'feet' => ['10', 'ft', '100.0000'], 'inches' => ['120', 'in', '100.0000'], 'metres' => ['3.048', 'm', '100.0000'], 'centimetres' => ['304.8', 'cm', '100.0000'],
    'millimetres' => ['3048', 'mm', '100.0000'], 'feet and inches' => ['10\'0"', 'ft', '100.0000'], 'feet and inches in a millimetre row' => ['10\'0"', 'mm', '100.0000'],
    'half feet' => ['7\'6"', 'ft', '56.2500'],
]);

// ---------------------------------------------------------------- which calculation suits which unit

it('allows for each kind of unit only the calculations that give that kind', function (string $unit, array $allowed): void {
    $row = ['L' => '2', 'W' => '3', 'H' => '4', 'Q' => '5', 'N' => '1'];
    $given = array_values(array_filter(['length', 'area_lw', 'area_lh', 'volume'], fn (string $method): bool => preg_match('/\A[\d.]+\z/', itemQuantity($row, $method, $unit)) === 1));
    $offered = MeasurementEngine::METHODS_BY_TYPE[itemUnit($unit)['measurement_type']];
    expect($given)->toBe($allowed)->and(array_values(array_diff($offered, ['formula'])))->toBe($allowed)
        ->and(in_array('formula', $offered, true))->toBe($allowed !== [])
        ->and(itemQuantity(['Q' => '5'], 'manual', $unit))->toBe('5.0000');
})->with([
    ['sqft', ['area_lw', 'area_lh']], ['sqm', ['area_lw', 'area_lh']], ['rft', ['length']], ['r.m', ['length']], ['cu.ft', ['volume']], ['nos', []], ['ls', []],
]);

it('knows the size of a unit however its code is written', function (string $type, string $code, string $size): void {
    expect(MeasurementEngine::knownSize($type, $code))->toBe($size);
})->with([
    ['area', 'sqft', '0.09290304'], ['area', 'Sq.Ft', '0.09290304'], ['area', 'sq ft', '0.09290304'], ['area', 'SFT', '0.09290304'], ['area', 'sq.ft.', '0.09290304'], ['area', 'sq-ft', '0.09290304'],
    ['area', 'sqm', '1'], ['area', 'Sq. Mtr.', '1'], ['area', 'sq.yd', '0.83612736'], ['length', 'rft', '0.3048'], ['length', 'R.Ft', '0.3048'], ['length', 'r.m', '1'], ['length', 'RMT', '1'],
    ['length', 'mm', '0.001'], ['volume', 'cu.ft', '0.028316846592'], ['volume', 'CFT', '0.028316846592'], ['volume', 'cum', '1'],
]);

it('gives every standard unit of the form a size or a direct quantity', function (): void {
    foreach (BoqCatalogueService::ITEM_FORM_UNITS as $code) {
        $unit = BoqCatalogueService::standardUnit($code);
        expect($unit)->not->toBeNull();
        $sized = MeasurementEngine::METHODS_BY_TYPE[$unit['measurement_type']] !== [];
        expect(MeasurementEngine::knownSize($unit['measurement_type'], $unit['code']) !== null)->toBe($sized, $code);
    }
    expect(BoqCatalogueService::standardUnit('furlong'))->toBeNull();
});

it('asks for the size of a unit only the studio knows', function (?string $size, string $answer): void {
    expect(itemQuantity(['L' => '10', 'W' => '6'], 'area_lw', 'slab', size: $size))->toBe($answer);
})->with([
    'typed' => ['5.574', '1.0000'],
    'empty' => ['', 'custom_unit_to_si: Size of 1 slab: enter how many square metres (m²) one slab is.'],
    'missing' => [null, 'custom_unit_to_si: Size of 1 slab: enter how many square metres (m²) one slab is.'],
    'zero' => ['0', 'custom_unit_to_si: Size of 1 slab: enter a number above 0.'],
    'words' => ['big', 'custom_unit_to_si: Size of 1 slab: enter a number of 0 or more, for example 12.5.'],
]);

it('does not ask the size when the quantity is typed directly', function (): void {
    expect(itemQuantity(['Q' => '3'], 'manual', 'slab'))->toBe('3.0000');
});

// ---------------------------------------------------------------- formulas

it('works out a formula the way it is written on paper', function (string $formula, string $quantity): void {
    expect(itemQuantity(['L' => '10', 'W' => '4', 'H' => '3', 'Q' => '5', 'N' => '2'], 'formula', 'sqft', $formula))->toBe($quantity);
})->with([
    ['L * W', '40.0000'], ['L*W*N', '80.0000'], ['L x W', '40.0000'], ['L X W x N', '80.0000'], ['L × W', '40.0000'], ['l*w', '40.0000'], ['LW', '40.0000'], ['2LW', '80.0000'], ['2(L*H + W*H)', '84.0000'],
    ['2(L+W)H', '84.0000'], ['L^2', '100.0000'], ['L²', '100.0000'], ['(L*W)/2', '20.0000'], ['L*W ÷ 2', '20.0000'], ['L * W - Q', '35.0000'], ['L*W – Q', '35.0000'], ['L*H + W*H', '42.0000'],
    ['[L+W]*H', '42.0000'], ['L*W*1.1', '44.0000'], ['L*(W+H)', '70.0000'], ['3.14*W^2', '50.2400'], ['L*W*H/H', '40.0000'], ['Q*N', '10.0000'],
]);

it('says what is wrong with a formula', function (string $formula, string $message, string $unit = 'sqft'): void {
    expect(itemQuantity(['L' => '10', 'W' => '4', 'H' => '3', 'Q' => '5', 'N' => '2'], 'formula', $unit, $formula))->toStartWith('formula: ')->toContain($message);
})->with([
    ['', 'type a formula'], ['  ', 'type a formula'], ['L*', 'not finished'], ['*L', 'near "*"'], ['L**W', 'near "*"'], ['(L*W', 'closing bracket'], ['L*W)', 'near ")"'], ['L*Z', 'use only L, W, H, Q, N'],
    ['L*W;', 'use only'], ['L', 'gives a length, but the unit sqft is an area'], ['L*W*H', 'gives a volume'], ['L*W - 5', 'a plain number cannot be taken from an area. Use Q'], ['L*W + 5', 'cannot be added to an area'],
    ['L*W - L', 'an area and a length cannot be subtracted'], ['L^4', 'only ^2 and ^3'], ['L*W/(N-N)', 'divides by zero'], ['Q - L*W', 'below 0'], ['L*W', 'is counted, so the sizes must cancel out', 'nos'],
    ['1..5*L*W', 'near "."'], [str_repeat('(', 14).'L*W'.str_repeat(')', 14), 'too many brackets'],
]);

it('names the box that is empty or wrong', function (array $row, string $method, string $answer): void {
    expect(itemQuantity($row, $method, $method === 'length' ? 'rft' : 'sqft', 'L*W-Q'))->toBe($answer);
})->with([
    [['L' => '', 'W' => '2'], 'area_lw', 'rows.0.L: Length: enter a number, for example 12.5 or 7\'6".'],
    [['L' => '2'], 'area_lw', 'rows.0.W: Width: enter a number, for example 12.5 or 7\'6".'],
    [['L' => '2'], 'area_lh', 'rows.0.H: Height: enter a number, for example 12.5 or 7\'6".'],
    [[], 'length', 'rows.0.L: Length: enter a number, for example 12.5 or 7\'6".'],
    [['Q' => ''], 'manual', 'rows.0.Q: Quantity: enter a number, for example 12.5.'],
    [['Q' => 'ten'], 'manual', 'rows.0.Q: Quantity: enter a number of 0 or more, for example 12.5.'],
    [['Q' => '-4'], 'manual', 'rows.0.Q: Quantity: enter a number of 0 or more, for example 12.5.'],
    [['Q' => '1.23456'], 'manual', 'rows.0.Q: Quantity: use up to 4 decimals.'],
    [['Q' => '9999999999'], 'manual', 'rows.0.Q: Quantity: the largest allowed is 999999999.'],
    [['L' => '7\'14"', 'W' => '2'], 'area_lw', 'rows.0.L: Length: write inches below 12 after the feet, for example 7\'6".'],
    [['L' => '10', 'W' => '10'], 'formula', 'rows.0.Q: Quantity: enter a number, for example 12.5.'],
]);

it('names the row when there are several', function (): void {
    expect(fn () => (new MeasurementEngine)->measure([['L' => '1', 'W' => '1'], ['L' => '1', 'W' => '']], 'area_lw', itemUnit('sqft')))
        ->toThrow(MeasurementRefused::class, 'Measurement 2, Width: enter a number');
});

// ---------------------------------------------------------------- the price

/** @return array<string, mixed> */
function itemCost(string $quantity, int $material, int $labour, string $markup = '0', array $more = []): array
{
    return (new CostingEngine(new MeasurementEngine))->calculate($more + ['method' => 'manual', 'rows' => [['Q' => $quantity]], 'markup_percent' => $markup],
        itemUnit('sqft'), ['material_rate_minor' => $material, 'labour_rate_minor' => $labour]);
}

it('makes the amount exactly the shown rate × the quantity', function (string $quantity, int $material, int $labour, string $markup, int $rate, int $amount): void {
    $cost = itemCost($quantity, $material, $labour, $markup);
    expect($cost['unit_selling_rate_minor'])->toBe($rate)->and($cost['subtotal_minor'])->toBe($amount);
})->with([
    'the case from the audit' => ['12.5', 100000, 39007, '20', 166808, 2085100],
    'whole rupees' => ['24', 95000, 20000, '20', 138000, 3312000],
    'a third of a rupee' => ['3', 100, 0, '33.33', 133, 399],
    'half a paisa goes up' => ['7', 101, 0, '50', 152, 1064],
    'a tiny quantity' => ['0.0050', 100, 0, '0', 100, 1],
    'no rate' => ['5', 0, 0, '20', 0, 0],
]);

it('keeps rate × quantity = amount for hundreds of odd prices', function (): void {
    mt_srand(52);
    foreach (range(1, 400) as $try) {
        $quantity = bcdiv((string) mt_rand(1, 5_000_000), '10000', 4);
        $cost = itemCost($quantity, mt_rand(0, 900_000), mt_rand(0, 300_000), bcdiv((string) mt_rand(0, 20_000), '100', 2),
            ['waste_percent' => (string) mt_rand(0, 20), 'billable_waste' => $try % 2 === 0, 'discount_percent' => (string) mt_rand(0, 100), 'tax_percent' => '18']);
        $product = bcmul((string) $cost['unit_selling_rate_minor'], $cost['billable_quantity'], 4);
        expect($cost['subtotal_minor'])->toBe((int) bcadd($product, '0.5', 0), $quantity)
            ->and($cost['taxable_minor'])->toBe($cost['subtotal_minor'] - $cost['discount_minor'])
            ->and($cost['total_minor'])->toBe($cost['taxable_minor'] + $cost['tax_minor']);
    }
});

it('shows the rate of a line that was costed before the rate was kept', function (array $amounts, string $quantity, ?int $rate): void {
    expect(CostingEngine::unitRate($amounts, $quantity))->toBe($rate);
})->with([
    'kept' => [['unit_selling_rate_minor' => 166808, 'subtotal_minor' => 2085100], '12.5000', 166808],
    'older line, worked back' => [['subtotal_minor' => 2085094], '12.5000', 166808],
    'older line, half up' => [['subtotal_minor' => 5], '2.0000', 3],
    'older line without quantity' => [['subtotal_minor' => 0], '0.0000', null],
    'free' => [['unit_selling_rate_minor' => 0, 'subtotal_minor' => 0], '4.0000', 0],
]);

it('names the percentage that is out of range', function (string $key, string $value, string $message): void {
    expect(fn () => itemCost('1', 100, 0, '0', [$key => $value]))->toThrow(MeasurementRefused::class, $message);
})->with([
    ['waste_percent', '51', 'Material wastage (%): the largest allowed is 50.'], ['discount_percent', '101', 'Discount (%): the largest allowed is 100.'],
    ['tax_percent', 'x', 'GST (%): enter a number of 0 or more'], ['tax_percent', '-1', 'GST (%): enter a number of 0 or more'],
]);
