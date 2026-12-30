<?php

namespace App\Domain\Platform\Actions;

use App\Console\Commands\RefreshSubscriptions;
use App\Domain\Retention\FreeLimitRules;
use App\Domain\WhatsApp\WhatsAppModule;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Tells whether the server's cron job is running, what waits for it, and how to add it on this server. */
final class CronHealth
{
    /** The cron job runs every minute; after this many quiet minutes it counts as stopped. */
    private const QUIET_MINUTES = 3;

    public function __construct(private PlatformSettings $settings, private DatabaseBackups $backups) {}

    /** Noted each time the cron job starts the scheduler. */
    public static function beat(): void
    {
        Cache::put('cron-beat', now()->timestamp, now()->addDays(60));
    }

    /** Noted after each scheduled task. */
    public static function ran(Event $task, bool $succeeded): void
    {
        $name = preg_match('/artisan[\'"]?\s+[\'"]?([a-z][\w:-]+)/i', (string) $task->command, $match) === 1 ? $match[1] : (string) $task->description;
        if ($name !== '') {
            Cache::put('cron-task:'.$name, ['at' => now()->timestamp, 'ok' => $succeeded], now()->addDays(60));
        }
    }

    /** @return array{state: 'running'|'stopped'|'never', at: ?Carbon} */
    public function status(): array
    {
        $beat = Cache::get('cron-beat');
        if (! is_int($beat)) {
            return ['state' => 'never', 'at' => null];
        }
        $at = Carbon::createFromTimestamp($beat);

        return ['state' => $at->gte(now()->subMinutes(self::QUIET_MINUTES)) ? 'running' : 'stopped', 'at' => $at];
    }

    /**
     * Everything that depends on the cron job.
     *
     * @return list<array{name: string, about: string, every: string, waiting: int, last: ?array{at: Carbon, ok: bool}, alone: ?string, off: bool}>
     */
    public function tasks(): array
    {
        $queues = DB::table(config('queue.connections.database.table'))->selectRaw('queue, COUNT(*) AS waiting')->groupBy('queue')->pluck('waiting', 'queue');
        $jobs = static fn (string ...$names): int => (int) array_sum(array_map(static fn (string $name): int => (int) ($queues[$name] ?? 0), $names));
        $policy = $this->settings->read('backup');

        return [
            $this->task('Emails', 'Invitations, password resets, invoices, renewal notices and quotation emails.', 'Every minute', 'platform:send-saas-emails',
                $jobs('mail', 'notifications') + DB::table('saas_email_outbox')->whereIn('state', ['pending', 'sending'])->count()),
            $this->task('Subscription renewals', 'Moves a subscription to its grace period or to expired on time.', 'Every minute', 'subscriptions:refresh', RefreshSubscriptions::due()->count()),
            $this->task('Data above the Free limit', 'Warns companies without a paid plan, and deletes old data when you chose that.', 'Every hour', 'plans:over-limit', 0, off: ! app(FreeLimitRules::class)->on()),
            $this->task('Online payment updates', 'Reads payment messages received from Razorpay.', 'Every minute', 'billing:process-webhooks',
                DB::table('billing_webhook_inbox')->where('status', 'pending')->count()),
            $this->task('Automatic backup', 'Saves an encrypted copy of the database.', 'Once a day', 'platform:backup-scheduled', $jobs('backups'), off: ! ($policy['backup_enabled'] ?? false)),
            $this->task('PDF and document work', 'Prepares quotation PDFs and checks uploaded documents.', 'Every minute', 'quotations:recover', $jobs('documents', 'foundation', 'default')),
            $this->task('Meta leads', 'Brings in new Facebook and Instagram form leads.', 'Every minute', 'meta:recover-leads', $jobs('integrations'),
                'Without cron: every 5 minutes, but only while somebody uses the website or a panel.'),
            $this->task('WhatsApp', 'Starts scheduled campaigns, sends their messages and fetches received files.', 'Every minute', 'whatsapp:work', $jobs('whatsapp'),
                'Works without cron while someone has a WhatsApp page open.', ! WhatsAppModule::enabled()),
            $this->task('Clean-up', 'Removes expired links, old logs and unused files.', 'Every hour', 'foundation:prune', 0),
        ];
    }

    /** @return array{name: string, about: string, every: string, waiting: int, last: ?array{at: Carbon, ok: bool}, alone: ?string, off: bool} */
    private function task(string $name, string $about, string $every, string $command, int $waiting, ?string $alone = null, bool $off = false): array
    {
        $last = Cache::get('cron-task:'.$command);

        return ['name' => $name, 'about' => $about, 'every' => $every, 'waiting' => $waiting, 'alone' => $alone, 'off' => $off,
            'last' => is_array($last) ? ['at' => Carbon::createFromTimestamp((int) $last['at']), 'ok' => (bool) $last['ok']] : null];
    }

    /**
     * Services the scheduled work needs, with what is still missing.
     *
     * @return list<array{name: string, ready: bool, note: string, section: ?string}>
     */
    public function connections(): array
    {
        $state = $this->status()['state'];
        $rows = [
            ['name' => 'Cron job', 'ready' => $state === 'running', 'section' => null, 'note' => match ($state) {
                'running' => 'Your server starts the scheduled work every minute.',
                'stopped' => 'It ran before but has stopped. Check that the cron job still exists on your hosting.',
                default => 'Not seen yet. Add it with the steps below.',
            }],
            ['name' => 'Email (SMTP)', 'ready' => $this->settings->mailReady(), 'section' => 'smtp',
                'note' => $this->settings->mailReady() ? 'Emails can be sent.' : 'Add and test your SMTP details, otherwise no email leaves the server.'],
            ['name' => 'Backup key', 'ready' => $this->backups->configured(), 'section' => 'backup',
                'note' => $this->backups->configured() ? 'Backups can be encrypted and saved.' : 'Set BACKUP_ENCRYPTION_KEY in the .env file on the server before switching backups on.'],
        ];
        if (! function_exists('proc_open')) {
            $rows[] = ['name' => 'PHP proc_open', 'ready' => false, 'section' => null, 'note' => 'It is switched off in PHP. Allow it for your PHP version, because scheduled work starts its own processes.'];
        }

        return $rows;
    }

    public function failedJobs(): int
    {
        return DB::table(config('queue.failed.table', 'failed_jobs'))->where('failed_at', '>=', now()->subDays(7))->count();
    }

    /** @return array{host: 'hostinger'|'vps'|'local', php: string, version: string, folder: string, owner: string, hostinger: string, crontab: string, check: string} */
    public function setup(): array
    {
        $folder = str_replace('\\', '/', base_path());
        $php = $this->phpProgram();
        $owner = function_exists('posix_getpwuid') ? (string) (posix_getpwuid((int) fileowner(base_path()))['name'] ?? '') : '';
        $quote = static fn (string $path): string => preg_match('#\A[\w/.:-]+\z#', $path) === 1 ? $path : '"'.$path.'"';

        return [
            'host' => match (true) {
                PHP_OS_FAMILY === 'Windows' => 'local',
                preg_match('#\A/home/u\d+/domains/#', $folder) === 1 => 'hostinger',
                default => 'vps',
            },
            'php' => $php, 'version' => PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION, 'folder' => $folder,
            'owner' => $owner !== '' ? $owner : 'www-data',
            'hostinger' => $quote($php).' '.$quote($folder.'/artisan').' schedule:run',
            'crontab' => '* * * * * cd '.$quote($folder).' && '.$quote($php).' artisan schedule:run >> /dev/null 2>&1',
            'check' => $quote($php).' '.$quote($folder.'/artisan').' schedule:list',
        ];
    }

    /** The command-line PHP of the version this site runs on; web servers often run a different program such as lsphp. */
    private function phpProgram(): string
    {
        $binary = str_replace('\\', '/', PHP_BINARY);
        if (PHP_OS_FAMILY === 'Windows') {
            return $binary;
        }
        $version = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;
        $short = PHP_MAJOR_VERSION.PHP_MINOR_VERSION;
        $choices = [dirname($binary).'/php', "/opt/alt/php{$short}/usr/bin/php", "/opt/cpanel/ea-php{$short}/root/usr/bin/php",
            "/usr/bin/php{$version}", "/usr/local/bin/php{$version}"];
        foreach ($choices as $choice) {
            // Some hosts hide these folders from PHP; the check then simply answers no.
            if (@is_executable($choice)) {
                return $choice;
            }
        }

        return str_contains($binary, '/opt/alt/') ? dirname($binary).'/php' : '/usr/bin/php';
    }
}
