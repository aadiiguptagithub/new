<?php

use App\Domain\Crm\ClientProjects;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\Reports;

uses(DatabaseTransactions::class, EntitlementFixture::class);

test('D6-E tenant directories keep constant query counts and indexed bounded scans over five hundred rows', function () {
    $studio = $this->entitlementFixture();
    $tenant = $studio['tenant']->id;
    app(TenantContext::class)->set($tenant);
    try {
        $lead = app(LeadDirectory::class)->record(['name' => 'Audit enquiry', 'source' => 'manual', 'phone' => '+910000000041'], 'audit:'.Str::uuid(), $studio['user']->id);
        $clients = $leads = [];
        for ($i = 0; $i < 500; $i++) {
            $clients[] = ['tenant_id' => $tenant, 'public_id' => (string) Str::ulid(), 'name' => sprintf('Audit client %04d', $i), 'created_by' => $studio['user']->id, 'created_at' => now(), 'updated_at' => now()];
            $leads[] = ['tenant_id' => $tenant, 'public_id' => (string) Str::ulid(), 'name' => sprintf('Audit enquiry %04d', $i), 'source' => 'manual', 'status_id' => $lead->status_id, 'request_key' => hash('sha256', 'query-audit:'.$i), 'request_fingerprint' => hash('sha256', 'query-audit:'.$i), 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($clients, 100) as $chunk) {
            DB::table('clients')->insert($chunk);
        }
        foreach (array_chunk($leads, 100) as $chunk) {
            DB::table('leads')->insert($chunk);
        }
        $metrics = [];
        foreach (['clients' => fn () => app(ClientProjects::class)->clients([]), 'leads' => fn () => app(LeadDirectory::class)->list([])] as $name => $builder) {
            foreach ([1, 50] as $limit) {
                DB::enableQueryLog();
                DB::flushQueryLog();
                $start = hrtime(true);
                $rows = $builder()->limit($limit)->get();
                // Force serialization as well as query execution, catching hidden lazy reads.
                json_encode($rows, JSON_THROW_ON_ERROR);
                $queries = count(DB::getQueryLog());
                DB::disableQueryLog();
                expect($rows)->toHaveCount($limit);
                expect($queries)->toBeLessThanOrEqual(10);
                $metrics[$name][$limit] = ['queries' => $queries, 'milliseconds' => (hrtime(true) - $start) / 1_000_000];
            }
            expect($metrics[$name][50]['queries'])->toBe($metrics[$name][1]['queries']);
        }
        $plans = [];
        $analyzed = [];
        foreach (['client_prefix' => DB::table('clients')->where('tenant_id', $tenant)->where('name', 'like', 'Audit client 000%')->orderBy('name')->orderBy('id')->limit(25),
            'lead_claim' => DB::table('leads')->where('tenant_id', $tenant)->where('request_key', hash('sha256', 'query-audit:1'))->limit(1)] as $name => $query) {
            $plan = DB::select('EXPLAIN '.$query->toSql(), $query->getBindings());
            expect($plan[0]->key)->not->toBeNull();
            $plans[$name] = array_map(fn ($row) => ['table' => $row->table, 'access' => $row->type, 'key' => $row->key, 'estimated_rows' => $row->rows, 'extra' => $row->Extra], $plan);
            $analysis = DB::select('EXPLAIN ANALYZE '.$query->toSql(), $query->getBindings());
            $tree = (string) array_values((array) $analysis[0])[0];
            expect($tree)->toContain('actual time=');
            $analyzed[$name] = preg_replace('/[0-9A-HJKMNP-TV-Z]{26}/', '[fixture]', $tree);
        }
        // Keyset traversal uses a stable indexed primary key, with no missing or repeated rows.
        $ids = [];
        DB::table('clients')->where('tenant_id', $tenant)->select('id')->chunkById(73, function ($rows) use (&$ids): void {
            foreach ($rows as $row) {
                $ids[] = $row->id;
            }
        });
        expect($ids)->toHaveCount(500);
        expect(array_unique($ids))->toHaveCount(500);
        file_put_contents(Reports::path('day6-query-audit.json'), json_encode(['scope' => 'Rollback-only 500 client / 501 lead fixtures; domain query counts exclude documented HTTP auth/session infrastructure; not production capacity certification', 'metrics' => $metrics, 'plans' => $plans, 'explainAnalyze' => $analyzed, 'keyset' => ['rows' => count($ids), 'chunk' => 73, 'duplicates' => 0]], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    } finally {
        DB::disableQueryLog();
        app(TenantContext::class)->clear();
    }
});
