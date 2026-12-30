<?php

namespace App\Http\Requests\Platform;

class StorePlanVersionRequest extends PlanMutationRequest
{
    public function rules(): array
    {
        return $this->controls(true) + $this->prices() + $this->limits();
    }
}
