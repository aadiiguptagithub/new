<?php

namespace App\Policies;

use App\Domain\Identity\Models\Account;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;

class CompanyPolicy
{
    public function viewAny(Account $actor): bool
    {
        return $actor instanceof PlatformUser && $actor->status === 'active' && Permission::ManageCompany->allowed(Panel::Platform, $actor->role);
    }

    public function manage(Account $actor): bool
    {
        return $this->viewAny($actor);
    }

    public function manageAccess(Account $actor): bool
    {
        return $actor instanceof PlatformUser && $this->manage($actor) && $actor->role === 'owner';
    }
}
