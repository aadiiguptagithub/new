<?php

namespace App\Domain\Identity;

enum Panel: string
{
    case Platform = 'platform';
    case Workspace = 'workspace';

    public function label(): string
    {
        return $this === self::Platform ? 'Platform administration' : 'Company workspace';
    }

    public function guard(): string
    {
        return $this === self::Platform ? 'platform' : 'web';
    }

    public function broker(): string
    {
        return $this === self::Platform ? 'platform_users' : 'users';
    }

    public function cookie(): string
    {
        return 'atelier_'.$this->value.'_session';
    }

    /** After this long without any work the person signs in again: 1 hour in SaaS Admin, 3 hours in a workspace. */
    public function idleTimeoutMinutes(): int
    {
        return $this === self::Platform ? 60 : 180;
    }
}
