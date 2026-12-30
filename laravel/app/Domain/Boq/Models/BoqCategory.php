<?php

namespace App\Domain\Boq\Models;

use App\Domain\Tenancy\Models\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $public_id
 * @property int $tenant_id
 * @property string $name
 * @property ?string $trade
 * @property ?string $description
 * @property string $status
 * @property int $revision
 */
class BoqCategory extends TenantModel
{
    protected $table = 'boq_categories';

    protected $fillable = [];

    protected $hidden = ['id', 'tenant_id'];

    protected static function booted(): void
    {
        parent::booted();
        static::creating(fn (self $model) => $model->public_id ??= (string) Str::ulid());
    }

    public function subcategories(): HasMany
    {
        return $this->hasMany(BoqSubcategory::class, 'category_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(BoqCatalogueItem::class, 'category_id');
    }
}
