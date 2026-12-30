<?php

use App\Domain\Crm\ConvertLead;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || ! str_ends_with(DB::connection()->getDatabaseName(), '_test')
    || ! preg_match('/\Ad4d-browser-client-reference-[a-z0-9]+\.json\z/', $argv[1])) {
    throw new RuntimeException('Isolated conversion fixture required.');
}
$path = base_path('../.tools/'.$argv[1]);
$fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
$deadline = microtime(true) + 120;
while (! is_file($path.'.ready')) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Conversion start barrier timed out.');
    }
    usleep(10000);
}
app(TenantContext::class)->set($fixture['tenant_id']);
try {
    $result = app(ConvertLead::class)->convert(User::findOrFail($fixture['user_id']), $fixture['quotation'], $fixture['conversion_input'] + ['request_key' => $argv[2]]);
    echo json_encode($result, JSON_THROW_ON_ERROR);
} finally {
    app(TenantContext::class)->clear();
}
