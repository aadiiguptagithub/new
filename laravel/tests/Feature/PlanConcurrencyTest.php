<?php

use App\Domain\Entitlements\Models\Plan;
use App\Domain\Identity\Models\PlatformUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

test('S02 twenty real MySQL requests converge and stale concurrent versions cannot overwrite', function () {
    expect(app()->environment())->toBe('testing');
    expect(config('database.connections.mysql.database'))->toEndWith('_test');
    $actor = PlatformUser::factory()->create(['role' => 'owner']);
    $code = 'parallel-'.strtolower((string) Str::ulid());
    $payload = ['request_key' => (string) Str::uuid(), 'code' => $code, 'name' => 'Parallel fixture', 'currency' => 'INR', 'monthly_price' => '19.99', 'annual_price' => '199.99'];
    $workers = [];
    $run = function (string $operation, Closure $data) use ($actor, &$workers): array {
        $workers = [];
        for ($i = 0; $i < 20; $i++) {
            $worker = new Process([PHP_BINARY, 'artisan', 'plans:mutation-probe', (string) $actor->id, $operation, json_encode($data(), JSON_THROW_ON_ERROR)], base_path(), ['APP_ENV' => 'testing', 'XDEBUG_MODE' => 'off']);
            $worker->setTimeout(90)->start();
            $workers[] = $worker;
        }
        foreach ($workers as $worker) {
            $worker->wait();
        }

        return array_map(fn (Process $worker) => [$worker->getExitCode(), trim($worker->getOutput())], $workers);
    };
    try {
        $replays = $run('create', fn () => $payload);
        expect(array_column($replays, 0))->each->toBe(0);
        expect(array_unique(array_column($replays, 1)))->toHaveCount(1);
        $plan = Plan::where('code', $code)->firstOrFail();
        expect($plan->versions()->count())->toBe(1);
        expect(DB::table('plan_events')->where('plan_id', $plan->id)->count())->toBe(1);
        $revision = $plan->revision;
        $contenders = $run('version', fn () => ['request_key' => (string) Str::uuid(), 'plan' => $plan->public_id, 'revision' => $revision, 'currency' => 'INR', 'monthly_price' => '21.01', 'annual_price' => '210.01']);
        expect(count(array_filter($contenders, fn ($result) => $result[0] === 0)))->toBe(1);
        expect(count(array_filter($contenders, fn ($result) => $result === [2, 'PLAN_CONFLICT'])))->toBe(19);
        expect($plan->versions()->count())->toBe(2);
        expect($plan->versions()->orderBy('version')->pluck('monthly_amount_minor')->all())->toBe([1999, 2101]);
    } finally {
        foreach ($workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop();
            }
        }
        // Remove only this committed disposable fixture; never reset a schema.
        $ids = DB::table('plans')->where('created_by', $actor->id)->pluck('id');
        DB::table('plans')->whereIn('id', $ids)->update(['latest_version_id' => null, 'published_version_id' => null, 'status' => 'draft']);
        DB::table('plan_events')->whereIn('plan_id', $ids)->delete();
        DB::table('plan_versions')->whereIn('plan_id', $ids)->delete();
        DB::table('plans')->whereIn('id', $ids)->delete();
        DB::table('idempotency_keys')->where('scope', 'atelier:testing:platform:actor:'.$actor->id)->delete();
        $actor->delete();
    }
});
