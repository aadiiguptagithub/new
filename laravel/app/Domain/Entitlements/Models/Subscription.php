<?php

namespace App\Domain\Entitlements\Models;

use App\Domain\Entitlements\SubscriptionStatus;
use App\Domain\Tenancy\Models\TenantModel;
use Database\Factories\SubscriptionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $plan_version_id
 * @property string $public_id
 * @property SubscriptionStatus $status
 * @property int $revision
 */
class Subscription extends TenantModel
{
    /** @use HasFactory<SubscriptionFactory> */
    use HasFactory;

    protected $table = 'tenant_subscriptions';

    protected $fillable = [];

    protected $hidden = ['id', 'tenant_id', 'plan_id', 'plan_version_id', 'created_by'];

    protected static function newFactory(): SubscriptionFactory
    {
        return SubscriptionFactory::new();
    }

    protected static function booted(): void
    {
        parent::booted();
        static::creating(fn (self $subscription) => $subscription->public_id ??= (string) Str::ulid());
    }

    protected function casts(): array
    {
        return ['status' => SubscriptionStatus::class, 'revision' => 'integer', 'starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime', 'grace_ends_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<PlanVersion, $this> */
    public function planVersion(): BelongsTo
    {
        return $this->belongsTo(PlanVersion::class);
    }
}
