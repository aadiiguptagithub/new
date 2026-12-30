<?php

use App\Domain\Billing\BillingOrder;
use App\Domain\Billing\SettleBillingCapture;
use App\Domain\Tenancy\TenantContext;
use App\Infrastructure\Billing\RazorpayAccount;
use App\Infrastructure\Billing\RazorpayGateway;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $tenant, $order, $payment, $path, $worker] = $argv;
if (! app()->environment('testing') || ! str_ends_with(config('database.connections.mysql.database'), '_test')
    || ! in_array($worker, ['checkout', 'webhook'], true)) {
    exit(2);
}

$account = new RazorpayAccount('rzp_test_raceFixture', 'billing-race-fixture', null, null);
$gateway = Mockery::mock(RazorpayGateway::class)->makePartial();
$gateway->shouldReceive('account')->andReturn($account);
app()->instance(RazorpayGateway::class, $gateway);
Http::preventStrayRequests();
Http::fake(['https://api.razorpay.com/v1/payments/'.$payment => static function () use ($path, $worker, $order, $payment) {
    file_put_contents($path.'.'.$worker, 'ready');
    $other = $path.'.'.($worker === 'checkout' ? 'webhook' : 'checkout');
    $deadline = microtime(true) + 12;
    while (! is_file($other)) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Both fixtures did not reach capture verification.');
        }
        clearstatcache(true, $other);
        usleep(20000);
    }

    return Http::response(['entity' => 'payment', 'id' => $payment, 'order_id' => $order, 'amount' => 10000,
        'currency' => 'INR', 'status' => 'captured', 'captured' => true, 'amount_refunded' => 0]);
}]);

if ($worker === 'webhook') {
    exit(Artisan::call('billing:process-webhooks'));
}

$context = app(TenantContext::class);
$context->set((int) $tenant);
try {
    $row = BillingOrder::query()->where('provider_order_id', $order)->firstOrFail();
    $settled = app(SettleBillingCapture::class)->handle($account, $row, $payment);
} finally {
    $context->clear();
}
exit($settled->status === 'settled' ? 0 : 1);
