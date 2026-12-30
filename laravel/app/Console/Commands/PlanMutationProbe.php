<?php

namespace App\Console\Commands;

use App\Domain\Entitlements\Actions\ManagePlanCatalogue;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Models\PlatformUser;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('plans:mutation-probe {actor} {operation} {payload}')]
#[Description('Exercise isolated test-schema plan mutation concurrency')]
class PlanMutationProbe extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(ManagePlanCatalogue $catalogue): int
    {
        if (! app()->environment('testing') || ! str_ends_with((string) config('database.connections.mysql.database'), '_test')) {
            $this->error('This probe is restricted to the disposable test schema.');

            return self::FAILURE;
        }
        $actor = PlatformUser::findOrFail($this->argument('actor'));
        $data = json_decode($this->argument('payload'), true, flags: JSON_THROW_ON_ERROR);
        try {
            $result = match ($this->argument('operation')) {
                'create' => $catalogue->create($actor, $data),
                'version' => $catalogue->version($actor, Plan::where('public_id', $data['plan'])->firstOrFail(), $data),
                default => throw new \InvalidArgumentException('Unsupported test operation.'),
            };
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (PlanConflict) {
            $this->line('PLAN_CONFLICT');

            return 2;
        }
    }
}
