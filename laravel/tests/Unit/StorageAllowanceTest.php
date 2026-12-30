<?php

use App\Domain\Entitlements\StorageAllowance;

test('storage GB converts to exact bytes without floating point', function (string $input, int $bytes) {
    expect(StorageAllowance::bytes($input))->toBe($bytes);
    expect(StorageAllowance::bytes(StorageAllowance::gigabytes($bytes)))->toBe($bytes);
})->with([['0', 0], ['1', 1000000000], ['1.5', 1500000000], ['0.000000001', 1], ['1099.511627776', 1099511627776]]);

test('storage conversion rejects malformed or overflowing allowances', function (string $input) {
    expect(fn () => StorageAllowance::bytes($input))->toThrow(InvalidArgumentException::class);
})->with(['-1', '1e3', '1.0000000001', '1100', 'NaN']);
