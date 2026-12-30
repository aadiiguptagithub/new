<?php

namespace App\Http\Requests\Platform;

use App\Domain\Entitlements\Models\Subscription;
use Illuminate\Support\Facades\Gate;

class StartTrialRequest extends PlanMutationRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manage', Subscription::class);
    }

    public function rules(): array
    {
        return $this->controls() + ['tenant' => ['required', 'ulid'], 'plan' => ['required', 'ulid'], 'cycle' => ['required', 'in:monthly,quarterly,half_yearly,annual'],
            'assignment' => ['sometimes', 'in:trial,free'], 'trial_days' => ['required_unless:assignment,free', 'nullable', 'integer', 'between:1,90'], 'grace_days' => ['sometimes', 'integer', 'between:0,30']];
    }
}
