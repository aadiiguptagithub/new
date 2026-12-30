<?php

use App\Domain\Boq\QuotationDelivery;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || ! str_ends_with(DB::connection()->getDatabaseName(), '_test')) {
    throw new RuntimeException('Existing isolated MySQL is required.');
}
try {
    app(TenantContext::class)->set((int) $argv[1]);
    try {
        echo json_encode(app(QuotationDelivery::class)->request(User::findOrFail((int) $argv[2]), $argv[3], 'pdf',
            ['revision' => 1, 'request_key' => $argv[4]]), JSON_THROW_ON_ERROR);
    } catch (PlanConflict) {
        echo json_encode(['status' => 'conflict'], JSON_THROW_ON_ERROR);
    }
} finally {
    app(TenantContext::class)->clear();
}
