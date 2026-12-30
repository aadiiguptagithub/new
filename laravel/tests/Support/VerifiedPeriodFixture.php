<?php

namespace Tests\Support;

use App\Domain\Entitlements\VerifiedSubscriptionPeriod;
use Carbon\CarbonImmutable;

/** Trusted internal-port fixture only; never a provider verification claim. */
final readonly class VerifiedPeriodFixture implements VerifiedSubscriptionPeriod
{
    public function __construct(private int $tenant, private int $version, private string $key, private CarbonImmutable $start, private CarbonImmutable $end, private bool $verified = true, private int $amount = 10000, private string $unit = 'INR') {}

    public function isVerified(): bool
    {
        return $this->verified;
    }

    public function reference(): string
    {
        return $this->key;
    }

    public function tenantId(): int
    {
        return $this->tenant;
    }

    public function planVersionId(): int
    {
        return $this->version;
    }

    public function cycle(): string
    {
        return 'monthly';
    }

    public function currency(): string
    {
        return $this->unit;
    }

    public function amountMinor(): int
    {
        return $this->amount;
    }

    public function startsAt(): CarbonImmutable
    {
        return $this->start;
    }

    public function endsAt(): CarbonImmutable
    {
        return $this->end;
    }

    public function graceEndsAt(): CarbonImmutable
    {
        return $this->end->addDays(3);
    }
}
