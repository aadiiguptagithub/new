<?php

namespace App\Domain\Tenancy;

use LogicException;

class TenantContext
{
    private ?int $tenantId = null;

    public function set(int $tenantId): void
    {
        $this->tenantId = $tenantId;
    }

    public function id(): int
    {
        return $this->tenantId ?? throw new LogicException('Tenant context is required.');
    }

    public function clear(): void
    {
        $this->tenantId = null;
    }

    public function key(string $operation, int|string $resource): string
    {
        return 'atelier:'.config('app.env').':tenant:'.$this->id().':'.$operation.':'.$resource;
    }
}
