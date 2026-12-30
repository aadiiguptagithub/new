<?php

namespace App\Http\Resources\Workspace;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LeadResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return array_intersect_key((array) $this->resource, array_flip([
            'public_id', 'name', 'email', 'phone', 'source', 'callback_at', 'revision', 'requirements', 'status', 'stage',
            'campaign_id', 'ad_set_id', 'ad_group_id', 'ad_id', 'form_id', 'created_at', 'updated_at',
        ]));
    }
}
