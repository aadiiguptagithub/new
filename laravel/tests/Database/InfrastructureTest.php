<?php

use App\Domain\Platform\Jobs\InfrastructureProbe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

test('F02 uses real MySQL and exactly one copy of each infrastructure table', function () {
    expect(DB::connection()->getDriverName())->toBe('mysql');
    expect(DB::selectOne('SELECT VERSION() AS version')->version)->toStartWith('8.4.');
    foreach (['cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }
    expect(config('cache.default'))->toBe('database')->and(config('session.driver'))->toBe('database')->and(config('queue.default'))->toBe('database');
});

test('F02 database transaction rolls back durable writes', function () {
    $key = (string) Str::uuid();
    DB::beginTransaction();
    DB::table('infrastructure_probes')->insert(['run_id' => $key]);
    DB::rollBack();
    expect(DB::table('infrastructure_probes')->where('run_id', $key)->exists())->toBeFalse();
});

test('F02 independent processes cannot acquire the same atomic lock', function () {
    $key = (string) Str::uuid();
    $first = new Process([PHP_BINARY, 'artisan', 'foundation:lock-probe', $key, '--hold=10000'], base_path(), ['APP_ENV' => 'testing']);
    $first->start();
    $first->waitUntil(fn ($type, $output) => str_contains($output, 'Acquired'));
    $second = new Process([PHP_BINARY, 'artisan', 'foundation:lock-probe', $key], base_path(), ['APP_ENV' => 'testing']);
    $second->run();
    $first->wait();
    expect($first->getExitCode())->toBe(0)->and($second->getExitCode())->toBe(1);
});

test('F02 migrations roll back and recreate the disposable MySQL schema', function () {
    expect(app()->environment())->toBe('testing');
    expect(config('database.connections.mysql.database'))->toEndWith('_test');
    try {
        while (DB::table('migrations')->exists()) {
            $this->artisan('migrate:rollback', ['--force' => true])->assertSuccessful();
        }
        expect(Schema::hasTable('cache'))->toBeFalse()->and(Schema::hasTable('sessions'))->toBeFalse()->and(Schema::hasTable('jobs'))->toBeFalse();
    } finally {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    }
    expect(Schema::hasTable('cache_locks'))->toBeTrue()->and(Schema::hasTable('jobs'))->toBeTrue();
});

test('F02 queued retry survives independent worker process restarts', function () {
    $runId = (string) Str::uuid();
    DB::table('infrastructure_probes')->insert(['run_id' => $runId]);
    InfrastructureProbe::dispatch($runId, true);
    $worker = fn () => new Process([PHP_BINARY, 'artisan', 'queue:work', 'database', '--queue=foundation', '--once', '--sleep=0', '--tries=3', '--backoff=0'], base_path(), ['APP_ENV' => 'testing']);
    $worker()->mustRun();
    expect(DB::table('infrastructure_probes')->where('run_id', $runId)->value('attempts'))->toBe(1);
    expect(DB::table('jobs')->where('queue', 'foundation')->count())->toBe(1);
    $worker()->mustRun();
    $probe = DB::table('infrastructure_probes')->where('run_id', $runId)->first();
    expect($probe->attempts)->toBe(2)->and($probe->completed_at)->not->toBeNull();
    expect(DB::table('jobs')->where('queue', 'foundation')->count())->toBe(0);
});
