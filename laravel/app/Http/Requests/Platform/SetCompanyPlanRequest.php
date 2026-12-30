<?php

namespace App\Http\Requests\Platform;

use App\Domain\Entitlements\Models\Subscription;
use Illuminate\Support\Facades\Gate;

class SetCompanyPlanRequest extends PlanMutationRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manage', Subscription::class);
    }

    public function rules(): array
    {
        return $this->controls(true) + $this->prices() + $this->limits() + ['accept_over_limit' => ['sometimes', 'boolean']];
    }
}
