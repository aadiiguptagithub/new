<?php

namespace App\Http\Requests\Platform;

class MovePlanCustomersRequest extends PlanMutationRequest
{
    public function rules(): array
    {
        return $this->controls(true) + ['accept_over_limit' => ['sometimes', 'boolean']];
    }
}
