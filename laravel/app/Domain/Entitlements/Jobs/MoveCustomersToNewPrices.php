<?php

namespace App\Domain\Entitlements\Jobs;

use App\Domain\Entitlements\Actions\MovePlanCustomers;
use App\Domain\Entitlements\Models\Plan;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** The same move as MovePlanCustomers, for a plan with many companies. Safe to run again: a moved company is not touched twice. */
class MoveCustomersToNewPrices implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    public function __construct(public int $planId, public int $versionId, public int $actorId, public bool $acceptOverLimit) {}

    public function uniqueId(): string
    {
        return (string) $this->planId;
    }

    public function handle(MovePlanCustomers $customers): void
    {
        $plan = Plan::query()->with('publishedVersion')->find($this->planId);
        // Another price went on sale before this ran: that one is moved to by its own button.
        if ($plan?->publishedVersion === null || $plan->published_version_id !== $this->versionId) {
            return;
        }
        $customers->handle($plan, $plan->publishedVersion, $this->actorId, $this->acceptOverLimit);
    }
}
