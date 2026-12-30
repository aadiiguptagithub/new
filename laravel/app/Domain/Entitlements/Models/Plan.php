<?php

namespace App\Domain\Entitlements\Models;

use App\Domain\Entitlements\PlanExtras;
use App\Domain\Entitlements\PlanStatus;
use Database\Factories\PlanFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $public_id
 * @property string $code
 * @property string $name
 * @property ?string $description
 * @property PlanStatus $status
 * @property int $revision
 * @property ?int $latest_version_id
 * @property ?int $published_version_id
 * @property ?PlanVersion $latestVersion
 * @property ?PlanVersion $publishedVersion
 */
class Plan extends Model
{
    /** @use HasFactory<PlanFactory> */
    use HasFactory;

    /** The code of a plan made for one company only starts with this. */
    public const OWN_PREFIX = 'own-';

    protected $fillable = [];

    protected $hidden = ['id', 'created_by', 'latest_version_id', 'published_version_id'];

    protected $attributes = ['status' => 'draft', 'revision' => 1];

    protected static function newFactory(): PlanFactory
    {
        return PlanFactory::new();
    }

    protected static function booted(): void
    {
        static::creating(fn (self $plan) => $plan->public_id ??= (string) Str::ulid());
    }

    protected function casts(): array
    {
        return ['status' => PlanStatus::class, 'revision' => 'integer', 'latest_version_id' => 'integer', 'published_version_id' => 'integer'];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /**
     * Plans a company can pick for itself: published and not hidden by the SaaS Admin.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOnSale(Builder $query): void
    {
        $query->where('plans.status', PlanStatus::Published->value)->whereNotNull('plans.published_version_id');
        $hidden = PlanExtras::hidden();
        if ($hidden !== []) {
            $query->whereNotIn('plans.id', $hidden);
        }
    }

    /** The free plan new companies start on, and the one a company can go back to. */
    public static function freeOnSale(): ?PlanVersion
    {
        return self::query()->onSale()
            ->whereHas('publishedVersion', fn ($version) => $version->where('monthly_amount_minor', 0)->where('annual_amount_minor', 0))
            ->with('publishedVersion')->orderBy('id')->first()?->publishedVersion;
    }

    /** The free plan that was on sale last. */
    public static function lastFree(): ?PlanVersion
    {
        return self::query()->whereHas('publishedVersion', fn ($version) => $version->where('monthly_amount_minor', 0)->where('annual_amount_minor', 0)->where('seat_limit', '>', 0))
            ->with('publishedVersion')->orderByDesc('updated_at')->orderByDesc('id')->first()?->publishedVersion;
    }

    public static function cheapestOnSale(): ?PlanVersion
    {
        return self::query()->onSale()->with('publishedVersion')->get()->pluck('publishedVersion')->filter()
            ->sortBy([['monthly_amount_minor', 'asc'], ['id', 'asc']])->first();
    }

    /** @return HasMany<PlanVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(PlanVersion::class);
    }

    /** @return BelongsTo<PlanVersion, $this> */
    public function latestVersion(): BelongsTo
    {
        return $this->belongsTo(PlanVersion::class, 'latest_version_id');
    }

    /** @return BelongsTo<PlanVersion, $this> */
    public function publishedVersion(): BelongsTo
    {
        return $this->belongsTo(PlanVersion::class, 'published_version_id');
    }
}
