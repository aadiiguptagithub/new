<?php

use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\EntitlementFixture;
use Tests\Support\Reports;

uses(EntitlementFixture::class);

test('S02 twenty independent MySQL processes cannot exceed any quota and duplicate claims converge', function () {
    expect(config('database.connections.mysql.database'))->toEndWith('_test');
    $fixture = $this->entitlementFixture();
    $tenantId = $fixture['tenant']->id;
    $workers = [];
    $run = function (string $resource, int $amount, bool $sameKey = false) use ($tenantId, &$workers): array {
        $workers = [];
        $key = (string) Str::uuid();
        for ($i = 0; $i < 20; $i++) {
            $worker = new Process([PHP_BINARY, 'artisan', 'entitlements:probe', (string) $tenantId, $resource, $sameKey ? $key : $key.'-'.$i, (string) $amount], base_path(), ['APP_ENV' => 'testing', 'XDEBUG_MODE' => 'off']);
            $worker->setTimeout(90)->start();
            $workers[] = $worker;
        }
        foreach ($workers as $worker) {
            $worker->wait();
        }

        return ['key' => $key, 'results' => array_map(fn (Process $worker) => ['exit' => $worker->getExitCode(), 'output' => trim($worker->getOutput())], $workers)];
    };
    try {
        $replays = $run('projects', 1, true);
        $expected = json_decode($replays['results'][0]['output'], true, flags: JSON_THROW_ON_ERROR);
        foreach ($replays['results'] as $result) {
            expect($result['exit'])->toBe(0);
            expect(json_decode($result['output'], true, flags: JSON_THROW_ON_ERROR))->toEqual($expected);
        }
        expect(DB::table('quota_claims')->where('tenant_id', $tenantId)->where('resource', 'projects')->count())->toBe(1);
        app(TenantContext::class)->set($tenantId);
        expect(app(ManageQuota::class)->release(QuotaResource::Projects, $replays['key']))->toBeTrue();
        $report = ['replays' => ['requests' => 20, 'effects' => 1]];
        foreach (['seats' => [1, 2, 3], 'projects' => [1, 3, 3], 'storage' => [10, 10, 100]] as $resource => [$amount, $successes, $used]) {
            $race = $run($resource, $amount);
            $won = count(array_filter($race['results'], fn ($r) => $r['exit'] === 0));
            $denied = count(array_filter($race['results'], fn ($r) => $r['exit'] === 2 && $r['output'] === 'ENTITLEMENT_DENIED'));
            expect($won)->toBe($successes);
            expect($denied)->toBe(20 - $successes);
            expect((int) DB::table('entitlement_usage')->where('tenant_id', $tenantId)->where('resource', $resource)->value('used'))->toBe($used);
            $report[$resource] = ['requests' => 20, 'successes' => $won, 'denied' => $denied, 'used' => $used];
        }
        file_put_contents(Reports::path('quota-concurrency.json'), json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    } finally {
        foreach ($workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop();
            }
        }
        app(TenantContext::class)->clear();
        DB::table('subscription_period_grants')->where('tenant_id', $tenantId)->delete();
        DB::table('quota_claims')->where('tenant_id', $tenantId)->delete();
        DB::table('subscription_events')->where('tenant_id', $tenantId)->delete();
        DB::table('entitlement_usage')->where('tenant_id', $tenantId)->delete();
        DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->delete();
        DB::table('memberships')->where('tenant_id', $tenantId)->delete();
        DB::table('tenants')->where('id', $tenantId)->delete();
        DB::table('users')->where('id', $fixture['user']->id)->delete();
        $plan = $fixture['plan'];
        DB::table('plans')->where('id', $plan->id)->update(['status' => 'draft', 'latest_version_id' => null, 'published_version_id' => null]);
        DB::table('plan_events')->where('plan_id', $plan->id)->delete();
        DB::table('plan_versions')->where('plan_id', $plan->id)->delete();
        DB::table('plans')->where('id', $plan->id)->delete();
        DB::table('idempotency_keys')->where('scope', 'atelier:testing:platform:actor:'.$fixture['actor']->id)->delete();
        DB::table('platform_users')->whereIn('id', [$fixture['actor']->id, $plan->created_by])->delete();
    }
});
