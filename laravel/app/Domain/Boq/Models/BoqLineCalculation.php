<?php

namespace App\Domain\Boq\Models;

use App\Domain\Tenancy\Models\TenantModel;

/** @property int $id */
class BoqLineCalculation extends TenantModel
{
    public const UPDATED_AT = null;

    protected $fillable = [];

    protected $hidden = ['id', 'tenant_id', 'template_id', 'line_id', 'created_by', 'request_hash', 'payload_hash'];

    protected static function booted(): void
    {
        parent::booted();
        static::updating(fn () => throw new \LogicException('Calculation versions are immutable. Save a new version.'));
        static::deleting(fn () => throw new \LogicException('Calculation history must be retained.'));
    }
}
