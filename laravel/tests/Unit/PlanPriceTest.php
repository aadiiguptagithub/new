<?php

use App\Domain\Entitlements\PlanPrice;

test('S02 prices convert decimal strings to exact integer minor units', function (string $input, int $expected) {
    expect(PlanPrice::minor($input))->toBe($expected);
})->with([['0', 0], ['0.01', 1], ['1.2', 120], ['1299.95', 129995], ['00001.20', 120], ['9999999.99', 999999999]]);

test('S02 prices reject invalid or out-of-range decimal input', function (string $input) {
    expect(fn () => PlanPrice::minor($input))->toThrow(InvalidArgumentException::class);
})->with(['', '-1', '+1', '1e3', '1,000', '.50', '1.', '1.234', '10000000', ' 1.00', 'NaN']);

test('S02 price display preserves cents without floating point rounding', function () {
    expect(PlanPrice::format(1))->toBe('0.01');
    expect(PlanPrice::format(129995))->toBe('1,299.95');
    expect(PlanPrice::format(999999999))->toBe('9,999,999.99');
});
