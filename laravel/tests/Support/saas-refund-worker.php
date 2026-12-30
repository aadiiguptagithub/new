<?php

use App\Domain\Billing\SaasRefunds;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Models\PlatformUser;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || ! str_ends_with((string) DB::connection()->getDatabaseName(), '_test')) {
    exit(2);
}

[, $invoiceNumber, $actorId, $barrier, $worker] = $argv;
$invoice = DB::table('saas_invoices')->where('number', $invoiceNumber)->firstOrFail();
$actor = PlatformUser::query()->findOrFail($actorId);
touch($barrier.'.'.$worker);
$until = microtime(true) + 12;
while (! is_file($barrier.'.one') || ! is_file($barrier.'.two')) {
    if (microtime(true) > $until) {
        exit(3);
    }
    usleep(10000);
}

try {
    app(SaasRefunds::class)->record($actor, $invoice, $invoiceNumber.'-'.$worker, 6000, (string) Str::uuid());
    echo 'reserved';
} catch (PlanConflict $conflict) {
    if ($conflict->getMessage() !== 'The refund exceeds the remaining paid amount.') {
        throw $conflict;
    }
    echo 'over-limit';
}
