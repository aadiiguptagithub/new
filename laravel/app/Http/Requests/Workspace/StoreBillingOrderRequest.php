<?php

namespace App\Http\Requests\Workspace;

use App\Domain\Entitlements\BillingCycle;
use App\Domain\Tenancy\Models\Membership;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreBillingOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('purchaseSubscription', Membership::class);
    }

    public function rules(): array
    {
        return [
            'plan_version' => ['required', 'ulid'], 'cycle' => ['required', Rule::in(BillingCycle::VALUES)],
            'request_key' => ['required', 'uuid'], 'subscription_revision' => ['nullable', 'integer', 'between:1,2147483647'],
            'checkout_destination' => ['nullable', 'in:website'],
            'amount' => ['prohibited'], 'amount_minor' => ['prohibited'],
            'currency' => ['prohibited'], 'tenant' => ['prohibited'], 'tenant_id' => ['prohibited'],
            'provider_mode' => ['prohibited'], 'mode' => ['prohibited'], 'provider_order_id' => ['prohibited'],
        ];
    }
}
