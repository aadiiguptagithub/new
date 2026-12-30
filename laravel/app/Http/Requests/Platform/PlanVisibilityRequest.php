<?php

namespace App\Http\Requests\Platform;

class PlanVisibilityRequest extends PlanMutationRequest
{
    public function rules(): array
    {
        return $this->controls(true) + ['hidden' => ['required', 'boolean']];
    }
}
