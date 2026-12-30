<?php

use App\Domain\Tenancy\Jobs\RefreshMembershipCache;
use App\Domain\Tenancy\Jobs\TenantJobContext;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\Reports;

test('F05 real MySQL composite session foreign key rejects a foreign tenant membership', function () {
    $a = Tenant::create(['name' => 'Constraint A', 'slug' => 'constraint-a-'.Str::ulid()]);
    $b = Tenant::create(['name' => 'Constraint B', 'slug' => 'constraint-b-'.Str::ulid()]);
    $user = User::factory()->create();
    $id = DB::table('memberships')->insertGetId(['public_id' => (string) Str::ulid(), 'tenant_id' => $a->id, 'user_id' => $user->id, 'role' => 'owner', 'status' => 'active']);
    expect(fn () => DB::table('sessions')->insert(['id' => (string) Str::uuid(), 'panel' => 'workspace', 'tenant_id' => $b->id, 'membership_id' => $id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]))->toThrow(QueryException::class);
    DB::table('sessions')->insert(['id' => 'valid-'.Str::uuid(), 'panel' => 'workspace', 'tenant_id' => $a->id, 'membership_id' => $id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
    $this->assertDatabaseHas('sessions', ['membership_id' => $id, 'tenant_id' => $a->id]);
});

test('F05 a real database worker isolates cache and tenant context between jobs', function () {
    $user = User::factory()->create();
    $tenants = [];
    foreach (['A', 'B'] as $name) {
        $tenant = Tenant::create(['name' => 'Queue '.$name, 'slug' => 'queue-'.Str::ulid()]);
        DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $user->id, 'role' => $name === 'A' ? 'owner' : 'viewer', 'status' => 'active']);
        RefreshMembershipCache::dispatch($tenant->id, $user->id);
        $tenants[] = $tenant;
    }
    $worker = new Process([PHP_BINARY, 'artisan', 'queue:work', 'database', '--queue=foundation', '--stop-when-empty', '--sleep=0', '--tries=3'], base_path(), ['APP_ENV' => 'testing']);
    $worker->setTimeout(45)->mustRun();
    $context = app(TenantContext::class);
    foreach ($tenants as $index => $tenant) {
        $context->set($tenant->id);
        expect(Cache::get($context->key('membership-summary', $user->id)))->toBe(['role' => $index === 0 ? 'owner' : 'viewer']);
    }
    $context->clear();
    expect(fn () => $context->id())->toThrow(LogicException::class);
    expect(fn () => app(TenantJobContext::class)->handle(new RefreshMembershipCache($tenants[0]->id, $user->id), fn () => throw new RuntimeException('Controlled failure')))->toThrow(RuntimeException::class);
    expect(fn () => $context->id())->toThrow(LogicException::class);
    expect(fn () => app(TenantJobContext::class)->handle(new RefreshMembershipCache($tenants[0]->id, 999999999), fn () => null))->toThrow(AuthorizationException::class);
    expect(fn () => $context->id())->toThrow(LogicException::class);
});

test('F02 MySQL query plans and infrastructure indexes are recorded', function () {
    $plans = [];
    foreach (['SELECT id FROM memberships WHERE user_id = ? AND tenant_id = ?', 'SELECT id FROM sessions WHERE panel = ? AND user_id = ?'] as $index => $query) {
        $bindings = $index === 0 ? [1, 1] : ['workspace', 1];
        $plans[] = DB::select('EXPLAIN FORMAT=JSON '.$query, $bindings);
    }
    file_put_contents(Reports::path('foundation-query-plans.json'), json_encode(['environment' => 'Disposable MySQL 8.4; small foundation dataset, not a capacity benchmark', 'plans' => $plans, 'membership_indexes' => DB::select('SHOW INDEX FROM memberships'), 'session_indexes' => DB::select('SHOW INDEX FROM sessions')], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    expect($plans)->toHaveCount(2);
});
