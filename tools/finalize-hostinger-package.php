<?php

use Symfony\Component\Process\Process;

if (PHP_SAPI !== 'cli' || count($argv) !== 2) {
    exit(1);
}
$root = dirname(__DIR__);
$destination = realpath($argv[1]);
$privateRoot = realpath($root.'/artifacts/private');
if ($destination === false || ! str_starts_with($destination, $privateRoot.DIRECTORY_SEPARATOR.'hostinger-') || dirname($destination) !== $privateRoot) {
    throw new RuntimeException('An existing owned private Hostinger package is required.');
}
require $root.'/laravel/vendor/autoload.php';
$copy = function (string $from, string $to) use (&$copy): void {
    if (is_link($from)) {
        throw new RuntimeException('Symbolic link refused.');
    }
    if (is_dir($from)) {
        if (! is_dir($to)) {
            mkdir($to, 0700, true);
        }
        foreach (new DirectoryIterator($from) as $entry) {
            if (! $entry->isDot()) {
                $copy($entry->getPathname(), $to.'/'.$entry->getFilename());
            }
        }
    } elseif (! copy($from, $to) || hash_file('sha256', $from) !== hash_file('sha256', $to)) {
        throw new RuntimeException('Package copy verification failed.');
    }
};
foreach (['app', 'config', 'routes', 'resources'] as $directory) {
    $copy($root.'/laravel/'.$directory, $destination.'/private-app/'.$directory);
}
$copy($root.'/laravel/bootstrap/app.php', $destination.'/private-app/bootstrap/app.php');
$copy($root.'/laravel/public/build', $destination.'/private-app/public/build');
$copy($root.'/laravel/public/build', $destination.'/public_html/build');
$fontPath = 'node_modules/@fontsource-variable/outfit/files';
$copy($root.'/laravel/'.$fontPath, $destination.'/private-app/'.$fontPath);
$copy(__DIR__.'/hostinger-preflight.php', $destination.'/hostinger-preflight.php');
$copy(__DIR__.'/hostinger-start-here.txt', $destination.'/START-HERE.txt');
$envPath = $destination.'/private-app/.env';
$env = file_get_contents($envPath);
foreach (['PLATFORM_HOST', 'FORMS_HOST', 'WEBSITE_HOST', 'WORKSPACE_HOST'] as $key) {
    $env = preg_replace('/^'.$key.'=.*$/m', $key.'=crm.classifymarketing.com', $env);
}
if (preg_match('/^SINGLE_HOST=/m', $env)) {
    $env = preg_replace('/^SINGLE_HOST=.*$/m', 'SINGLE_HOST=crm.classifymarketing.com', $env);
} else {
    $env .= "\nSINGLE_HOST=crm.classifymarketing.com\n";
}
file_put_contents($envPath, $env);
foreach ([['package:discover', '--no-interaction'], ['route:list', '--json'], ['route:cache'], ['route:clear'], ['view:cache'], ['view:clear']] as $arguments) {
    $process = new Process([PHP_BINARY, 'artisan', ...$arguments], $destination.'/private-app');
    $process->setTimeout(120)->run();
    if (! $process->isSuccessful()) {
        file_put_contents($destination.'/package-boot-failure.log', $process->getOutput().$process->getErrorOutput());
        throw new RuntimeException('Packaged production application failed to boot. Inspect the private log.');
    }
    if ($arguments[0] === 'route:list') {
        $routes = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $paths = array_column($routes, 'uri', 'name');
        if (($paths['workspace.login'] ?? null) !== 'app/login' || ($paths['platform.login'] ?? null) !== 'saas-admin/login' || ($paths['public.widget.show'] ?? null) !== 'forms/widget/{form}') {
            throw new RuntimeException('Packaged single-host route verification failed.');
        }
    }
}
$status = json_decode(file_get_contents($destination.'/PACKAGE-STATUS.json'), true, flags: JSON_THROW_ON_ERROR);
$status['routingChoicePending'] = false;
$status['routingMode'] = 'single-host-paths';
$status['productionOnlyDependenciesBoot'] = 'pass';
$status['publicPaths'] = ['website' => '/', 'workspace' => '/app', 'platform' => '/saas-admin', 'forms' => '/forms'];
file_put_contents($destination.'/PACKAGE-STATUS.json', json_encode($status, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo "Packaged production dependencies and all single-host route prefixes verified.\n";
