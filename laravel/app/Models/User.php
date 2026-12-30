<?php

namespace App\Models;

use App\Domain\Identity\Models\Account;
use App\Domain\Identity\Panel;

class User extends Account
{
    public function panel(): Panel
    {
        return Panel::Workspace;
    }
}
