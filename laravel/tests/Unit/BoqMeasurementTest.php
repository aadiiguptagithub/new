<?php

use App\Domain\Boq\DecimalMath;
use App\Domain\Boq\MeasurementEngine;

test('D4-C independent measurements cover methods, exact unit conversion and multiple rows', function (string $method, array $row, array $unit, string $inputUnit, string $quantity) {
    $result = (new MeasurementEngine)->measure([$row], $method, $unit, $inputUnit);
    expect($result['quantity'])->toBe($quantity);
})->with([
    'manual custom count' => ['manual', ['Q' => '2.125', 'N' => '2'], ['code' => 'set', 'measurement_type' => 'count'], 'ft', '4.2500'],
    'running feet' => ['length', ['L' => '12.5'], ['code' => 'rft', 'measurement_type' => 'length'], 'ft', '12.5000'],
    'length width' => ['area_lw', ['L' => '10', 'W' => '12'], ['code' => 'sqft', 'measurement_type' => 'area'], 'ft', '120.0000'],
    'length height' => ['area_lh', ['L' => '2.5', 'H' => '3'], ['code' => 'sqm', 'measurement_type' => 'area'], 'm', '7.5000'],
    'volume' => ['volume', ['L' => '2', 'W' => '3', 'H' => '4'], ['code' => 'cuft', 'measurement_type' => 'volume'], 'ft', '24.0000'],
    'millimetres to sqm' => ['area_lw', ['L' => '1000', 'W' => '2000'], ['code' => 'sqm', 'measurement_type' => 'area'], 'mm', '2.0000'],
    'inches to feet' => ['length', ['L' => '18'], ['code' => 'rft', 'measurement_type' => 'length'], 'in', '1.5000'],
    'feet to metric volume' => ['volume', ['L' => '1', 'W' => '1', 'H' => '1'], ['code' => 'cum', 'measurement_type' => 'volume'], 'ft', '0.0283'],
    'zero dimension' => ['area_lw', ['L' => '0', 'W' => '5'], ['code' => 'sqft', 'measurement_type' => 'area'], 'ft', '0.0000'],
]);

test('D4-C typed formula handles dimensions, precedence, deductions and custom units', function () {
    $engine = new MeasurementEngine;
    $unit = ['code' => 'sqm', 'measurement_type' => 'area'];
    expect($engine->measure([['L' => '3', 'W' => '4', 'Q' => '2']], 'formula', $unit, 'm', '(L*W-Q)*2')['quantity'])->toBe('20.0000');
    expect($engine->measure([['L' => '3', 'W' => '4'], ['L' => '2', 'W' => '5']], 'area_lw', $unit, 'm', multiplier: '1.5')['quantity'])->toBe('33.0000');
    expect($engine->measure([['L' => '4', 'W' => '6']], 'area_lw', ['code' => 'panel', 'measurement_type' => 'area'], 'm', customFactor: '2')['quantity'])->toBe('12.0000');
    expect($engine->measure([['Q' => '1']], 'manual', ['code' => 'lot', 'measurement_type' => 'manual'])['quantity'])->toBe('1.0000');
});

test('D4-C rejects untrusted formulas and dimensional mistakes', function (string $formula) {
    expect(fn () => (new MeasurementEngine)->measure([['L' => '2', 'W' => '3', 'Q' => '7']], 'formula', ['code' => 'sqm', 'measurement_type' => 'area'], 'm', $formula))->toThrow(DomainException::class);
})->with(['phpinfo()', 'L**2', 'L+W', 'L*W/(N-N)', 'L*W-Q', 'L*W;exit', 'L*W+1', '((L*W)', 'L..2', 'L*W,'.str_repeat('(', 30), '1e3']);

test('D4-C rejects negative, float, overflow and excess precision inputs', function (mixed $value) {
    expect(fn () => (new MeasurementEngine)->measure([['Q' => $value]], 'manual', ['code' => 'nos', 'measurement_type' => 'count']))->toThrow(DomainException::class);
})->with(['-1', 1.1, '99999999999999999', '1.12345', 'NaN', '1e3']);

test('D4-C rounding is decimal half up including negative ties and capacity errors', function () {
    expect(DecimalMath::round('1.005', 2))->toBe('1.01')->and(DecimalMath::round('-1.005', 2))->toBe('-1.01');
    $engine = new MeasurementEngine;
    expect(fn () => $engine->measure([['L' => '2']], 'length', ['code' => 'sqft', 'measurement_type' => 'area']))->toThrow(DomainException::class);
    expect(fn () => $engine->measure([['Q' => '2']], 'manual', ['code' => 'nos', 'measurement_type' => 'count'], multiplier: '0'))->toThrow(DomainException::class);
    expect(fn () => $engine->measure([['L' => '2']], 'length', ['code' => 'custom', 'measurement_type' => 'length']))->toThrow(DomainException::class);
    expect(fn () => $engine->measure([['L' => '1000000', 'W' => '1000000']], 'area_lw', ['code' => 'sqm', 'measurement_type' => 'area'], 'm'))->toThrow(DomainException::class);
});
