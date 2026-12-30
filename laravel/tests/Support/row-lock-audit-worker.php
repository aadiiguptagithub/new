<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$key = $argv[1] ?? '';
if (! app()->environment('testing') || ! str_ends_with(DB::connection()->getDatabaseName(), '_test') || ! preg_match('/\A[0-9a-f-]{36}\z/', $key)) {
    throw new RuntimeException('Isolated test probe required.');
}
echo "Ready\n";
flush();
$start = hrtime(true);
DB::transaction(function () use ($key): void {
    DB::table('infrastructure_probes')->where('run_id', $key)->lockForUpdate()->firstOrFail();
    DB::table('infrastructure_probes')->where('run_id', $key)->increment('attempts');
});
echo json_encode(['milliseconds' => (hrtime(true) - $start) / 1_000_000], JSON_THROW_ON_ERROR);
