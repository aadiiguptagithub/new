<?php

namespace App\Console\Commands;

use App\Domain\Platform\Actions\DatabaseBackups;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

class ScheduledDatabaseBackup extends Command
{
    protected $signature = 'platform:backup-scheduled';

    protected $description = 'Create scheduled encrypted platform database backups';

    public function handle(DatabaseBackups $backups, PlatformSettings $settings, RecordPlatformAudit $audit): int
    {
        $policy = $settings->read('backup');
        if (! ($policy['backup_enabled'] ?? false) || (($policy['backup_frequency'] ?? 'daily') === 'weekly' && ! now()->isSunday())) {
            return self::SUCCESS;
        }
        $id = (string) Str::ulid();
        try {
            $backups->create($id);
            $backups->prune((int) ($policy['backup_retention'] ?? 30));
            $audit->handle(null, 'backup.scheduled.complete', $id);
        } catch (Throwable) {
            $audit->handle(null, 'backup.scheduled.failed', $id);
            $this->error('Scheduled backup did not complete.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
