<?php

namespace App\Domain\Billing;

use App\Domain\Entitlements\BillingCycle;
use App\Domain\Entitlements\VerifiedSubscriptionPeriod;
use Carbon\CarbonImmutable;

/** Internal receipt for a provider-verified capture or an independently approved manual payment. */
final readonly class VerifiedBillingPeriod implements VerifiedSubscriptionPeriod
{
    public function __construct(
        private string $reference,
        private int $tenant,
        private int $version,
        private string $cycle,
        private string $currency,
        private int $amount,
        private CarbonImmutable $start,
        private int $graceDays,
        private ?CarbonImmutable $end = null,
    ) {}

    public function isVerified(): bool
    {
        return true;
    }

    public function reference(): string
    {
        return $this->reference;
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
        return $this->cycle;
    }

    public function currency(): string
    {
        return $this->currency;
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
        return $this->end ?? BillingCycle::addPeriod($this->start, $this->cycle())->toImmutable();
    }

    public function graceEndsAt(): CarbonImmutable
    {
        return $this->endsAt()->addDays($this->graceDays);
    }
}
