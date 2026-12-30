<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

test('D4-F concurrent MySQL quote numbering stays unique and identical retries converge', function () {
    expect(DB::connection()->getDatabaseName())->toEndWith('_test');
    $filename = 'd4d-browser-client-reference-'.strtolower((string) Str::ulid()).'.json';
    $environment = ['APP_ENV' => 'testing', 'BOQ_CALCULATION_FIXTURE' => $filename, 'QUOTATION_FIXTURE' => '1'];
    $setup = new Process([PHP_BINARY, 'tests/Support/client-reference-fixture.php', 'setup'], base_path(), $environment);
    $workers = [];
    try {
        $setup->mustRun();
        expect($setup->getOutput())->toBe('Client fixture ready');
        $fixture = json_decode(file_get_contents(base_path('../.tools/'.$filename)), true, flags: JSON_THROW_ON_ERROR);
        foreach ([true, false] as $sameKey) {
            $key = (string) Str::uuid();
            $workers = [];
            for ($index = 0; $index < 2; $index++) {
                $workers[] = $process = new Process([PHP_BINARY, 'tests/Support/boq-quotation-worker.php', (string) $fixture['tenant_id'], (string) $fixture['user_id'], $fixture['version'], json_encode(['request_key' => $sameKey ? $key : (string) Str::uuid(), 'version' => $fixture['version']], JSON_THROW_ON_ERROR)], base_path(), ['APP_ENV' => 'testing']);
                $process->start();
            }
            $responses = [];
            foreach ($workers as $process) {
                $process->wait();
                expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
                $responses[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }
            if ($sameKey) {
                expect($responses[0]['quotation'])->toBe($responses[1]['quotation']);
            } else {
                expect($responses[0]['number'])->not->toBe($responses[1]['number']);
            }
        }
        $quotes = DB::table('boq_quotations')->where('tenant_id', $fixture['tenant_id']);
        expect($quotes->count())->toBe(3)->and($quotes->distinct()->count('number'))->toBe(3);
    } finally {
        foreach ($workers as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
        if (is_file(base_path('../.tools/'.$filename))) {
            $cleanup = new Process([PHP_BINARY, 'tests/Support/client-reference-fixture.php', 'cleanup'], base_path(), $environment);
            $cleanup->mustRun();
            expect($cleanup->getOutput())->toBe('Client fixture cleanup passed');
        }
    }
});
