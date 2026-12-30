<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$stateFile = $root.'/.tools/database.json';
if (file_exists($stateFile)) {
    echo "Database already bootstrapped; existing credentials preserved.\n";
    exit(0);
}
$pdo = new PDO('mysql:host=127.0.0.1;port=3307;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$secrets = ['root' => bin2hex(random_bytes(32)), 'local' => bin2hex(random_bytes(32)), 'test' => bin2hex(random_bytes(32))];
$pdo->exec("ALTER USER 'root'@'localhost' IDENTIFIED BY '".$secrets['root']."'");
foreach (['local', 'test'] as $scope) {
    $database = 'atelier_'.$scope;
    $user = 'atelier_'.$scope;
    $pdo->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("CREATE USER '$user'@'127.0.0.1' IDENTIFIED BY '".$secrets[$scope]."'");
    $pdo->exec("GRANT ALL PRIVILEGES ON `$database`.* TO '$user'@'127.0.0.1'");
    $envFile = $root.'/laravel/.env'.($scope === 'test' ? '.testing' : '');
    $env = file_get_contents($root.'/laravel/.env');
    $settings = [
        'APP_NAME' => '"Atelier BOQ"', 'APP_ENV' => $scope === 'test' ? 'testing' : 'local',
        'APP_DEBUG' => 'false', 'APP_URL' => 'http://app.atelier.test:8000',
        'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3307',
        'DB_DATABASE' => $database, 'DB_USERNAME' => $user, 'DB_PASSWORD' => $secrets[$scope],
        'CACHE_STORE' => 'database', 'SESSION_DRIVER' => 'database', 'QUEUE_CONNECTION' => 'database',
        'SESSION_DOMAIN' => 'null', 'SESSION_SECURE_COOKIE' => 'false',
        'MAIL_MAILER' => 'array', 'BCRYPT_ROUNDS' => '12',
        'PLATFORM_HOST' => 'admin.atelier.test', 'WORKSPACE_HOST' => 'app.atelier.test', 'FORMS_HOST' => 'forms.atelier.test',
    ];
    foreach ($settings as $key => $value) {
        $env = preg_match('/^#?\s*'.preg_quote($key, '/').'=/m', $env)
            ? preg_replace('/^#?\s*'.preg_quote($key, '/').'=.*$/m', $key.'='.$value, $env)
            : $env."\n$key=$value";
    }
    file_put_contents($envFile, $env."\n");
}
file_put_contents($stateFile, json_encode($secrets, JSON_PRETTY_PRINT));
echo 'MySQL '.$pdo->query('SELECT VERSION()')->fetchColumn().": isolated local/test schemas provisioned; secrets kept in ignored files.\n";
