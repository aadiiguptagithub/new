<?php

use App\Domain\Boq\BoqCalculations;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || ! str_ends_with(DB::connection()->getDatabaseName(), '_test')) {
    throw new RuntimeException('Isolated MySQL required');
}
app(TenantContext::class)->set((int) $argv[1]);
try {
    $actor = User::findOrFail((int) $argv[2]);
    echo json_encode(app(BoqCalculations::class)->save($actor, $argv[3], $argv[4], json_decode($argv[5], true, flags: JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR);
} catch (PlanConflict) {
    echo json_encode(['conflict' => true], JSON_THROW_ON_ERROR);
} finally {
    app(TenantContext::class)->clear();
}
