<?php

namespace App\Domain\Tenancy\Jobs;

use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class RefreshMembershipCache implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [5, 30, 60];

    public int $timeout = 30;

    public function __construct(public int $tenantId, public int $actorId)
    {
        $this->onQueue('foundation');
    }

    public function middleware(): array
    {
        return [new TenantJobContext];
    }

    public function handle(TenantContext $context): void
    {
        $membership = Membership::query()->where('user_id', $this->actorId)->firstOrFail();
        Cache::put($context->key('membership-summary', $this->actorId), ['role' => $membership->role], 60);
    }
}
