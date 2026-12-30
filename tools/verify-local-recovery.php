<?php

use App\Domain\Crm\ClientDocuments;
use App\Domain\Platform\Actions\DatabaseBackups;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../laravel/vendor/autoload.php';
$app = require __DIR__.'/../laravel/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || DB::connection()->getDriverName() !== 'mysql' || ! str_ends_with(DB::connection()->getDatabaseName(), '_test')
    || DB::connection()->getConfig('host') !== '127.0.0.1' || (int) DB::connection()->getConfig('port') !== 3307) {
    throw new RuntimeException('Existing loopback MySQL test source on port3307 required.');
}

$root = dirname(__DIR__);
$run = bin2hex(random_bytes(8));
$target = 'atelier_restore_d7_'.$run;
$restoreUser = 'd7r_'.bin2hex(random_bytes(6));
$restorePassword = bin2hex(random_bytes(32));
$key = random_bytes(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES);
$directory = $root.'/.tools/day7-recovery-'.$run;
$reportName = getenv('ATELIER_RECOVERY_REPORT') ?: 'verification.json';
if (! preg_match('/\A[a-z][a-z0-9-]{0,80}\.json\z/', $reportName)) {
    throw new RuntimeException('A safe recovery report basename is required.');
}
$reportRelativePath = 'artifacts/test-reports/day-07/local-recovery/'.$reportName;
$reportPath = $root.'/'.$reportRelativePath;
if (! is_dir(dirname($reportPath))) {
    mkdir(dirname($reportPath), 0700, true);
}
$report = ['scope' => 'Independent local recovery verification on existing test source; not D7-C acceptance, hosted/offsite backup or staging deployment', 'sourceReset' => false, 'sourceCredentialsChanged' => false, 'targetPreexisted' => false, 'passed' => false, 'cleanup' => false];
$createdDatabase = $createdUser = $createdDirectory = false;
$tenant = $user = $client = $document = null;
$phase = 'initialization';
$admin = null;
$credentialDigests = [];
foreach ([$root.'/laravel/.env', $root.'/laravel/.env.testing', $root.'/.tools/database.json'] as $credentialFile) {
    $credentialDigests[$credentialFile] = hash_file('sha256', $credentialFile);
}

/** @return array<string, array{rows: int, digest: string}> */
function recoveryDigests(PDO $pdo, #[SensitiveParameter] string $key): array
{
    $result = [];
    $volatile = ['cache', 'cache_locks', 'sessions', 'jobs', 'failed_jobs', 'job_batches'];
    foreach ($pdo->query('SHOW FULL TABLES WHERE Table_type = \'BASE TABLE\'')->fetchAll(PDO::FETCH_NUM) as $row) {
        $table = $row[0];
        if (! preg_match('/\A[a-z][a-z0-9_]+\z/', $table)) {
            throw new RuntimeException('Unexpected table identifier.');
        }
        if (in_array($table, $volatile, true)) {
            continue;
        }
        $rows = [];
        foreach ($pdo->query('SELECT * FROM `'.$table.'`', PDO::FETCH_ASSOC) as $record) {
            $rows[] = hash_hmac('sha256', json_encode($record, JSON_THROW_ON_ERROR), $key);
        }
        sort($rows, SORT_STRING);
        $result[$table] = ['rows' => count($rows), 'digest' => hash_hmac('sha256', implode('', $rows), $key)];
    }
    ksort($result);

    return $result;
}

try {
    $beforeFixture = recoveryDigests(DB::connection()->getPdo(), $key);
    $phase = 'controlled_private_file_fixture';
    $tenant = Tenant::create(['name' => 'Disposable recovery fixture', 'slug' => 'd7-recovery-'.$run]);
    $user = User::factory()->create(['password' => bin2hex(random_bytes(32))]);
    $client = DB::table('clients')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::ulid(), 'name' => 'Recovery fixture client', 'created_by' => $user->id, 'created_at' => now(), 'updated_at' => now()]);
    $document = (string) Str::ulid();
    $contents = "%PDF-1.4\nSynthetic private recovery fixture\n%%EOF\n";
    DB::table('client_documents')->insert(['tenant_id' => $tenant->id, 'public_id' => $document, 'client_id' => $client, 'label' => 'Recovery fixture', 'category' => 'other', 'extension' => 'pdf', 'mime' => 'application/pdf', 'size_bytes' => strlen($contents), 'digest' => hash('sha256', $contents), 'uploaded_by' => $user->id, 'state' => 'quarantine', 'created_at' => now(), 'updated_at' => now()]);
    app(ClientDocuments::class)->disk()->put($tenant->id.'/'.$document, $contents);
    $expected = recoveryDigests(DB::connection()->getPdo(), $key);

    $phase = 'new_target_provision';
    $credentials = json_decode(file_get_contents($root.'/.tools/database.json'), true, flags: JSON_THROW_ON_ERROR);
    $admin = new PDO('mysql:host=127.0.0.1;port=3307;charset=utf8mb4', 'root', $credentials['root'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    unset($credentials);
    if (! preg_match('/\Aatelier_restore_d7_[a-f0-9]{16}\z/', $target) || ! preg_match('/\Ad7r_[a-f0-9]{12}\z/', $restoreUser)) {
        throw new RuntimeException('Invalid owned target identifiers.');
    }
    $check = $admin->prepare('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = ?');
    $check->execute([$target]);
    if ((int) $check->fetchColumn() !== 0) {
        throw new RuntimeException('Restore target must not exist.');
    }
    $admin->exec('CREATE DATABASE `'.$target.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $createdDatabase = true;
    $admin->exec("CREATE USER '$restoreUser'@'127.0.0.1' IDENTIFIED BY '$restorePassword'");
    $createdUser = true;
    $admin->exec("GRANT ALL PRIVILEGES ON `$target`.* TO '$restoreUser'@'127.0.0.1'");
    if (file_exists($directory) || ! mkdir($directory, 0700, true)) {
        throw new RuntimeException('A fresh private fixture directory is required.');
    }
    $createdDirectory = true;
    config(['backup.directory' => $directory, 'backup.key' => base64_encode($key), 'backup.dump' => $root.'/.tools/mysql-8.4.13.1-winx64/bin/mysqldump.exe',
        'backup.mysql' => $root.'/.tools/mysql-8.4.13.1-winx64/bin/mysql.exe', 'backup.restore_database' => $target, 'backup.restore_username' => $restoreUser, 'backup.restore_password' => $restorePassword]);
    $backup = app(DatabaseBackups::class);
    if (! $backup->configured() || ! $backup->canRestore()) {
        throw new RuntimeException('Guarded recovery configuration rejected.');
    }

    $phase = 'encrypted_backup';
    $archive = (string) Str::ulid();
    $snapshotAt = microtime(true);
    $backup->create($archive);
    $backupSeconds = microtime(true) - $snapshotAt;
    $report['encryptedArchive'] = ['format' => 'Application ABQ1 secretstream authenticated archive', 'bytes' => filesize($backup->path($archive)), 'seconds' => $backupSeconds, 'plaintextDumpWritten' => false];
    $phase = 'wrong_key_rejection';
    config(['backup.key' => base64_encode(random_bytes(32))]);
    $rejected = false;
    try {
        $backup->verifyRestore($archive);
    } catch (RuntimeException) {
        $rejected = true;
    }
    if (! $rejected) {
        throw new RuntimeException('Wrong backup key was accepted.');
    }
    config(['backup.key' => base64_encode($key)]);
    $phase = 'ciphertext_tamper_rejection';
    $tampered = (string) Str::ulid();
    $bytes = file_get_contents($backup->path($archive));
    $bytes[64] = chr(ord($bytes[64]) ^ 1);
    file_put_contents($backup->path($tampered), $bytes);
    unset($bytes);
    $tamperRejected = false;
    try {
        $backup->verifyRestore($tampered);
    } catch (RuntimeException) {
        $tamperRejected = true;
    }
    if (! $tamperRejected) {
        throw new RuntimeException('Tampered archive was accepted.');
    }

    $phase = 'actual_mysql_restore';
    $restoreAt = microtime(true);
    $backup->verifyRestore($archive);
    $restoreSeconds = microtime(true) - $restoreAt;
    $restored = new PDO('mysql:host=127.0.0.1;port=3307;dbname='.$target.';charset=utf8mb4', $restoreUser, $restorePassword, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $restoredState = recoveryDigests($restored, $key);
    if ($expected !== $restoredState) {
        throw new RuntimeException('Business table content mismatch after restore.');
    }
    $nonemptyRejected = false;
    try {
        $backup->verifyRestore($archive);
    } catch (RuntimeException) {
        $nonemptyRejected = true;
    }
    if (! $nonemptyRejected) {
        throw new RuntimeException('Nonempty target overwrite was allowed.');
    }

    $phase = 'representative_private_file_recovery';
    // Representative private-file recovery: separate encrypted local fixture,
    // never a claim that production/offsite file backup is configured.
    $fileKey = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $privateBytes = app(ClientDocuments::class)->disk()->get($tenant->id.'/'.$document);
    $sealed = sodium_crypto_secretbox($privateBytes, $nonce, $fileKey);
    file_put_contents($directory.'/private-fixture.enc', $nonce.$sealed);
    $stored = file_get_contents($directory.'/private-fixture.enc');
    $recovered = sodium_crypto_secretbox_open(substr($stored, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($stored, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $fileKey);
    if (! is_string($recovered) || ! hash_equals(hash('sha256', $privateBytes), hash('sha256', $recovered))) {
        throw new RuntimeException('Private fixture bytes did not recover.');
    }
    $restoredFile = $directory.'/recovered-private-fixture.pdf';
    if (file_put_contents($restoredFile, $recovered) !== strlen($recovered) || ! hash_equals(hash('sha256', $privateBytes), hash_file('sha256', $restoredFile))) {
        throw new RuntimeException('Recovered file on disk did not match.');
    }
    $report['restore'] = ['businessTablesCompared' => count($expected), 'businessRowsCompared' => array_sum(array_column($expected, 'rows')), 'allBusinessContentMatched' => true,
        'volatileInfrastructureContentEqualityAsserted' => false, 'volatileReason' => 'Backup lock/session/cache/queue contents are point-in-time operational data; schema is restored but equality to later live infrastructure is not claimed.',
        'seconds' => $restoreSeconds, 'observedSnapshotAgeAtRestoreSeconds' => $restoreAt - $snapshotAt, 'productionRpoRtoSlaPassed' => false,
        'wrongKeyRejected' => $rejected, 'tamperRejected' => $tamperRejected, 'nonemptyTargetRejected' => $nonemptyRejected];
    $report['privateFile'] = ['actualPrivateDiskFixtureUsed' => true, 'encryptedCopyAndRecoveredFileCompared' => true, 'quarantineStatePreservedInDatabaseSnapshot' => true, 'productionPrivateFileBackupImplemented' => false, 'offsiteVerified' => false];
    $report['passed'] = true;
} catch (Throwable $error) {
    $report['failure'] = ['phase' => $phase, 'type' => $error::class, 'details' => 'Sensitive exception/SQL/connection contents intentionally not exported.'];
} finally {
    $restored = null;
    DB::purge('backup_restore');
    $cleanupOk = true;
    $attempt = function (callable $operation) use (&$cleanupOk): void {
        try {
            $operation();
        } catch (Throwable) {
            $cleanupOk = false;
        }
    };
    $attempt(function () use ($createdDatabase, $target, $admin): void {
        if ($createdDatabase && preg_match('/\Aatelier_restore_d7_[a-f0-9]{16}\z/', $target)) {
            $admin->exec('DROP DATABASE `'.$target.'`');
        }
    });
    $attempt(function () use ($createdUser, $restoreUser, $admin): void {
        if ($createdUser && preg_match('/\Ad7r_[a-f0-9]{12}\z/', $restoreUser)) {
            $admin->exec("DROP USER '$restoreUser'@'127.0.0.1'");
        }
    });
    $attempt(function () use ($tenant, $document, $run): void {
        if ($tenant !== null) {
            $disk = app(ClientDocuments::class)->disk();
            $disk->delete($tenant->id.'/'.$document);
            if ($disk->exists($tenant->id.'/'.$document)) {
                throw new RuntimeException('Private source fixture cleanup failed.');
            }
            DB::table('client_documents')->where('tenant_id', $tenant->id)->delete();
            DB::table('clients')->where('tenant_id', $tenant->id)->delete();
            DB::table('tenants')->where('id', $tenant->id)->where('slug', 'd7-recovery-'.$run)->delete();
        }
    });
    $attempt(function () use ($user): void {
        if ($user !== null) {
            DB::table('users')->where('id', $user->id)->delete();
        }
    });
    // Exact same-run private files only. No recursive delete or broad cleanup.
    $attempt(function () use ($createdDirectory, $directory, $root): void {
        if (! $createdDirectory) {
            return;
        }
        $expected = realpath($root.'/.tools').DIRECTORY_SEPARATOR.basename($directory);
        if (realpath($directory) !== $expected) {
            throw new RuntimeException('Private cleanup path no longer matches.');
        }
        foreach (glob($directory.'/*') ?: [] as $file) {
            if (is_file($file) && preg_match('/\A(?:[0-7][0-9A-HJKMNP-TV-Z]{25}\.abq(?:\.verified)?|private-fixture\.enc|recovered-private-fixture\.pdf)\z/', basename($file))) {
                if (! @unlink($file)) {
                    throw new RuntimeException('Owned private artifact deletion failed.');
                }
            }
        }
        if (count(scandir($directory)) !== 2 || ! @rmdir($directory) || is_dir($directory)) {
            throw new RuntimeException('Private artifact directory was not removed.');
        }
    });
    if (isset($beforeFixture)) {
        $report['sourceBusinessStatePreserved'] = $beforeFixture === recoveryDigests(DB::connection()->getPdo(), $key);
    }
    $report['credentialFilesBytePreserved'] = true;
    foreach ($credentialDigests as $credentialFile => $digest) {
        $report['credentialFilesBytePreserved'] = $report['credentialFilesBytePreserved'] && hash_equals($digest, hash_file('sha256', $credentialFile));
    }
    $report['cleanup'] = $cleanupOk;
    $report['passed'] = $report['passed'] && $cleanupOk && ($report['sourceBusinessStatePreserved'] ?? false) && $report['credentialFilesBytePreserved'];
    file_put_contents($reportPath, json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
}
echo json_encode(['passed' => $report['passed'], 'cleanup' => $report['cleanup'], 'sourcePreserved' => $report['sourceBusinessStatePreserved'] ?? false, 'report' => $reportRelativePath], JSON_THROW_ON_ERROR);
exit($report['passed'] && $report['cleanup'] && ($report['sourceBusinessStatePreserved'] ?? false) ? 0 : 1);
