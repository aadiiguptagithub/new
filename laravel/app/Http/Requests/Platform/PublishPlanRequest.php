<?php

namespace App\Http\Requests\Platform;

class PublishPlanRequest extends PlanMutationRequest
{
    public function rules(): array
    {
        return $this->controls(true) + ['version' => ['required', 'ulid']];
    }
}
