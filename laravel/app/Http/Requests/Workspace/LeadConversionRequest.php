<?php

namespace App\Http\Requests\Workspace;

use App\Domain\Crm\Models\LeadConversion;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

class LeadConversionRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return Gate::allows('create', LeadConversion::class);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'request_key' => ['required', 'uuid'],
            'revision' => ['required', 'integer', 'min:1'],
            'lead_revision' => ['required', 'integer', 'min:1'],
            'project_name' => ['required', 'string', 'max:120'],
            'client' => ['nullable', 'ulid'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), ['_token', '_method', 'request_key', 'revision', 'lead_revision', 'project_name', 'client']) as $field) {
                $validator->errors()->add($field, 'This field is not allowed.');
            }
        }];
    }

    protected function getRedirectUrl(): string
    {
        return route('workspace.quotations.show', $this->route('quote'));
    }
}
