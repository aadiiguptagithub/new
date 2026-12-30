<?php

use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\PlanVersion;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Reports;

uses(DatabaseTransactions::class);

test('S02 real MySQL rejects cross-plan version pointers and invalid publication state', function () {
    expect(DB::connection()->getDriverName())->toBe('mysql');
    $a = Plan::factory()->create();
    $b = Plan::factory()->create();
    expect(fn () => DB::table('plans')->where('id', $a->id)->update(['published_version_id' => $b->latest_version_id]))->toThrow(QueryException::class);
    expect(fn () => DB::table('plans')->where('id', $a->id)->update(['status' => 'published']))->toThrow(QueryException::class);
});

test('S02 saved version updates and deletes are rejected through application models', function () {
    $plan = Plan::factory()->create();
    $version = $plan->latestVersion;
    $version->monthly_amount_minor = 200;
    expect(fn () => $version->save())->toThrow(LogicException::class);
    expect(fn () => $version->delete())->toThrow(LogicException::class);
    expect(PlanVersion::findOrFail($version->id)->monthly_amount_minor)->toBe(10000);
});

test('S02 database price limits and stable plan code uniqueness cannot be bypassed', function () {
    $plan = Plan::factory()->create();
    $data = ['public_id' => (string) Str::ulid(), 'plan_id' => $plan->id, 'version' => 2, 'name' => 'Invalid amount', 'currency' => 'INR', 'monthly_amount_minor' => 1000000000, 'annual_amount_minor' => 0, 'created_by' => $plan->created_by];
    expect(fn () => DB::table('plan_versions')->insert($data))->toThrow(QueryException::class);
    expect(fn () => Plan::factory()->create(['code' => $plan->code]))->toThrow(QueryException::class);
});

test('S02 a thousand-plan MySQL fixture records actual catalogue query plans', function () {
    $plan = Plan::factory()->create();
    $rows = [];
    $prefix = 'indexed-'.strtolower((string) Str::ulid());
    for ($i = 0; $i < 1000; $i++) {
        $rows[] = ['public_id' => (string) Str::ulid(), 'code' => $prefix.'-'.$i, 'name' => sprintf('Indexed %04d', $i), 'status' => 'draft', 'created_by' => $plan->created_by];
    }
    foreach (array_chunk($rows, 200) as $chunk) {
        DB::table('plans')->insert($chunk);
    }
    $queries = [
        'status_name' => DB::select('EXPLAIN FORMAT=JSON SELECT id, name FROM plans WHERE status = ? AND name LIKE ? ORDER BY name, id LIMIT 12', ['draft', 'Indexed 000%']),
        'prefix_search' => DB::select('EXPLAIN FORMAT=JSON SELECT id FROM plans WHERE name LIKE ? OR code LIKE ? ORDER BY name, id LIMIT 12', ['Indexed 000%', $prefix.'-99%']),
        'version_history' => DB::select('EXPLAIN FORMAT=JSON SELECT id FROM plan_versions WHERE plan_id = ? ORDER BY version DESC LIMIT 20', [$plan->id]),
    ];
    $indexes = DB::select('SHOW INDEX FROM plans');
    file_put_contents(Reports::path('plan-query-plans.json'), json_encode(['scope' => '1000 synthetic catalogue rows in a rolled-back test transaction; not a load benchmark', 'queries' => $queries, 'indexes' => $indexes], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    expect(DB::table('plans')->where('code', 'like', $prefix.'%')->count())->toBe(1000);
    expect(array_unique(array_column($indexes, 'Key_name')))->toContain('plans_status_name_id_index', 'plans_name_id_index');
});
