<?php

namespace App\Http\Requests\Platform;

class ArchivePlanRequest extends PlanMutationRequest
{
    public function rules(): array
    {
        return $this->controls(true);
    }
}
