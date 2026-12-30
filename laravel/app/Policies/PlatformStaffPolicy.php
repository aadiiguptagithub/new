<?php

namespace App\Policies;

use App\Domain\Identity\Models\Account;
use App\Domain\Identity\Models\PlatformUser;

class PlatformStaffPolicy
{
    public function manage(Account $account): bool
    {
        return $account instanceof PlatformUser && $account->status === 'active' && $account->role === 'owner';
    }
}
