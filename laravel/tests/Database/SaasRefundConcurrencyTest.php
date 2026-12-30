<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\EntitlementFixture;

uses(EntitlementFixture::class);

test('B03 two real MySQL connections cannot reserve refunds above one paid invoice', function () {
    expect(config('database.connections.mysql.database'))->toEndWith('_test');
    ['actor' => $actor, 'tenant' => $tenant, 'user' => $user, 'plan' => $plan] = $this->entitlementFixture(false);
    $publicId = (string) Str::ulid();
    $number = 'ABQ-MN-'.$publicId;
    $barrier = sys_get_temp_dir().DIRECTORY_SEPARATOR.'atelier-refund-'.$publicId;
    $workers = [];

    try {
        $invoiceId = DB::table('saas_invoices')->insertGetId([
            'number' => $number, 'tenant_id' => $tenant->id, 'plan_version_id' => $plan->published_version_id,
            'company_name' => $tenant->name, 'plan_name' => $plan->name, 'source' => 'manual', 'source_id' => 900000002,
            'channel' => 'cash', 'cycle' => 'monthly', 'amount_minor' => 10000, 'currency' => 'INR', 'issued_at' => now(),
        ]);
        foreach (['one', 'two'] as $name) {
            $workers[$name] = new Process([PHP_BINARY, 'tests/Support/saas-refund-worker.php', $number, (string) $actor->id, $barrier, $name],
                base_path(), ['APP_ENV' => 'testing', 'XDEBUG_MODE' => 'off']);
            $workers[$name]->setTimeout(25)->start();
        }
        $results = [];
        foreach ($workers as $worker) {
            expect($worker->wait(), $worker->getErrorOutput())->toBe(0);
            $results[] = $worker->getOutput();
        }
        expect($results)->toEqualCanonicalizing(['reserved', 'over-limit']);
        expect(DB::table('saas_refunds')->where('invoice_id', $invoiceId)->count())->toBe(1)
            ->and((int) DB::table('saas_refunds')->where('invoice_id', $invoiceId)->sum('amount_minor'))->toBe(6000);
        expect(DB::table('platform_audit_events')->where('tenant_id', $tenant->id)->where('action', 'billing.refund.recorded')->count())->toBe(1);
    } finally {
        foreach ($workers as $name => $worker) {
            if ($worker->isRunning()) {
                $worker->stop();
            }
            if (is_file($barrier.'.'.$name)) {
                unlink($barrier.'.'.$name);
            }
        }
        foreach (['saas_refunds', 'saas_invoices', 'platform_audit_events', 'memberships'] as $table) {
            DB::table($table)->where('tenant_id', $tenant->id)->delete();
        }
        DB::table('tenants')->where('id', $tenant->id)->delete();
        DB::table('users')->where('id', $user->id)->delete();
        DB::table('plans')->where('id', $plan->id)->update(['status' => 'draft', 'latest_version_id' => null, 'published_version_id' => null]);
        DB::table('plan_versions')->where('plan_id', $plan->id)->delete();
        DB::table('plans')->where('id', $plan->id)->delete();
        DB::table('platform_users')->whereIn('id', [$actor->id, $plan->created_by])->delete();
    }
});
