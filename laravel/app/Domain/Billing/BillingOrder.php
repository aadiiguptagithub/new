<?php

namespace App\Domain\Billing;

use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Tenancy\Models\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $public_id
 * @property int $plan_version_id
 * @property PlanVersion $planVersion
 * @property string $cycle
 * @property int $amount_minor
 * @property string $currency
 * @property ?string $tax
 * @property string $provider_account
 * @property string $provider_mode
 * @property ?string $provider_order_id
 * @property string $status
 * @property ?int $upgrade_from_subscription_id
 * @property ?int $upgrade_from_version_id
 * @property ?int $upgrade_from_revision
 */
class BillingOrder extends TenantModel
{
    protected $fillable = [];

    protected $hidden = ['id', 'tenant_id', 'plan_version_id', 'request_key_hash', 'provider_account', 'tax',
        'upgrade_from_subscription_id', 'upgrade_from_version_id', 'upgrade_from_revision'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'upgrade_from_subscription_id' => 'integer', 'upgrade_from_version_id' => 'integer', 'upgrade_from_revision' => 'integer'];
    }

    /** @return BelongsTo<PlanVersion, $this> */
    public function planVersion(): BelongsTo
    {
        return $this->belongsTo(PlanVersion::class);
    }

    public function receipt(): string
    {
        return 'aboq_'.$this->public_id;
    }
}
