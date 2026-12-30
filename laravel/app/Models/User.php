<?php

namespace App\Models;

use App\Domain\Identity\Models\Account;
use App\Domain\Identity\Panel;
use Laravel\Sanctum\HasApiTokens;

class User extends Account
{
    use HasApiTokens;

    public function panel(): Panel
    {
        return Panel::Workspace;
    }
}
