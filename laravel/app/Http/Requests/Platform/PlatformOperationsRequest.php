<?php

namespace App\Http\Requests\Platform;

use App\Domain\Identity\Models\PlatformUser;
use Illuminate\Support\Facades\Gate;

class PlatformOperationsRequest extends PlanMutationRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manage', PlatformUser::class);
    }

    public function rules(): array
    {
        return $this->controls() + match (true) {
            $this->routeIs('platform.staff.invite') => ['name' => ['required', 'string', 'max:100'], 'email' => ['required', 'email:rfc', 'max:254'], 'role' => ['required', 'in:finance,operations,support']],
            $this->routeIs('platform.staff.update') => ['role' => ['required', 'in:finance,operations,support'], 'status' => ['required', 'in:active,suspended'], 'version' => ['required', 'integer', 'min:1']],
            $this->routeIs('platform.announcements.store', 'platform.announcements.update') => [
                'title' => ['required', 'string', 'max:140'],
                'message' => ['required', 'string', 'max:4000'],
                'tenant' => ['nullable', 'ulid'],
                'plan' => ['nullable', 'ulid'],
                'subscription_status' => ['nullable', 'in:trial,active,grace'],
                'starts_on' => ['required', 'date_format:Y-m-d', $this->routeIs('platform.announcements.store') ? 'after_or_equal:today' : 'date'],
                'ends_on' => ['required', 'date_format:Y-m-d', 'after:starts_on'],
            ],
            $this->routeIs('platform.announcements.change') => ['action' => ['required', 'in:publish,withdraw']],
            default => [],
        };
    }
}
