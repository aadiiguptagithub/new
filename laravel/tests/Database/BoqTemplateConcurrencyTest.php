<?php

use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\BoqSubscriptionFixture;

test('D4-B concurrent template retries converge and stale parallel edits cannot both commit', function () {
    expect(DB::connection()->getDatabaseName())->toEndWith('_test');
    $tenant = Tenant::create(['name' => 'D4-B concurrency', 'slug' => 'd4b-'.Str::lower((string) Str::ulid())]);
    $subscription = BoqSubscriptionFixture::start($tenant);
    $workers = [];
    try {
        $data = ['name' => 'Concurrent', 'kind' => 'template', 'type' => 'project', 'request_key' => (string) Str::uuid()];
        for ($i = 0; $i < 2; $i++) {
            $workers[] = $worker = new Process([PHP_BINARY, 'tests/Support/boq-template-worker.php', (string) $tenant->id, 'create', json_encode($data, JSON_THROW_ON_ERROR)], base_path(), ['APP_ENV' => 'testing']);
            $worker->start();
        }
        foreach ($workers as $worker) {
            $worker->wait();
            expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());
        }
        $doc = json_decode($workers[0]->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        expect(json_decode($workers[1]->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe($doc);
        expect(DB::table('boq_templates')->where('tenant_id', $tenant->id)->count())->toBe(1);
        $workers = [];
        for ($i = 0; $i < 2; $i++) {
            $data = ['name' => 'Room '.$i, 'type' => 'room', 'revision' => 1, 'request_key' => (string) Str::uuid()];
            $workers[] = $worker = new Process([PHP_BINARY, 'tests/Support/boq-template-worker.php', (string) $tenant->id, 'group', json_encode($data, JSON_THROW_ON_ERROR), $doc['document']], base_path(), ['APP_ENV' => 'testing']);
            $worker->start();
        }
        $conflicts = 0;
        foreach ($workers as $worker) {
            $worker->wait();
            expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());
            $conflicts += (int) (json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR)['conflict'] ?? false);
        }
        expect($conflicts)->toBe(1)->and(DB::table('boq_template_groups')->where('tenant_id', $tenant->id)->count())->toBe(1);
    } finally {
        foreach ($workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop();
            }
        }
        foreach (['boq_template_requests', 'boq_template_lines', 'boq_template_groups', 'boq_templates'] as $table) {
            DB::table($table)->where('tenant_id', $tenant->id)->delete();
        }
        BoqSubscriptionFixture::cleanup($tenant->id, $subscription);
        DB::table('tenants')->where('id', $tenant->id)->delete();
    }
});
