<?php

namespace App\Policies;

use App\Domain\Identity\Models\Account;
use App\Domain\Identity\Models\PlatformUser;

class PlanPolicy
{
    public function viewAny(Account $account): bool
    {
        return $account instanceof PlatformUser && $account->status === 'active' && in_array($account->role, ['owner', 'finance', 'operations'], true);
    }

    public function manage(Account $account): bool
    {
        return $account instanceof PlatformUser && $account->status === 'active' && $account->role === 'owner';
    }
}
