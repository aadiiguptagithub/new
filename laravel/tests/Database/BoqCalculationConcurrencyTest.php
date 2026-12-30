<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

test('D4-D two MySQL processes replay one calculation and reject one stale parallel edit', function () {
    expect(DB::connection()->getDatabaseName())->toEndWith('_test');
    $filename = 'd4d-race-'.strtolower((string) Str::ulid()).'.json';
    $environment = ['APP_ENV' => 'testing', 'BOQ_CALCULATION_FIXTURE' => $filename];
    $setup = new Process([PHP_BINARY, 'tests/Support/boq-calculation-browser-fixture.php'], base_path(), $environment);
    $setup->mustRun();
    expect($setup->getOutput())->toBe('Isolated fixture ready');
    $fixture = json_decode(file_get_contents(base_path('../.tools/'.$filename)), true, flags: JSON_THROW_ON_ERROR);
    $workers = [];
    try {
        foreach ([3, 4] as $revision) {
            $key = (string) Str::uuid();
            $workers = [];
            for ($i = 0; $i < 2; $i++) {
                $payload = ['revision' => $revision, 'request_key' => $revision === 3 ? $key : (string) Str::uuid(), 'method' => 'manual', 'rows' => [['Q' => '1']]];
                $workers[] = $worker = new Process([PHP_BINARY, 'tests/Support/boq-calculation-worker.php', (string) $fixture['tenant_id'], (string) $fixture['user_id'], $fixture['scope'], $fixture['line'], json_encode($payload, JSON_THROW_ON_ERROR)], base_path(), ['APP_ENV' => 'testing']);
                $worker->start();
            }
            $results = [];
            foreach ($workers as $worker) {
                $worker->wait();
                expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());
                $results[] = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }
            if ($revision === 3) {
                expect($results[0]['calculation'])->toBe($results[1]['calculation']);
            } else {
                expect(count(array_filter($results, fn ($result) => $result['conflict'] ?? false)))->toBe(1);
            }
        }
        expect(DB::table('boq_line_calculations')->where('tenant_id', $fixture['tenant_id'])->count())->toBe(2);
    } finally {
        foreach ($workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop();
            }
        }
        (new Process([PHP_BINARY, 'tests/Support/boq-calculation-browser-fixture.php', 'cleanup'], base_path(), $environment))->mustRun();
    }
});
