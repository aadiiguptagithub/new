<?php

use App\Domain\Boq\CostingEngine;
use App\Domain\Boq\MeasurementEngine;

test('D4-D independent golden costs apply waste, billable waste, markup, discount and tax in declared order', function (bool $billable, array $expected) {
    $engine = new CostingEngine(new MeasurementEngine);
    $result = $engine->calculate(['method' => 'manual', 'rows' => [['Q' => '10']], 'waste_percent' => '10', 'billable_waste' => $billable,
        'markup_percent' => '25', 'discount_percent' => '10', 'tax_percent' => '18'], ['code' => 'nos', 'measurement_type' => 'count'], ['material_rate_minor' => 10000, 'labour_rate_minor' => 2000]);
    foreach ($expected as $key => $value) {
        expect($result[$key])->toBe($value);
    }
    expect($result['cost_minor'])->toBe(130000)->and($result['consumption_quantity'])->toBe('11.0000');
})->with([
    'nonbillable waste' => [false, ['subtotal_minor' => 150000, 'discount_minor' => 15000, 'taxable_minor' => 135000, 'tax_minor' => 24300, 'total_minor' => 159300, 'margin_minor' => 5000]],
    'billable waste' => [true, ['subtotal_minor' => 165000, 'discount_minor' => 16500, 'taxable_minor' => 148500, 'tax_minor' => 26730, 'total_minor' => 175230, 'margin_minor' => 18500]],
]);

test('D4-D paise ties, full discounts and zero quantities have exact conserved totals', function () {
    $engine = new CostingEngine(new MeasurementEngine);
    $input = ['method' => 'manual', 'rows' => [['Q' => '0.0050']], 'discount_percent' => '50'];
    $unit = ['code' => 'nos', 'measurement_type' => 'count'];
    $rates = ['material_rate_minor' => 100, 'labour_rate_minor' => 0];
    $result = $engine->calculate($input, $unit, $rates);
    expect($result['material_cost_minor'])->toBe(1)->and($result['subtotal_minor'])->toBe(1)->and($result['discount_minor'])->toBe(1)
        ->and($result['total_minor'])->toBe(0)->and($result['margin_minor'])->toBe(-1);
    $zero = $engine->calculate(array_replace($input, ['rows' => [['Q' => '0']], 'waste_percent' => '50', 'tax_percent' => '100']), $unit, $rates);
    expect($zero['total_minor'])->toBe(0)->and($zero['cost_minor'])->toBe(0);
});

test('D4-D out-of-range costing inputs and total overflow are rejected', function (array $changed) {
    expect(fn () => (new CostingEngine(new MeasurementEngine))->calculate(array_replace(['method' => 'manual', 'rows' => [['Q' => '1']]], $changed),
        ['code' => 'nos', 'measurement_type' => 'count'], ['material_rate_minor' => 99999999999999, 'labour_rate_minor' => 0]))->toThrow(DomainException::class);
})->with([[['waste_percent' => '50.0001']], [['markup_percent' => '1000.1']], [['discount_percent' => '100.01']], [['tax_percent' => '-1']], [['rows' => [['Q' => '2']]]], [['markup_percent' => 1.1]]]);
