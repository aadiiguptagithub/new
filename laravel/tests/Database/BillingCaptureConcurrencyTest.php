<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\EntitlementFixture;

uses(EntitlementFixture::class);

test('B01 checkout and scheduled webhook race in two MySQL connections grants one period', function () {
    expect(config('database.connections.mysql.database'))->toEndWith('_test');
    $fixture = $this->entitlementFixture();
    $tenantId = $fixture['tenant']->id;
    $plan = $fixture['plan'];
    $reference = (string) Str::ulid();
    $providerOrder = 'order_'.$reference;
    $providerPayment = 'pay_'.$reference;
    $account = hash('sha256', 'rzp_test_raceFixture');
    $barrier = sys_get_temp_dir().DIRECTORY_SEPARATOR.'atelier-billing-'.$reference;
    $workers = [];

    try {
        DB::table('billing_orders')->insert([
            'public_id' => $reference, 'tenant_id' => $tenantId, 'plan_version_id' => $plan->published_version_id,
            'request_key_hash' => hash('sha256', $reference), 'cycle' => 'monthly', 'amount_minor' => 10000,
            'currency' => 'INR', 'provider_mode' => 'test', 'provider_account' => $account, 'status' => 'ready',
            'provider_order_id' => $providerOrder,
        ]);
        DB::table('billing_webhook_inbox')->insert([
            'provider_account' => $account, 'event_id' => $reference, 'payload_hash' => hash('sha256', $reference),
            'event_type' => 'payment.captured', 'provider_order_id' => $providerOrder,
            'provider_payment_id' => $providerPayment, 'status' => 'pending',
        ]);
        foreach (['checkout', 'webhook'] as $path) {
            $workers[$path] = new Process([PHP_BINARY, 'tests/Support/billing-capture-worker.php', (string) $tenantId,
                $providerOrder, $providerPayment, $barrier, $path], base_path(), ['APP_ENV' => 'testing', 'XDEBUG_MODE' => 'off']);
            $workers[$path]->setTimeout(30)->start();
        }
        foreach ($workers as $path => $worker) {
            $exit = $worker->wait();
            expect($exit, $path.': '.$worker->getErrorOutput())->toBe(0);
            expect(is_file($barrier.'.'.$path))->toBeTrue();
        }
        $this->assertDatabaseHas('billing_webhook_inbox', ['provider_account' => $account, 'event_id' => $reference, 'status' => 'processed']);
        $this->assertDatabaseHas('billing_orders', ['public_id' => $reference, 'status' => 'settled']);
        expect(DB::table('billing_captures')->where('tenant_id', $tenantId)->count())->toBe(1)
            ->and(DB::table('subscription_period_grants')->where('tenant_id', $tenantId)->count())->toBe(1)
            ->and(DB::table('saas_invoices')->where('tenant_id', $tenantId)->count())->toBe(1);
    } finally {
        foreach ($workers as $path => $worker) {
            if ($worker->isRunning()) {
                $worker->stop();
            }
            if (is_file($barrier.'.'.$path)) {
                unlink($barrier.'.'.$path);
            }
        }
        DB::table('billing_webhook_inbox')->where('provider_account', $account)->where('event_id', $reference)->delete();
        foreach (['saas_email_outbox', 'saas_invoices', 'billing_captures', 'billing_orders', 'subscription_period_grants', 'quota_claims', 'subscription_events', 'entitlement_usage', 'tenant_subscriptions', 'memberships'] as $table) {
            DB::table($table)->where('tenant_id', $tenantId)->delete();
        }
        DB::table('tenants')->where('id', $tenantId)->delete();
        DB::table('users')->where('id', $fixture['user']->id)->delete();
        DB::table('plans')->where('id', $plan->id)->update(['status' => 'draft', 'latest_version_id' => null, 'published_version_id' => null]);
        DB::table('plan_events')->where('plan_id', $plan->id)->delete();
        DB::table('plan_versions')->where('plan_id', $plan->id)->delete();
        DB::table('plans')->where('id', $plan->id)->delete();
        DB::table('idempotency_keys')->where('scope', 'atelier:testing:platform:actor:'.$fixture['actor']->id)->delete();
        DB::table('platform_users')->whereIn('id', [$fixture['actor']->id, $plan->created_by])->delete();
    }
});
