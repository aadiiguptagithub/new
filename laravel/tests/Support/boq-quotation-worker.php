<?php

use App\Domain\Boq\BoqQuotations;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || ! str_ends_with(DB::connection()->getDatabaseName(), '_test')) {
    throw new RuntimeException('Existing test schema required.');
}
app(TenantContext::class)->set((int) $argv[1]);
try {
    echo json_encode(app(BoqQuotations::class)->create(User::findOrFail((int) $argv[2]), $argv[3], json_decode($argv[4], true, flags: JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR);
} finally {
    app(TenantContext::class)->clear();
}
