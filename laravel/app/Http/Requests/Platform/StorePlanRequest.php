<?php

namespace App\Http\Requests\Platform;

use App\Domain\Entitlements\Models\Plan;

class StorePlanRequest extends PlanMutationRequest
{
    public function rules(): array
    {
        return $this->controls() + $this->prices() + $this->limits() + ['code' => ['required', 'string', 'max:48', 'regex:/\A[a-z][a-z0-9-]*\z/', 'doesnt_start_with:'.Plan::OWN_PREFIX], 'name' => ['required', 'string', 'max:100'], 'description' => ['nullable', 'string', 'max:1000']];
    }
}
