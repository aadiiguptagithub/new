<?php

namespace App\Policies;

use App\Domain\Identity\Models\Account;
use App\Domain\Identity\Models\PlatformUser;

class SubscriptionPolicy
{
    public function viewAny(Account $actor): bool
    {
        return $actor instanceof PlatformUser && $actor->status === 'active' && in_array($actor->role, ['owner', 'finance', 'operations'], true);
    }

    public function manage(Account $actor): bool
    {
        return $actor instanceof PlatformUser && $actor->status === 'active' && $actor->role === 'owner';
    }
}
