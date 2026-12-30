<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\Reports;

test('D6-E independent MySQL writer waits for a held row and resumes exactly once after commit', function () {
    expect(DB::connection()->getDatabaseName())->toEndWith('_test');
    $key = (string) Str::uuid();
    DB::table('infrastructure_probes')->insert(['run_id' => $key]);
    $worker = new Process([PHP_BINARY, 'tests/Support/row-lock-audit-worker.php', $key], base_path(), ['APP_ENV' => 'testing']);
    try {
        DB::beginTransaction();
        DB::table('infrastructure_probes')->where('run_id', $key)->lockForUpdate()->firstOrFail();
        $worker->setTimeout(20)->start();
        expect($worker->waitUntil(fn ($type, $output) => str_contains($output, 'Ready')))->toBeTrue();
        usleep(750000);
        expect($worker->isRunning())->toBeTrue();
        DB::commit();
        $worker->wait();
        expect($worker->getExitCode())->toBe(0);
        $timing = json_decode(explode("\n", trim($worker->getOutput()))[1], true, flags: JSON_THROW_ON_ERROR);
        expect($timing['milliseconds'])->toBeGreaterThanOrEqual(500);
        expect(DB::table('infrastructure_probes')->where('run_id', $key)->value('attempts'))->toBe(1);
        file_put_contents(Reports::path('row-lock-wait.json'), json_encode(['scope' => 'One synthetic exact probe row; independent PHP/MySQL writer; not a production throughput benchmark', 'heldMilliseconds' => 750, 'observedWriterMilliseconds' => $timing['milliseconds'], 'effects' => 1, 'blockedUntilCommit' => true], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        if ($worker->isRunning()) {
            $worker->stop();
        }
        DB::table('infrastructure_probes')->where('run_id', $key)->delete();
    }
});

test('D6-E database cache locks reject competing workers and infrastructure queries have measured indexed plans', function () {
    expect(DB::connection()->getDatabaseName())->toEndWith('_test');
    $key = (string) Str::uuid();
    $worker = new Process([PHP_BINARY, 'artisan', 'foundation:lock-probe', $key, '--hold=10000'], base_path(), ['APP_ENV' => 'testing']);
    try {
        $worker->setTimeout(20)->start();
        expect($worker->waitUntil(fn ($type, $output) => str_contains($output, 'Acquired')))->toBeTrue();
        $start = hrtime(true);
        $contender = new Process([PHP_BINARY, 'artisan', 'foundation:lock-probe', $key], base_path(), ['APP_ENV' => 'testing']);
        $contender->setTimeout(20)->run();
        $elapsed = (hrtime(true) - $start) / 1_000_000;
        expect($contender->getExitCode())->toBe(1);
        expect($contender->getOutput())->toContain('Contended');
        $worker->wait();
        expect($worker->getExitCode())->toBe(0);
        $after = new Process([PHP_BINARY, 'artisan', 'foundation:lock-probe', $key], base_path(), ['APP_ENV' => 'testing']);
        $after->setTimeout(20)->run();
        expect($after->getExitCode())->toBe(0);
        $plans = [];
        foreach (['cache' => ['SELECT value FROM cache WHERE `key` = ?', ['audit-missing:'.$key]],
            'sessions' => ['SELECT id FROM sessions WHERE panel = ? AND user_id = ? LIMIT 25', ['workspace', 0]],
            'queue' => ['SELECT id FROM jobs WHERE queue = ? AND reserved_at IS NULL AND available_at <= ? ORDER BY id LIMIT 1', ['audit-no-jobs-'.$key, time()]],
            'locks' => ['SELECT owner FROM cache_locks WHERE `key` = ?', ['audit-missing:'.$key]]] as $name => [$sql, $bindings]) {
            $plan = DB::select('EXPLAIN '.$sql, $bindings);
            $table = $name === 'queue' ? 'jobs' : ($name === 'locks' ? 'cache_locks' : $name);
            $indexes = DB::select('SHOW INDEX FROM '.$table);
            expect(array_column($indexes, 'Column_name'))->toContain(match ($name) {
                'cache', 'locks' => 'key', 'sessions' => 'user_id', 'queue' => 'queue',
            });
            $tree = (string) array_values((array) DB::select('EXPLAIN ANALYZE '.$sql, $bindings)[0])[0];
            expect($tree)->toContain('actual time=');
            $plans[$name] = ['index' => $plan[0]->key, 'access' => $plan[0]->type, 'optimizerNote' => $plan[0]->key === null ? 'Missing-key/empty result may be optimized away; declared lookup index checked separately.' : null, 'declaredIndexes' => array_values(array_unique(array_column($indexes, 'Key_name'))), 'actual' => str_replace($key, '[fixture]', $tree)];
        }
        file_put_contents(Reports::path('infrastructure-contention.json'), json_encode(['scope' => 'Synthetic exact cache lock only; read-only missing-key cache/session/queue plans; not production capacity or peak-load certification', 'lock' => ['heldMilliseconds' => 10000, 'competingProcessMilliseconds' => $elapsed, 'competingAcquired' => false, 'releasedReacquired' => true], 'plans' => $plans], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    } finally {
        if ($worker->isRunning()) {
            $worker->stop();
        }
    }
});
