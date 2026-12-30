<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FoundationHealth extends Command
{
    protected $signature = 'foundation:health';

    protected $description = 'Verify database-backed foundation without exposing credentials';

    public function handle(): int
    {
        foreach (['cache.default', 'session.driver', 'queue.default'] as $key) {
            if (config($key) !== 'database') {
                $this->error($key.' must be database.');

                return self::FAILURE;
            }
        }
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->error('Real MySQL is required.');

            return self::FAILURE;
        }
        foreach (['cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->error('Missing infrastructure table: '.$table);

                return self::FAILURE;
            }
        }
        $this->info('Database cache, locks, sessions and queue tables verified.');

        return self::SUCCESS;
    }
}
