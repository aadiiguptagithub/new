<?php

namespace App\Domain\Identity\Models;

use App\Domain\Identity\Panel;
use Database\Factories\PlatformUserFactory;

/** @property string $role */
class PlatformUser extends Account
{
    protected static function newFactory(): PlatformUserFactory
    {
        return PlatformUserFactory::new();
    }

    public function panel(): Panel
    {
        return Panel::Platform;
    }
}
