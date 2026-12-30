<?php

namespace App\Http\Requests\Workspace;

use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Identity\Permission;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class BoqQuotationRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The client's decision: who exactly may record it for this lead is checked where it is saved.
        return in_array($this->route('operation'), ['accept', 'reject', 'reopen'], true)
            ? Gate::allows(Permission::FinalizeQuotation->value) || Gate::allows(Permission::EditLeads->value)
            : Gate::allows('create', BoqCategory::class);
    }

    public function rules(): array
    {
        $operation = $this->route('operation') ?? 'create';

        return ['request_key' => ['required', 'uuid'], 'tenant_id' => ['prohibited'], 'snapshot' => ['prohibited'], 'total_minor' => ['prohibited'], 'status' => ['prohibited'], 'is_final' => ['prohibited'],
            'revision' => $operation === 'create' ? ['prohibited'] : ['required', 'integer', 'min:1'],
            'version' => in_array($operation, ['create', 'revise'], true) ? ['required', 'ulid'] : ['prohibited'],
            'reason' => $operation === 'reject' ? ['required', 'string', 'max:500'] : ['prohibited']];
    }

    protected function getRedirectUrl(): string
    {
        return $this->route('quote') ? route('workspace.quotations.show', $this->route('quote')) : route('workspace.quotations.index');
    }
}
