<?php

namespace App\Domain\Platform\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class InfrastructureProbe implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 0;

    public int $timeout = 30;

    public function __construct(public string $runId, public bool $failFirst = false)
    {
        $this->onQueue('foundation');
    }

    public function handle(): void
    {
        DB::table('infrastructure_probes')->where('run_id', $this->runId)->increment('attempts');
        $attempts = DB::table('infrastructure_probes')->where('run_id', $this->runId)->value('attempts');
        if ($this->failFirst && $attempts === 1) {
            throw new RuntimeException('Intentional isolated infrastructure retry probe.');
        }
        DB::table('infrastructure_probes')->where('run_id', $this->runId)->update(['completed_at' => now()]);
    }
}
