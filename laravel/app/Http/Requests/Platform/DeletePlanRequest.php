<?php

namespace App\Http\Requests\Platform;

class DeletePlanRequest extends PlanMutationRequest
{
    public function rules(): array
    {
        return $this->controls(true);
    }
}
