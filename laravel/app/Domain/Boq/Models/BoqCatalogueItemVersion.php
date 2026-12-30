<?php

namespace App\Domain\Boq\Models;

use App\Domain\Entitlements\PlanPrice;
use App\Domain\Tenancy\Models\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use LogicException;

/**
 * @property int $id
 * @property string $public_id
 * @property int $tenant_id
 * @property int $catalogue_item_id
 * @property int $version
 * @property string $name
 * @property ?string $specification
 * @property int $unit_id
 * @property int $material_rate_minor
 * @property int $labour_rate_minor
 * @property int $default_waste_bps
 * @property ?int $created_by
 */
class BoqCatalogueItemVersion extends TenantModel
{
    public const UPDATED_AT = null;

    protected $table = 'boq_catalogue_item_versions';

    protected $fillable = [];

    protected $hidden = ['id', 'tenant_id', 'catalogue_item_id', 'unit_id', 'created_by'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'material_rate_minor' => 'integer',
            'labour_rate_minor' => 'integer',
            'default_waste_bps' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        parent::booted();
        static::creating(fn (self $model) => $model->public_id ??= (string) Str::ulid());
        static::updating(fn () => throw new LogicException('Catalogue rate versions are immutable. Create a new version.'));
        static::deleting(fn () => throw new LogicException('Catalogue rate versions must be retained.'));
    }

    /** @return BelongsTo<BoqUnit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(BoqUnit::class, 'unit_id');
    }

    public function materialPrice(): string
    {
        return PlanPrice::format($this->material_rate_minor);
    }

    public function labourPrice(): string
    {
        return PlanPrice::format($this->labour_rate_minor);
    }

    public function compositePrice(): string
    {
        return PlanPrice::format($this->material_rate_minor + $this->labour_rate_minor);
    }
}
