<?php

namespace App\Console\Commands;

use App\Domain\Retention\FreeLimitCountdown;
use Illuminate\Console\Command;

class FollowOverLimitCompanies extends Command
{
    protected $signature = 'plans:over-limit';

    protected $description = 'Warn companies without a paid plan that keep more than the Free plan allows, and delete their oldest data when SaaS Admin chose that';

    public function handle(FreeLimitCountdown $countdown): int
    {
        $result = $countdown->run();
        $this->info("Above the Free limit: {$result['following']}. Stopped: {$result['stopped']}. Cleaned: {$result['cleaned']}.");

        return self::SUCCESS;
    }
}
