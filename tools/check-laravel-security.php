<?php

declare(strict_types=1);

use App\Domain\Identity\Panel;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

$root = __DIR__.'/../laravel';
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();
$app->make(HttpKernel::class);

$platform = Panel::Platform;
$workspace = Panel::Workspace;
$platformProvider = config('auth.guards.'.$platform->guard().'.provider');
$workspaceProvider = config('auth.guards.'.$workspace->guard().'.provider');
$hosts = [config('tenancy.platform_host'), config('tenancy.workspace_host'), config('tenancy.forms_host')];
$webMiddleware = app('router')->getMiddlewareGroups()['web'] ?? [];

$singleHost = config('tenancy.single_host');
$hostsDistinctOrSingleHost = (is_string($singleHost) && $singleHost !== '')
    || (count(array_unique($hosts)) === 3 && ! in_array('', $hosts, true));

$checks = [
    'debug_disabled' => config('app.debug') === false,
    'application_key_present' => is_string(config('app.key')) && config('app.key') !== '',
    'panel_hosts_distinct' => $hostsDistinctOrSingleHost,
    'panel_identity_providers_distinct' => is_string($platformProvider) && is_string($workspaceProvider) && $platformProvider !== $workspaceProvider,
    'panel_password_brokers_distinct' => config('auth.passwords.'.$platform->broker().'.table') !== config('auth.passwords.'.$workspace->broker().'.table'),
    'panel_cookies_distinct' => $platform->cookie() !== $workspace->cookie(),
    'session_host_only' => config('session.domain') === null,
    'session_http_only' => config('session.http_only') === true,
    'session_same_site' => in_array(config('session.same_site'), ['lax', 'strict'], true),
    'database_sessions' => config('session.driver') === 'database',
    'database_cache' => config('cache.default') === 'database',
    'database_queue' => config('queue.default') === 'database',
    'csrf_web_middleware' => collect($webMiddleware)->contains(fn ($middleware) => is_string($middleware) && is_a($middleware, PreventRequestForgery::class, true)),
];

if ($app->isProduction()) {
    $checks['session_encrypted_by_default'] = config('session.encrypt') === true;
    $checks['session_secure_cookie'] = config('session.secure') === true;
}

$passed = ! in_array(false, $checks, true);
echo json_encode([
    'environment' => $app->environment(),
    'scope' => 'Effective Laravel configuration in this CLI process',
    'checks' => $checks,
    'session_defaults' => [
        'encrypted' => config('session.encrypt') === true,
        'secure_cookie' => config('session.secure') === true,
        'panel_override' => 'HostBoundary enforces encrypted, host-only panel sessions',
    ],
    'passed' => $passed,
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;

exit($passed ? 0 : 1);
