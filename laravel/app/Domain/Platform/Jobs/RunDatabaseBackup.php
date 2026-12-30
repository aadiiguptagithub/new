<?php

namespace App\Domain\Platform\Jobs;

use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Platform\Actions\DatabaseBackups;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

class RunDatabaseBackup implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 125;

    public function __construct(public string $archive, public string $operation, public int $actor)
    {
        $this->onQueue('backups')->afterCommit();
    }

    public function handle(DatabaseBackups $backups, RecordPlatformAudit $audit): void
    {
        if (! PlatformUser::query()->whereKey($this->actor)->where('role', 'owner')->where('status', 'active')->whereNotNull('email_verified_at')->exists()) {
            return;
        }
        try {
            match ($this->operation) {
                'create' => $backups->create($this->archive),
                'restore' => $backups->verifyRestore($this->archive),
            };
        } catch (Throwable) {
            $audit->handle($this->actor, 'backup.'.$this->operation.'.failed', $this->archive);
            throw new RuntimeException('Database backup operation did not complete.');
        }
        $audit->handle($this->actor, 'backup.'.$this->operation.'.complete', $this->archive);
    }
}
