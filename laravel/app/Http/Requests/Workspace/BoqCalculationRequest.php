<?php

namespace App\Http\Requests\Workspace;

use App\Domain\Boq\Models\BoqCategory;
use App\Support\GroupedNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class BoqCalculationRequest extends FormRequest
{
    protected function getRedirectUrl(): string
    {
        if ($this->route('scope') !== null) {
            return route('workspace.boq.calculations.show', [$this->route('scope'), $this->route('line')]);
        }

        return route('workspace.calculations.show', [$this->route('template'), $this->route('line')]);
    }

    /** "1,200" typed in a measurement is read as 1200. */
    protected function prepareForValidation(): void
    {
        $fields = ['rows', 'multiplier', 'waste_percent', 'markup_percent', 'discount_percent', 'tax_percent'];
        $this->merge(self::withoutBlankSizes(GroupedNumber::in($this->only($fields), ['rows.*.*', ...array_slice($fields, 1)])));
    }

    /**
     * A size box left empty is no size at all. The costing names the ones it still needs.
     *
     * @param  array<array-key, mixed>  $measurement
     * @return array<array-key, mixed>
     */
    public static function withoutBlankSizes(array $measurement): array
    {
        if (is_array($measurement['rows'] ?? null)) {
            $measurement['rows'] = array_map(fn (mixed $row): mixed => is_array($row)
                ? array_filter($row, fn (mixed $size): bool => $size !== null && $size !== '') : $row, $measurement['rows']);
        }

        return $measurement;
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
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'request_key' => ['required', 'uuid'], 'revision' => ['required', 'integer', 'min:1'],
            'method' => ['required', 'in:manual,length,area_lw,area_lh,volume,formula'],
            'dimension_unit' => ['required', 'in:mm,cm,m,in,ft'],
            'formula' => ['nullable', 'required_if:method,formula', 'string', 'max:160'],
            'custom_unit_to_si' => ['nullable', 'string', 'max:30'],
            'rows' => ['required', 'array', 'min:1', 'max:100'], 'rows.*' => ['present', 'array:L,W,H,Q,N'],
            'rows.*.*' => ['required', 'string', 'max:30'],
            'multiplier' => ['required', 'string', 'max:20'],
            'waste_percent' => ['required', 'string', 'max:12'], 'billable_waste' => ['required', 'boolean'],
            'markup_percent' => ['required', 'string', 'max:12'], 'discount_percent' => ['required', 'string', 'max:12'], 'tax_percent' => ['required', 'string', 'max:12'],
            'tenant_id' => ['prohibited'], 'rate' => ['prohibited'], 'material_rate_minor' => ['prohibited'], 'labour_rate_minor' => ['prohibited'], 'total_minor' => ['prohibited'],
        ];
    }
}
