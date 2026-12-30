<?php

namespace App\Http\Resources\Platform;

use App\Domain\Entitlements\Models\PlanVersion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PlanVersion */
class PlanVersionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => $this->public_id, 'version' => $this->version, 'name' => $this->name, 'description' => $this->description, 'currency' => $this->currency, 'monthly_amount_minor' => $this->monthly_amount_minor, 'annual_amount_minor' => $this->annual_amount_minor, 'limits' => ['seats' => $this->seat_limit, 'projects' => $this->project_limit, 'storage_bytes' => $this->storage_limit_bytes], 'features' => ['meta_integration' => $this->meta_integration], 'created_at' => $this->created_at->toIso8601String()];
    }
}
