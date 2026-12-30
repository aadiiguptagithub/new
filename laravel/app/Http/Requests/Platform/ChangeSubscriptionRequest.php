<?php

namespace App\Http\Requests\Platform;

use App\Domain\Entitlements\Models\Subscription;
use Illuminate\Support\Facades\Gate;

class ChangeSubscriptionRequest extends PlanMutationRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manage', Subscription::class);
    }

    public function rules(): array
    {
        return $this->controls(true) + [
            'action' => ['required', 'in:suspend,resume,change_plan,change_cycle,renew,extend'],
            'plan' => ['required_if:action,change_plan', 'nullable', 'string', 'max:26'],
            'cycle' => ['required_if:action,change_cycle', 'nullable', 'in:monthly,quarterly,half_yearly,annual'],
            'grace_days' => ['nullable', 'integer', 'between:0,30'],
            'days' => ['required_if:action,extend', 'nullable', 'integer', 'between:1,90'],
            'accept_over_limit' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:240'],
        ];
    }
}
