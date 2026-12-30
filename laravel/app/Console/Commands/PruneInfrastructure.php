<?php

namespace App\Console\Commands;

use App\Domain\Identity\Panel;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneInfrastructure extends Command
{
    protected $signature = 'foundation:prune';

    protected $description = 'Bounded pruning of expired infrastructure, preserving live locks and pending jobs';

    public function handle(): int
    {
        foreach (['cache', 'cache_locks'] as $table) {
            DB::table($table)->where('expiration', '<', now()->timestamp)->limit(1000)->delete();
        }
        $sessions = DB::connection(config('session.connection'))->table(config('session.table'));
        (clone $sessions)->where('panel', Panel::Platform->value)
            ->where('last_activity', '<', now()->subMinutes(Panel::Platform->idleTimeoutMinutes())->timestamp)->limit(1000)->delete();
        $sessions->where('last_activity', '<', now()->subDay()->timestamp)->limit(1000)->delete();
        DB::table('infrastructure_probes')->where('created_at', '<', now()->subDays(7))->limit(1000)->delete();
        $this->info('Expired infrastructure pruned in bounded batches.');

        return self::SUCCESS;
    }
}
