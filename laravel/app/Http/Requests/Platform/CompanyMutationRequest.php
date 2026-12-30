<?php

namespace App\Http\Requests\Platform;

use App\Domain\Platform\Actions\QueueCompanyDocument;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\WorkspaceRoles;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class CompanyMutationRequest extends PlanMutationRequest
{
    public function authorize(): bool
    {
        $ability = $this->routeIs('*.companies.invite', '*.companies.member', '*.companies.destroy') ? 'manageAccess' : 'manage';

        return Gate::allows($ability, Tenant::class);
    }

    public function rules(): array
    {
        $profile = ['name' => ['required', 'string', 'max:160'], 'contact_name' => ['required', 'string', 'max:100'],
            'contact_email' => ['required', 'email:rfc', 'max:254'], 'city' => ['nullable', 'string', 'max:100'], 'phone' => ['nullable', 'string', 'max:32']];
        $profile += ['business_type' => ['nullable', 'in:interior-design,architect,contractor,construction,other'],
            'business_address' => ['nullable', 'string', 'max:500'], 'gstin' => ['nullable', 'regex:/\A[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[A-Z0-9]\z/'],
            'registration_reference' => ['nullable', 'string', 'max:100'], 'onboarding_notes' => ['nullable', 'string', 'max:2000']];

        return match (true) {
            $this->routeIs('*.companies.store') => $this->controls() + $profile + [
                'slug' => ['required', 'string', 'max:80', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/'],
                'plan' => ['nullable', 'required_with:documents,initial_status', 'ulid'], 'cycle' => ['required_with:plan', 'in:monthly,quarterly,half_yearly,annual'],
                'initial_status' => ['required_with:plan', 'in:trial,active'],
                'owner_password' => ['nullable', 'string', Password::defaults()],
                'documents' => ['nullable', 'array:'.implode(',', array_keys(QueueCompanyDocument::ONBOARDING_TYPES))],
                'documents.*' => ['file', 'max:1024', 'extensions:pdf,png,jpg,jpeg', 'mimetypes:application/pdf,image/png,image/jpeg'],
            ],
            $this->routeIs('*.companies.update') => $this->controls(true) + $profile,
            $this->routeIs('*.companies.status') => $this->controls(true) + ['status' => ['required', 'in:active,suspended']],
            $this->routeIs('*.companies.member') => $this->controls(true) + ['status' => ['required', 'in:active,suspended,revoked'], 'role' => ['required', 'in:'.implode(',', WorkspaceRoles::memberRoles())]],
            default => $this->controls(true),
        };
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();
        if (is_string($this->input('gstin'))) {
            $this->merge(['gstin' => Str::upper($this->input('gstin'))]);
        }
    }
}
