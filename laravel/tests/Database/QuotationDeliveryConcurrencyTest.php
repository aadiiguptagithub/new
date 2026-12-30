<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

test('D4-G concurrent delivery retries converge and pending/storage caps hold across independent PHP processes', function () {
    expect(DB::connection()->getDatabaseName())->toEndWith('_test');
    $filename = 'd4d-browser-client-reference-'.strtolower((string) Str::ulid()).'.json';
    $environment = ['APP_ENV' => 'testing', 'BOQ_CALCULATION_FIXTURE' => $filename, 'QUOTATION_FIXTURE' => '1'];
    $workers = [];
    try {
        $setup = new Process([PHP_BINARY, 'tests/Support/client-reference-fixture.php', 'setup'], base_path(), $environment);
        $setup->mustRun();
        $fixture = json_decode(file_get_contents(base_path('../.tools/'.$filename)), true, flags: JSON_THROW_ON_ERROR);
        $create = new Process([PHP_BINARY, 'tests/Support/boq-quotation-worker.php', (string) $fixture['tenant_id'], (string) $fixture['user_id'], $fixture['version'], json_encode(['request_key' => (string) Str::uuid()], JSON_THROW_ON_ERROR)], base_path(), ['APP_ENV' => 'testing']);
        $create->mustRun();
        $quote = json_decode($create->getOutput(), true, flags: JSON_THROW_ON_ERROR)['quotation'];
        $run = function (array $keys) use ($fixture, $quote, &$workers): array {
            $workers = [];
            foreach ($keys as $key) {
                $workers[] = $worker = new Process([PHP_BINARY, 'tests/Support/quotation-delivery-worker.php', (string) $fixture['tenant_id'], (string) $fixture['user_id'], $quote, $key], base_path(), ['APP_ENV' => 'testing']);
                $worker->start();
            }
            $results = [];
            foreach ($workers as $worker) {
                $worker->wait();
                expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());
                $results[] = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }

            return $results;
        };
        $key = (string) Str::uuid();
        $first = $run([$key, $key]);
        expect($first[0]['delivery'])->toBe($first[1]['delivery']);
        $results = $run(array_map(fn () => (string) Str::uuid(), range(1, 6)));
        expect(collect($results)->where('status', 'conflict'))->toHaveCount(2);
        $rows = DB::table('boq_quotation_deliveries')->where('tenant_id', $fixture['tenant_id']);
        expect($rows->count())->toBe(5);
        expect(DB::table('entitlement_usage')->where('tenant_id', $fixture['tenant_id'])->where('resource', 'storage')->value('used'))->toBe(100_000_000);
        $jobs = DB::table('jobs')->where('queue', 'documents')->where(function ($query) use ($rows): void {
            foreach ($rows->pluck('public_id') as $id) {
                $query->orWhere('payload', 'like', '%'.$id.'%');
            }
        });
        expect($jobs->count())->toBe(5);
    } finally {
        foreach ($workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop();
            }
        }
        if (is_file(base_path('../.tools/'.$filename))) {
            $cleanup = new Process([PHP_BINARY, 'tests/Support/client-reference-fixture.php', 'cleanup'], base_path(), $environment);
            $cleanup->mustRun();
            expect($cleanup->getOutput())->toBe('Client fixture cleanup passed');
        }
    }
});
