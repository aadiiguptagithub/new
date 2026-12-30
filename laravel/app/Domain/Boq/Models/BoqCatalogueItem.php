<?php

namespace App\Domain\Boq\Models;

use App\Domain\Tenancy\Models\TenantModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $public_id
 * @property int $tenant_id
 * @property string $code
 * @property string $name
 * @property ?string $specification
 * @property int $category_id
 * @property ?int $subcategory_id
 * @property int $unit_id
 * @property ?int $current_version_id
 * @property string $status
 * @property int $revision
 * @property ?BoqCatalogueItemVersion $currentVersion
 * @property ?BoqCategory $category
 * @property ?BoqSubcategory $subcategory
 * @property ?BoqUnit $unit
 */
class BoqCatalogueItem extends TenantModel
{
    /** An item typed for one BOQ only. Every BOQ line rests on a catalogue version, but these never show in the Rate Catalogue. */
    public const ONE_OFF = 'one_off';

    /** The scope that keeps one-off items out of every catalogue query. */
    public const LISTED = 'listed';

    protected $table = 'boq_catalogue_items';

    protected $fillable = [];

    protected $hidden = ['id', 'tenant_id', 'category_id', 'subcategory_id', 'unit_id', 'current_version_id'];

    protected static function booted(): void
    {
        parent::booted();
        static::addGlobalScope(self::LISTED, fn (Builder $query) => $query->where($query->getModel()->qualifyColumn('status'), '!=', self::ONE_OFF));
        static::creating(fn (self $model) => $model->public_id ??= (string) Str::ulid());
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(BoqCategory::class, 'category_id');
    }

    public function subcategory(): BelongsTo
    {
        return $this->belongsTo(BoqSubcategory::class, 'subcategory_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(BoqUnit::class, 'unit_id');
    }

    /** @return BelongsTo<BoqCatalogueItemVersion, $this> */
    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(BoqCatalogueItemVersion::class, 'current_version_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(BoqCatalogueItemVersion::class, 'catalogue_item_id')->orderByDesc('version');
    }
}
