<?php

namespace App\Domain\Entitlements;

enum QuotaResource: string
{
    case Seats = 'seats';
    case Projects = 'projects';
    case Storage = 'storage';

    public function limitColumn(): string
    {
        return match ($this) {
            self::Seats => 'seat_limit', self::Projects => 'project_limit', self::Storage => 'storage_limit_bytes',
        };
    }
}
