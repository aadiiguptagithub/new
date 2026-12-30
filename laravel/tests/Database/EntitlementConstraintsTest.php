<?php

use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\EntitlementFixture;
use Tests\Support\Reports;

uses(DatabaseTransactions::class, EntitlementFixture::class);
afterEach(fn () => app(TenantContext::class)->clear());

test('S02 real MySQL composite version and event constraints reject foreign references and invalid usage', function () {
    expect(DB::connection()->getDriverName())->toBe('mysql');
    $a = $this->entitlementFixture();
    $b = $this->entitlementFixture();
    expect(fn () => DB::table('tenant_subscriptions')->where('tenant_id', $a['tenant']->id)->update(['plan_version_id' => $b['plan']->latest_version_id]))->toThrow(QueryException::class);
    expect(fn () => DB::table('entitlement_usage')->where('tenant_id', $a['tenant']->id)->where('resource', 'projects')->update(['used' => -1]))->toThrow(QueryException::class);
    expect(fn () => DB::table('entitlement_usage')->insert(['tenant_id' => $a['tenant']->id, 'resource' => 'invented', 'used' => 0]))->toThrow(QueryException::class);
    expect(fn () => DB::table('tenant_subscriptions')->where('tenant_id', $a['tenant']->id)->update(['status' => 'suspended', 'suspended_from' => null]))->toThrow(QueryException::class);
    expect(fn () => DB::table('tenant_subscriptions')->where('tenant_id', $a['tenant']->id)->update(['revision' => 0]))->toThrow(QueryException::class);
    $foreign = DB::table('tenant_subscriptions')->where('tenant_id', $b['tenant']->id)->value('id');
    expect(fn () => DB::table('subscription_events')->insert(['tenant_id' => $a['tenant']->id, 'subscription_id' => $foreign, 'revision' => 99, 'action' => 'foreign', 'to_status' => 'trial']))->toThrow(QueryException::class);
});

test('S02 failed business transactions roll back quota and malformed resources do not consume allowances', function () {
    ['tenant' => $tenant] = $this->entitlementFixture();
    app(TenantContext::class)->set($tenant->id);
    $quota = app(ManageQuota::class);
    expect(fn () => DB::transaction(function () use ($quota) {
        $quota->reserve(QuotaResource::Projects, 'rolled-back-project');
        throw new RuntimeException('Controlled business rollback');
    }))->toThrow(RuntimeException::class);
    expect($quota->snapshot()['resources']['projects']['used'])->toBe(0);
    expect(DB::table('quota_claims')->where('tenant_id', $tenant->id)->where('key_hash', hash('sha256', 'rolled-back-project'))->exists())->toBeFalse();
    expect(fn () => $quota->reserve(QuotaResource::Storage, str_repeat('x', 161), 1))->toThrow(InvalidArgumentException::class);
});

test('S02 MySQL subscription and usage lookups have bounded composite indexes', function () {
    ['tenant' => $tenant] = $this->entitlementFixture();
    $queries = [
        'tenant_subscription' => DB::select('EXPLAIN FORMAT=JSON SELECT id FROM tenant_subscriptions WHERE tenant_id = ?', [$tenant->id]),
        'due_expiry' => DB::select('EXPLAIN FORMAT=JSON SELECT id FROM tenant_subscriptions WHERE status = ? AND ends_at <= ? ORDER BY ends_at, id LIMIT 100', ['trial', now()]),
        'usage' => DB::select('EXPLAIN FORMAT=JSON SELECT id, used FROM entitlement_usage WHERE tenant_id = ? AND resource = ?', [$tenant->id, 'projects']),
    ];
    $indexes = DB::select('SHOW INDEX FROM tenant_subscriptions');
    file_put_contents(Reports::path('entitlement-query-plans.json'), json_encode(['scope' => 'Real MySQL transactional fixture; index availability and EXPLAIN only, not a capacity benchmark', 'queries' => $queries, 'indexes' => $indexes], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    expect(array_unique(array_column($indexes, 'Key_name')))->toContain('tenant_subscriptions_tenant_id_unique', 'tenant_subscriptions_status_ends_at_id_index');
});
