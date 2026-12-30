<?php

namespace App\Http\Resources\Platform;

use App\Domain\Entitlements\Models\Plan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Plan */
class PlanResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->public_id, 'code' => $this->code, 'name' => $this->name, 'description' => $this->description, 'status' => $this->status->value, 'revision' => $this->revision,
            'latest_version' => $this->whenLoaded('latestVersion', fn () => $this->latestVersion ? new PlanVersionResource($this->latestVersion) : null),
            'published_version' => $this->whenLoaded('publishedVersion', fn () => $this->publishedVersion ? new PlanVersionResource($this->publishedVersion) : null),
        ];
    }
}
