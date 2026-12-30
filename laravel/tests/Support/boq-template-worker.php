<?php

use App\Domain\Boq\BoqTemplateService;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || ! str_ends_with(DB::connection()->getDatabaseName(), '_test')) {
    throw new RuntimeException('Isolated MySQL test schema required.');
}
app(TenantContext::class)->set((int) $argv[1]);
try {
    $data = json_decode($argv[3], true, flags: JSON_THROW_ON_ERROR);
    echo json_encode(app(BoqTemplateService::class)->mutate($argv[2], $data, $argv[4] ?? null), JSON_THROW_ON_ERROR);
} catch (PlanConflict) {
    echo json_encode(['conflict' => true], JSON_THROW_ON_ERROR);
} finally {
    app(TenantContext::class)->clear();
}
