<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// Temporary synthetic request diagnostics, outside the public document root.
// No SQL text, bindings, request contents or identity enter response headers.
if (getenv('APP_ENV') !== 'testing' || getenv('ATELIER_LOAD_DIAGNOSTICS') !== '1'
    || ! preg_match('/\Ad7a-load-[a-z0-9]+\.json\z/', getenv('ATELIER_LOAD_FIXTURE') ?: '')
    || ! in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(503);
    exit;
}

$started = hrtime(true);
require __DIR__.'/../laravel/vendor/autoload.php';
$autoloaded = hrtime(true);
$app = require __DIR__.'/../laravel/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
if (! $app->environment('testing')) {
    http_response_code(503);
    exit;
}
$booted = hrtime(true);
$queries = 0;
$sqlMilliseconds = 0.0;
DB::listen(function (QueryExecuted $event) use (&$queries, &$sqlMilliseconds): void {
    $queries++;
    $sqlMilliseconds += $event->time;
});
$request = Request::capture();
$response = $kernel->handle($request);
$handled = hrtime(true);
$response->headers->set('Server-Timing', sprintf('autoload;dur=%.3f, boot;dur=%.3f, handle;dur=%.3f, sql;dur=%.3f', ($autoloaded - $started) / 1e6, ($booted - $autoloaded) / 1e6, ($handled - $booted) / 1e6, $sqlMilliseconds));
$response->headers->set('X-Fixture-Query-Count', (string) $queries);
$response->headers->set('X-Fixture-Opcache', function_exists('opcache_get_status') && opcache_get_status(false) !== false ? 'enabled' : 'disabled');
$response->send();
$kernel->terminate($request, $response);
