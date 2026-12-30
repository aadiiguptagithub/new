<?php

namespace App\Http\Requests\Platform;

use App\Domain\Entitlements\PlanPrice;

class UpdatePlanRequest extends PlanMutationRequest
{
    public function rules(): array
    {
        return $this->controls(true) + $this->limits() + [
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
            'currency' => ['required_with:monthly_price,annual_price', 'in:INR'],
            'monthly_price' => ['sometimes', 'required_with:annual_price', 'string', 'regex:'.PlanPrice::PATTERN],
            'annual_price' => ['sometimes', 'required_with:monthly_price', 'string', 'regex:'.PlanPrice::PATTERN],
            'publish_now' => ['sometimes', 'boolean'],
        ] + $this->termPrices();
    }
}
