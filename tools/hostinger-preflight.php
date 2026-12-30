<?php

use App\Domain\Platform\Actions\CompanyDocumentScanner;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$base = __DIR__.'/private-app';
if (! is_file($base.'/vendor/autoload.php')) {
    fwrite(STDERR, "Place this file beside private-app and public_html.\n");
    exit(1);
}
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$checks = [];
$checks['PHP 8.4 or newer'] = version_compare(PHP_VERSION, '8.4', '>=');
foreach (['bcmath', 'ctype', 'curl', 'dom', 'fileinfo', 'filter', 'hash', 'mbstring', 'openssl', 'pcre', 'pdo_mysql', 'session', 'tokenizer', 'xml'] as $extension) {
    $checks['extension '.$extension] = extension_loaded($extension);
}
$checks['process execution'] = function_exists('proc_open');
$checks['production with debug disabled'] = $app->isProduction() && ! config('app.debug');
$checks['shared host configured'] = config('tenancy.single_host') === 'crm.classifymarketing.com';
$checks['secure encrypted host-only sessions'] = config('session.secure') && config('session.encrypt') && config('session.domain') === null;
$checks['private app outside public_html'] = ! str_starts_with(realpath($base), realpath(__DIR__.'/public_html').DIRECTORY_SEPARATOR);
$checks['storage writable'] = is_writable($base.'/storage') && is_writable($base.'/bootstrap/cache');
$checks['built assets'] = is_file(__DIR__.'/public_html/build/manifest.json');
$checks['Chromium provisioned'] = is_string(config('boq.chromium_binary')) && is_executable(config('boq.chromium_binary'));
$checks['ClamAV and fresh definitions'] = app(CompanyDocumentScanner::class)->configured();
$checks['database cache/sessions/queues'] = config('cache.default') === 'database' && config('session.driver') === 'database' && config('queue.default') === 'database';
try {
    $database = DB::connection();
    $database->selectOne('SELECT VERSION() as version');
    $checks['database connection'] = true;
    $checks['imported business schema'] = Schema::hasTable('boq_templates') && Schema::hasTable('platform_users');
    echo "Database reachable. Run the supplied MariaDB acceptance checklist before release.\n";
} catch (Throwable) {
    $checks['database connection and imported schema'] = false;
}
foreach ($checks as $label => $pass) {
    echo ($pass ? 'PASS ' : 'FAIL ').$label.PHP_EOL;
}
echo "TLS, outbound email, actual PDF/scan, MariaDB integrity, capacity and browser acceptance still require hosted verification.\n";
exit(in_array(false, $checks, true) ? 1 : 0);
