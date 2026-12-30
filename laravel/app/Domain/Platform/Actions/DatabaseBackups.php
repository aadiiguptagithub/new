<?php

namespace App\Domain\Platform\Actions;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PDO;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\Process\Process;
use Throwable;

class DatabaseBackups
{
    public function configured(): bool
    {
        if (! extension_loaded('sodium') || ! function_exists('proc_open')) {
            return false;
        }

        return $this->key() !== null
            && in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    public function canRestore(): bool
    {
        $source = DB::connection()->getConfig();
        $database = config('backup.restore_database');
        $user = config('backup.restore_username');

        return $this->configured()
            && is_string($database)
            && preg_match('/\A(?:u[0-9]{4,16}_)?atelier_restore_[a-z0-9_]{1,40}\z/', $database) === 1
            && strcasecmp($database, (string) $source['database']) !== 0 && is_string($user) && $user !== ''
            && strcasecmp($user, (string) $source['username']) !== 0 && strcasecmp($user, 'root') !== 0 && filled(config('backup.restore_password'));
    }

    public function archives(): array
    {
        $directory = config('backup.directory');
        $paths = glob($directory.'/*.abq') ?: [];
        rsort($paths, SORT_STRING);

        return array_map(fn (string $path): array => [
            'id' => basename($path, '.abq'), 'size' => filesize($path), 'created' => filemtime($path),
            'verified' => is_file($path.'.verified'),
        ], array_slice($paths, 0, 100));
    }

    public function path(string $id): string
    {
        $id = strtoupper($id);
        if (! preg_match('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $id)) {
            throw new RuntimeException('Invalid backup reference.');
        }

        return config('backup.directory').'/'.$id.'.abq';
    }

    public function create(string $id): void
    {
        if (! $this->configured()) {
            throw new RuntimeException('Database backup is unavailable.');
        }
        Cache::lock('atelier:'.config('app.env').':database-backup', 145)->block(3, function () use ($id): void {
            $path = $this->path($id);
            if (is_file($path)) {
                return;
            }
            File::ensureDirectoryExists(dirname($path), 0700);
            $temporary = $path.'.'.bin2hex(random_bytes(8)).'.tmp';
            $file = fopen($temporary, 'xb');
            if ($file === false) {
                throw new RuntimeException('Cannot write the private backup file.');
            }
            try {
                [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($this->key());
                $this->write($file, 'ABQ1'.$header);
                $source = DB::connection()->getConfig();
                $dumpOptions = ['--single-transaction', '--quick', '--skip-lock-tables', '--no-tablespaces'];
                if (! $this->isMariaDbDump()) {
                    $dumpOptions[] = '--set-gtid-purged=OFF';
                    $dumpOptions[] = '--skip-column-statistics';
                }
                $dumpOptions = [...$dumpOptions, '--skip-add-drop-table', '--skip-triggers', '--hex-blob', '--', $source['database']];
                $dump = $this->process('dump', $source, $dumpOptions);
                $dump->run(function (string $type, string $bytes) use ($file, &$state, $dump): void {
                    if ($type === Process::OUT) {
                        foreach (str_split($bytes, 65536) as $chunk) {
                            $this->writeFrame($file, $state, $chunk);
                        }
                    }
                    $dump->clearOutput();
                    $dump->clearErrorOutput();
                });
                if (! $dump->isSuccessful()) {
                    throw new RuntimeException('MySQL backup did not complete.');
                }
                $this->writeFrame($file, $state, '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
                fclose($file);
                if (! rename($temporary, $path)) {
                    throw new RuntimeException('Cannot publish the encrypted backup.');
                }
            } finally {
                if (is_resource($file)) {
                    fclose($file);
                }
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }
        });
    }

    public function verifyRestore(string $id): void
    {
        if (! $this->canRestore() || ! is_file($this->path($id))) {
            throw new RuntimeException('An encrypted archive and an isolated restore database are required.');
        }
        Cache::lock('atelier:'.config('app.env').':database-restore', 145)->block(3, function () use ($id): void {
            $target = array_replace(DB::connection()->getConfig() ?? [], ['database' => config('backup.restore_database'),
                'username' => config('backup.restore_username'), 'password' => config('backup.restore_password'), 'url' => null]);
            config(['database.connections.backup_restore' => $target]);
            $restored = false;
            try {
                $schema = DB::connection('backup_restore');
                if ($schema->table('information_schema.tables')->where('TABLE_SCHEMA', $target['database'])->exists()) {
                    throw new RuntimeException('The isolated restore database must be empty.');
                }
                // From here on every table in it was put there by this check, so it is safe to clear afterwards.
                $restored = true;
                $mysql = $this->process('mysql', $target, ['--binary-mode', '--local-infile=0', '--skip-reconnect', '--database='.$target['database']]);
                $mysql->setInput($this->readArchive($id))->disableOutput()->run();
                if (! $mysql->isSuccessful() || $schema->table('migrations')->count() < 1) {
                    throw new RuntimeException('MySQL restore verification failed.');
                }
                File::replace($this->path($id).'.verified', now()->toIso8601String());
            } finally {
                if ($restored) {
                    $this->emptyRestoreDatabase((string) $target['database']);
                }
                DB::purge('backup_restore');
            }
        });
    }

    /**
     * Drop what a restore check loaded, so the next check finds the recovery database empty again.
     * If the recovery account may not drop tables the next check still reports the database as not empty.
     */
    private function emptyRestoreDatabase(string $database): void
    {
        try {
            $connection = DB::connection('backup_restore');
            $connection->statement('SET FOREIGN_KEY_CHECKS = 0');
            $tables = $connection->table('information_schema.tables')->where('TABLE_SCHEMA', $database)
                ->selectRaw('TABLE_NAME AS table_name, TABLE_TYPE AS table_type')->get();
            foreach ($tables as $table) {
                $connection->statement('DROP '.($table->table_type === 'VIEW' ? 'VIEW' : 'TABLE').' IF EXISTS `'.str_replace('`', '``', (string) $table->table_name).'`');
            }
            $connection->statement('SET FOREIGN_KEY_CHECKS = 1');
        } catch (Throwable) {
            // Nothing more to do here: the check itself already passed or failed on its own.
        }
    }

    public function prune(int $days): void
    {
        foreach (glob(config('backup.directory').'/*.abq') ?: [] as $path) {
            if (filemtime($path) < now()->subDays($days)->timestamp) {
                File::delete([$path, $path.'.verified']);
            }
        }
    }

    private function isMariaDbDump(): bool
    {
        $bin = (string) config('backup.dump', 'mysqldump');
        if (stripos(basename($bin), 'mariadb') !== false || DB::connection()->getDriverName() === 'mariadb') {
            return true;
        }
        try {
            $version = (string) (DB::selectOne('SELECT VERSION() AS v')->v ?? '');
            if (stripos($version, 'mariadb') !== false) {
                return true;
            }
        } catch (Throwable) {
            // Fall through to client binary check.
        }
        if (function_exists('proc_open')) {
            try {
                $probe = new Process([$bin, '--version'], timeout: 5);
                $probe->run();

                return stripos($probe->getOutput().' '.$probe->getErrorOutput(), 'mariadb') !== false;
            } catch (Throwable) {
                return false;
            }
        }

        return false;
    }

    private function process(string $binary, #[SensitiveParameter] array $connection, array $options): Process
    {
        if (! empty($connection['unix_socket'])) {
            $connectionOptions = ['--protocol=SOCKET', '--socket='.$connection['unix_socket']];
        } else {
            $connectionOptions = ['--protocol=TCP', '--host='.$connection['host'], '--port='.$connection['port']];
            if (! in_array($connection['host'], ['127.0.0.1', 'localhost', '::1'], true)) {
                $sslAttr = defined('Pdo\\Mysql::ATTR_SSL_CA') ? constant('Pdo\\Mysql::ATTR_SSL_CA') : PDO::MYSQL_ATTR_SSL_CA;
                $ca = $connection['options'][$sslAttr] ?? $connection['options'][PDO::MYSQL_ATTR_SSL_CA] ?? null;
                if (! is_string($ca) || ! is_file($ca)) {
                    throw new RuntimeException('Remote database backup requires a configured MySQL TLS CA.');
                }
                $sslFlag = $this->isMariaDbDump() ? '--ssl-verify-server-cert' : '--ssl-mode=VERIFY_IDENTITY';
                $connectionOptions = [...$connectionOptions, $sslFlag, '--ssl-ca='.$ca];
            }
        }

        return new Process([config('backup.'.$binary), '--no-defaults', '--default-character-set=utf8mb4', '--user='.$connection['username'],
            ...$connectionOptions, ...$options], null, ['MYSQL_PWD' => (string) $connection['password']], timeout: 100);
    }

    private function key(): ?string
    {
        if (! extension_loaded('sodium') || ! defined('SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES')) {
            return null;
        }
        $value = config('backup.key');
        $key = is_string($value) ? base64_decode($value, true) : false;

        return is_string($key) && strlen($key) === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES ? $key : null;
    }

    private function write($file, string $data): void
    {
        if (fwrite($file, $data) !== strlen($data)) {
            throw new RuntimeException('Cannot write the encrypted backup.');
        }
    }

    private function writeFrame($file, string &$state, string $data, int $tag = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE): void
    {
        $ciphertext = sodium_crypto_secretstream_xchacha20poly1305_push($state, $data, '', $tag);
        $this->write($file, pack('N', strlen($ciphertext)).$ciphertext);
    }

    private function readArchive(string $id): iterable
    {
        $file = fopen($this->path($id), 'rb');
        if ($file === false) {
            throw new RuntimeException('Cannot open the encrypted backup.');
        }
        try {
            if (fread($file, 4) !== 'ABQ1') {
                throw new RuntimeException('Invalid backup format.');
            }
            $header = fread($file, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $this->key());
            while (strlen($length = fread($file, 4)) === 4) {
                $size = unpack('N', $length)[1];
                if ($size < 17 || $size > 65553) {
                    break;
                }
                $chunk = fread($file, $size);
                $message = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $chunk);
                if ($message === false) {
                    break;
                }
                if ($message[1] === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL && $message[0] === '' && fread($file, 1) === '') {
                    return;
                }
                yield $message[0];
            }
            throw new RuntimeException('Backup authentication failed.');
        } catch (Throwable) {
            throw new RuntimeException('Cannot authenticate the encrypted backup.');
        } finally {
            fclose($file);
        }
    }
}
