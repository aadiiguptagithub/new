<?php

namespace App\Domain\Entitlements;

use Carbon\CarbonImmutable;

enum SubscriptionStatus: string
{
    case Trial = 'trial';
    case Active = 'active';
    case Grace = 'grace';
    case Expired = 'expired';
    case Suspended = 'suspended';

    public function effective(string $endsAt, string $graceEndsAt): self
    {
        if ($this === self::Suspended || $this === self::Expired) {
            return $this;
        }
        if (now()->lessThan(CarbonImmutable::parse($endsAt))) {
            return $this;
        }
        if ($this !== self::Trial && now()->lessThan(CarbonImmutable::parse($graceEndsAt))) {
            return self::Grace;
        }

        return self::Expired;
    }

    public function allowsAccess(): bool
    {
        return in_array($this, [self::Trial, self::Active, self::Grace], true);
    }
}
