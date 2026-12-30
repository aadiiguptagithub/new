<?php

namespace App\Http\Requests\Workspace;

use App\Domain\Boq\Models\BoqCategory;
use App\Support\GroupedNumber;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class BoqTemplateRequest extends FormRequest
{
    /** "1,200" typed as a quantity or a rate is read as 1200. */
    protected function prepareForValidation(): void
    {
        $fields = ['quantity', 'material_rate', 'labour_rate', 'markup_percent'];
        $this->merge(GroupedNumber::in($this->only($fields), $fields));
    }

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return Gate::allows('create', BoqCategory::class);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'request_key' => ['required', 'uuid'], 'tenant_id' => ['prohibited'], 'template_id' => ['prohibited'],
            'revision' => $this->route('template') ? ['required', 'integer', 'min:1'] : ['prohibited'],
            'editor_room' => ['nullable', 'ulid'],
        ] + match ($this->route('operation') ?? 'create') {
            'create' => ['name' => ['required', 'string', 'max:140'], 'kind' => ['required', 'in:template,scope'], 'type' => ['required', 'in:project,room,work'], 'lead' => ['nullable', 'ulid'], 'initialize_scope' => ['sometimes', 'boolean']] + $this->metadataRules(),
            'update' => ['name' => ['required', 'string', 'max:140'], 'status' => ['required', 'in:active,archived']] + $this->metadataRules(),
            'group' => ['name' => ['required', 'string', 'max:140'], 'type' => ['required', 'in:room,work'], 'parent' => ['nullable', 'ulid']],
            'move' => ['group' => ['required', 'ulid'], 'parent' => ['nullable', 'ulid'], 'name' => ['required', 'string', 'max:140']],
            'remove-group' => ['group' => ['required', 'ulid'], 'force' => ['sometimes', 'boolean']],
            'clone-group' => ['group' => ['required', 'ulid']],
            'line' => ['group' => ['required', 'ulid'], 'catalogue_version' => ['required', 'ulid']] + $this->quantityRules(),
            'edit-line' => ['line' => ['required', 'ulid'], 'group' => ['sometimes', 'required', 'ulid'], 'material_rate' => ['sometimes', 'required', 'decimal:0,2', 'min:0', 'max:9999999.99'], 'labour_rate' => ['sometimes', 'required', 'decimal:0,2', 'min:0', 'max:9999999.99'], 'markup_percent' => ['sometimes', 'required', 'decimal:0,2', 'min:0', 'max:1000']] + $this->quantityRules(),
            'remove-line' => ['line' => ['required', 'ulid']],
            'order' => ['kind' => ['required', 'in:groups,items'], 'parent' => ['nullable', 'required_if:kind,items', 'ulid'], 'order' => ['required', 'array', 'min:1', 'max:500'], 'order.*' => ['required', 'ulid', 'distinct:strict']],
            'clone' => ['name' => ['required', 'string', 'max:140'], 'root' => ['nullable', 'ulid']],
            'apply' => ['target' => ['required', 'ulid'], 'target_revision' => ['required', 'integer', 'min:1'], 'root' => ['nullable', 'ulid'], 'parent' => ['nullable', 'ulid']],
            default => [],
        };
    }

    private function quantityRules(): array
    {
        return ['quantity' => ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,4})?\z/', 'not_regex:/\A0(?:\.0+)?\z/']];
    }

    private function metadataRules(): array
    {
        return ['description' => ['nullable', 'string', 'max:2000'], 'property_type' => ['nullable', 'string', 'max:100'], 'publication_status' => ['sometimes', 'required', 'in:draft,published']];
    }
}
