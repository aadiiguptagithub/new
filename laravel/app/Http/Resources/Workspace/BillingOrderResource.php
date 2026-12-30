<?php

namespace App\Http\Resources\Workspace;

use App\Domain\Billing\BillingOrder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin BillingOrder */
class BillingOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->public_id, 'status' => $this->status, 'cycle' => $this->cycle,
            'currency' => $this->currency, 'amount_minor' => $this->amount_minor,
            'provider_mode' => $this->provider_mode, 'provider_order_id' => $this->provider_order_id,
        ];
    }
}
