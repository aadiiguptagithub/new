<?php

namespace App\Domain\Boq\Models;

use App\Domain\Tenancy\Models\TenantModel;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $public_id
 * @property int $tenant_id
 * @property string $code
 * @property string $name
 * @property string $measurement_type
 * @property string $status
 * @property int $revision
 */
class BoqUnit extends TenantModel
{
    public const MEASUREMENT_TYPES = ['area', 'length', 'volume', 'count', 'manual'];

    protected $table = 'boq_units';

    protected $fillable = [];

    protected $hidden = ['id', 'tenant_id'];

    protected static function booted(): void
    {
        parent::booted();
        static::creating(fn (self $model) => $model->public_id ??= (string) Str::ulid());
    }
}
