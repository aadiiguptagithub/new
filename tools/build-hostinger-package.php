<?php

// CLI-only local packaging. The generated directory contains private customer data.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__.'/../laravel/vendor/autoload.php';

use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__);
$source = $root.'/laravel';
$app = require $source.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('local')) {
    throw new RuntimeException('Run packaging against the local development application only.');
}
$destination = $root.'/artifacts/private/hostinger-'.date('Ymd-His').'-'.bin2hex(random_bytes(3));
$private = $destination.'/private-app';
mkdir($private, 0700, true);

$copyTree = function (string $from, string $to) use (&$copyTree): void {
    if (is_link($from)) {
        throw new RuntimeException('Packaging does not follow symbolic links.');
    }
    if (is_dir($from)) {
        if (! is_dir($to)) {
            mkdir($to, 0700, true);
        }
        foreach (new DirectoryIterator($from) as $entry) {
            if (! $entry->isDot()) {
                $copyTree($entry->getPathname(), $to.'/'.$entry->getFilename());
            }
        }
    } else {
        $before = hash_file('sha256', $from);
        if (! copy($from, $to) || ! hash_equals($before, hash_file('sha256', $to)) || ! hash_equals($before, hash_file('sha256', $from))) {
            throw new RuntimeException('Source file changed during packaging. Retry with local writes paused.');
        }
    }
};

foreach (['app', 'config', 'resources', 'routes', 'database/migrations'] as $directory) {
    $copyTree($source.'/'.$directory, $private.'/'.$directory);
}
foreach (['artisan', 'composer.json', 'composer.lock', 'bootstrap/app.php', 'bootstrap/providers.php'] as $file) {
    if (! is_dir(dirname($private.'/'.$file))) {
        mkdir(dirname($private.'/'.$file), 0700, true);
    }
    $copyTree($source.'/'.$file, $private.'/'.$file);
}
foreach (['bootstrap/cache', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs', 'database/seeders', 'database/factories'] as $directory) {
    if (! is_dir($private.'/'.$directory)) {
        mkdir($private.'/'.$directory, 0700, true);
    }
}
$copyTree($source.'/storage/app', $private.'/storage/app');
$copyTree($source.'/public', $private.'/public');
if (is_file($private.'/public/hot')) {
    unlink($private.'/public/hot');
}
$copyTree($private.'/public', $destination.'/public_html');
$publicIndex = file_get_contents($source.'/public/index.php');
$publicIndex = str_replace("__DIR__.'/../", "__DIR__.'/../private-app/", $publicIndex);
$publicIndex = str_replace('$app->handleRequest(Request::capture());', '$app->usePublicPath(__DIR__);'.PHP_EOL.'$app->handleRequest(Request::capture());', $publicIndex);
file_put_contents($destination.'/public_html/index.php', $publicIndex);
file_put_contents($private.'/.htaccess', "Require all denied\n");

// Production dependencies are installed into the isolated copy, never the working app.
$composer = 'C:/ProgramData/ComposerSetup/bin/composer.phar';
$install = new Process([PHP_BINARY, $composer, 'install', '--no-dev', '--no-interaction', '--prefer-dist', '--no-scripts', '--optimize-autoloader', '--classmap-authoritative'], $private);
$install->setTimeout(600)->run();
file_put_contents($destination.'/dependency-install.log', $install->getOutput().$install->getErrorOutput());
if (! $install->isSuccessful()) {
    throw new RuntimeException('Production dependency installation failed. Inspect the private package log.');
}

// Retain the existing encryption key: imported encrypted settings and MFA depend on it.
$environment = file_get_contents($source.'/.env.example');
$values = [
    'APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'APP_KEY' => config('app.key'),
    'APP_URL' => 'https://crm.classifymarketing.com', 'WORKSPACE_HOST' => 'crm.classifymarketing.com',
    'SINGLE_HOST' => 'crm.classifymarketing.com',
    'PLATFORM_HOST' => 'crm.classifymarketing.com', 'FORMS_HOST' => 'crm.classifymarketing.com', 'WEBSITE_HOST' => 'crm.classifymarketing.com',
    'DB_HOST' => 'localhost', 'DB_PORT' => '3306', 'DB_DATABASE' => 'HOSTINGER_DATABASE_NAME',
    'DB_USERNAME' => 'HOSTINGER_DATABASE_USER', 'DB_PASSWORD' => '', 'LOG_LEVEL' => 'warning',
    'MAIL_MAILER' => 'log', 'PLATFORM_SMTP_ALLOWED_ENDPOINTS' => '',
];
foreach ($values as $key => $value) {
    $environment = preg_replace_callback('/^'.preg_quote($key, '/').'=.*$/m', fn () => $key.'='.$value, $environment);
}
file_put_contents($private.'/.env', $environment."\nDB_COLLATION=utf8mb4_unicode_ci\n");

$connection = config('database.connections.'.config('database.default'));
$defaults = $destination.'/.mysql-export.cnf';
$escape = fn (string $value): string => '"'.str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', '\\n', '\\r'], $value).'"';
file_put_contents($defaults, "[client]\nhost=".$escape($connection['host'])."\nport=".(int) $connection['port']."\nuser=".$escape($connection['username'])."\npassword=".$escape($connection['password'])."\n");
try {
    $dump = new Process([$root.'/.tools/mysql-8.4.13.1-winx64/bin/mysqldump.exe', '--defaults-extra-file='.$defaults,
        '--single-transaction', '--quick', '--skip-lock-tables', '--skip-add-locks', '--skip-add-drop-table', '--hex-blob', '--no-tablespaces', '--set-gtid-purged=OFF', '--column-statistics=0', '--skip-comments',
        '--result-file='.$private.'/database/existing-data.sql', $connection['database']]);
    $dump->setTimeout(180)->run();
    if (! $dump->isSuccessful()) {
        throw new RuntimeException('Database export failed. Source database was not changed.');
    }
} finally {
    unlink($defaults);
}
file_put_contents($destination.'/PACKAGE-STATUS.json', json_encode([
    'state' => 'prepared-not-production-certified', 'database' => 'Existing MySQL snapshot; MariaDB import not yet verified',
    'sourceDataUnchanged' => true, 'routingMode' => 'single-host-paths', 'containsPrivateDataAndEncryptionKey' => true,
    'databaseSha256' => hash_file('sha256', $private.'/database/existing-data.sql'),
    'requires' => ['Hostinger database credentials', 'TLS and domain routing', 'PHP CLI/cron', 'Chromium renderer', 'ClamAV and fresh definitions', 'MariaDB verification', 'hosted smoke/security/load gates'],
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo 'Private package prepared: '.$destination.PHP_EOL;
