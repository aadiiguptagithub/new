<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class LockProbe extends Command
{
    protected $signature = 'foundation:lock-probe {key} {--hold=0}';

    protected $description = 'Check an atomic database lock in isolated local/test processes';

    public function handle(): int
    {
        if (! app()->environment(['local', 'testing'])) {
            return self::FAILURE;
        }
        $lock = Cache::lock('atelier:'.app()->environment().':platform:probe:'.hash('sha256', $this->argument('key')), 30);
        if (! $lock->get()) {
            $this->line('Contended');

            return self::FAILURE;
        }
        try {
            $this->line('Acquired');
            usleep(min(10000, max(0, (int) $this->option('hold'))) * 1000);
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}
