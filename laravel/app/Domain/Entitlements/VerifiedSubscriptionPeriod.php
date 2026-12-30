<?php

namespace App\Domain\Entitlements;

use Carbon\CarbonImmutable;

/**
 * Internal billing port, never a request DTO. A billing adapter may implement
 * this only after verifying capture, provider account/mode and tenant ownership.
 * No production adapter or public paid-activation route exists before Day 3.
 */
interface VerifiedSubscriptionPeriod
{
    public function isVerified(): bool;

    public function reference(): string;

    public function tenantId(): int;

    public function planVersionId(): int;

    public function cycle(): string;

    public function currency(): string;

    public function amountMinor(): int;

    public function startsAt(): CarbonImmutable;

    public function endsAt(): CarbonImmutable;

    public function graceEndsAt(): CarbonImmutable;
}
