<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

if (PHP_SAPI !== 'cli' || count($argv) !== 2) {
    exit(1);
}
$root = dirname(__DIR__);
$directory = realpath($argv[1]);
$privateRoot = realpath($root.'/artifacts/private');
if ($directory === false || dirname($directory) !== $privateRoot || ! str_starts_with(basename($directory), 'hostinger-')) {
    throw new RuntimeException('Owned private package required.');
}
require $root.'/laravel/vendor/autoload.php';
$app = require $root.'/laravel/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('local')) {
    throw new RuntimeException('Local verification only.');
}
$source = DB::connection();
$connection = $source->getConfig();
$localSecrets = json_decode(file_get_contents($root.'/.tools/database.json'), true, flags: JSON_THROW_ON_ERROR);
$restoreAdmin = new PDO('mysql:host='.$connection['host'].';port='.$connection['port'].';charset=utf8mb4', 'root', $localSecrets['root'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$name = 'atelier_package_verify_'.bin2hex(random_bytes(6));
$sql = $directory.'/private-app/database/existing-data.sql';
if (preg_match('/^(?:USE\s|(?:CREATE|DROP)\s+DATABASE\b)/mi', file_get_contents($sql))) {
    throw new RuntimeException('Dump must not select, create or drop a database.');
}
$defaults = $directory.'/.mysql-verify.cnf';
$escape = fn (string $value): string => '"'.str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', '\\n', '\\r'], $value).'"';
file_put_contents($defaults, "[client]\nhost=".$escape($connection['host'])."\nport=".(int) $connection['port']."\nuser=root\npassword=".$escape($localSecrets['root'])."\n");
$created = false;
try {
    $restoreAdmin->exec('CREATE DATABASE `'.$name.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $created = true;
    $restore = new Process([$root.'/.tools/mysql-8.4.13.1-winx64/bin/mysql.exe', '--defaults-extra-file='.$defaults, '--binary-mode', $name]);
    $stream = fopen($sql, 'rb');
    try {
        $restore->setInput($stream)->setTimeout(240)->run();
    } finally {
        fclose($stream);
    }
    if (! $restore->isSuccessful()) {
        throw new RuntimeException('Isolated MySQL import failed.');
    }
    $tables = $source->select('SELECT TABLE_NAME as name FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ?', [$connection['database'], 'BASE TABLE']);
    $rows = 0;
    foreach ($tables as $table) {
        if (! preg_match('/\A[a-z0-9_]+\z/i', $table->name)) {
            throw new RuntimeException('Unexpected table identifier.');
        }
        $original = (int) $source->selectOne('SELECT COUNT(*) AS total FROM `'.$table->name.'`')->total;
        $restored = (int) $restoreAdmin->query('SELECT COUNT(*) AS total FROM `'.$name.'`.`'.$table->name.'`')->fetchColumn();
        if ($original !== $restored) {
            throw new RuntimeException('Restored row counts differ. Refresh snapshot while source writes are paused.');
        }
        $rows += $restored;
    }
    $result = ['engine' => 'local MySQL 8.4', 'tables' => count($tables), 'rows' => $rows, 'countsMatch' => true, 'mariaDbVerified' => false];
} finally {
    unlink($defaults);
    if ($created && preg_match('/\Aatelier_package_verify_[a-f0-9]{12}\z/', $name) && $name !== $connection['database']) {
        $restoreAdmin->exec('DROP DATABASE `'.$name.'`');
    }
}
$result['ownedRestoreSchemaRemoved'] = true;
file_put_contents($directory.'/database-restore-check.json', json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
