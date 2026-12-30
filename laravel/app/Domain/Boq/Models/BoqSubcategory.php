<?php

namespace App\Domain\Boq\Models;

use App\Domain\Tenancy\Models\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $public_id
 * @property int $tenant_id
 * @property int $category_id
 * @property string $name
 * @property ?string $description
 * @property string $status
 * @property int $revision
 */
class BoqSubcategory extends TenantModel
{
    protected $table = 'boq_subcategories';

    protected $fillable = [];

    protected $hidden = ['id', 'tenant_id', 'category_id'];

    protected static function booted(): void
    {
        parent::booted();
        static::creating(fn (self $model) => $model->public_id ??= (string) Str::ulid());
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(BoqCategory::class, 'category_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(BoqCatalogueItem::class, 'subcategory_id');
    }
}
