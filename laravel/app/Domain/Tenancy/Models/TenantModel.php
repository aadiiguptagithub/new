<?php

namespace App\Domain\Tenancy\Models;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** @property int|null $tenant_id */
abstract class TenantModel extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope('tenant', function (Builder $query) {
            $query->where($query->getModel()->qualifyColumn('tenant_id'), app(TenantContext::class)->id());
        });
        static::saving(function (self $model) {
            $tenantId = app(TenantContext::class)->id();
            if ($model->tenant_id !== null && (int) $model->tenant_id !== $tenantId) {
                throw new LogicException('A tenant-owned record cannot cross tenant context.');
            }
            $model->tenant_id = $tenantId;
        });
        static::deleting(function (self $model) {
            if ((int) $model->tenant_id !== app(TenantContext::class)->id()) {
                throw new LogicException('A tenant-owned record cannot cross tenant context.');
            }
        });
    }
}
