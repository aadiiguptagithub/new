<?php

namespace App\Http\Requests\Workspace;

use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Entitlements\PlanPrice;
use App\Support\DisplayTime;
use App\Support\GroupedNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

class BoqWorkspaceRequest extends FormRequest
{
    /** Fields where "1,200" or "5,00,000" is read as the plain number. */
    private const NUMBERS = ['quantity', 'material_rate', 'labour_rate', 'markup_percent', 'budget', 'additional_charge', 'charge_tax_percent', 'installments.*.percent',
        'measurement.rows.*.*', 'measurement.multiplier', 'measurement.waste_percent', 'measurement.markup_percent', 'measurement.discount_percent', 'measurement.tax_percent'];

    protected function prepareForValidation(): void
    {
        $input = GroupedNumber::in($this->only(['quantity', 'material_rate', 'labour_rate', 'markup_percent', 'budget', 'additional_charge', 'charge_tax_percent', 'installments', 'measurement']), self::NUMBERS);
        if (is_array($input['measurement'] ?? null)) {
            $input['measurement'] = BoqCalculationRequest::withoutBlankSizes($input['measurement']);
        }
        if (is_string($this->input('custom_unit_code'))) {
            // "marble slab" is kept as marble-slab; "sq ft" is recognised as sqft when it is matched.
            $input['custom_unit_code'] = preg_replace('/\s+/', '-', trim($this->input('custom_unit_code')));
        }
        $this->merge($input);
    }

    /** The live price needs only what changes the price; the rest may still be empty. */
    private function isPreview(): bool
    {
        return $this->routeIs('workspace.boq.item-preview', 'workspace.api.boq.item-preview');
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $rate = 'Enter the :attribute in rupees as a number, for example 1450 or 1,450.50.';
        $noRate = 'Enter the :attribute, or 0 if there is none.';

        return ['material_rate.regex' => $rate, 'labour_rate.regex' => $rate,
            'material_rate.required' => $noRate, 'labour_rate.required' => $noRate,
            'name.required' => 'Enter the item name or work description.',
            'group.required' => 'Choose a room for this item.',
            'category.required_without_all' => 'Choose a work category.',
            'unit.required_without_all' => 'Choose a measurement unit.',
            'unit.regex' => 'Choose a measurement unit from the list.',
            'custom_unit_code.required_if' => 'Enter a short code for the new unit, for example slab.',
            'custom_unit_code.regex' => 'Unit code: use letters, numbers, dots or dashes, for example slab.',
            'custom_unit_name.required_if' => 'Enter a name for the new unit, for example Marble slab.',
            'measurement.formula.required_if' => 'Custom formula: type a formula, for example L * W * N.',
            'measurement.*.required' => 'Enter the :attribute.',
            'reference_image.mimes' => 'Choose a JPG, PNG or WebP picture.',
            'reference_image.max' => 'This picture is larger than 5 MB. Choose a smaller one.',
            'reference_image.uploaded' => 'The picture could not be uploaded. Choose a smaller one.',
            'reference_image.file' => 'The picture could not be uploaded. Choose it again.',
            'quote_valid_until.date_format' => 'Choose the "valid until" date from the calendar.',
            'installments.*.percent.numeric' => 'Enter each installment percentage as a number, for example 40.',
            'installments.*.percent.gt' => 'An installment percentage must be more than 0.',
            'installments.*.percent.lte' => 'An installment percentage cannot be more than 100.'];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['name' => 'item name', 'code' => 'item code', 'category' => 'work category', 'unit' => 'measurement unit',
            'custom_unit_code' => 'unit code', 'custom_unit_name' => 'unit name', 'custom_unit_type' => 'measurement type',
            'measurement.multiplier' => 'multiplier', 'measurement.waste_percent' => 'material wastage', 'measurement.markup_percent' => 'markup',
            'measurement.discount_percent' => 'discount', 'measurement.tax_percent' => 'GST', 'measurement.formula' => 'custom formula',
            'measurement.custom_unit_to_si' => 'unit size', 'measurement.method' => 'calculation formula', 'measurement.dimension_unit' => 'dimension unit',
            'measurement.rows.*.*' => 'size', 'reference_image' => 'picture'];
    }

    public function authorize(): bool
    {
        return Gate::allows('create', BoqCategory::class);
    }

    public function rules(): array
    {
        return ['request_key' => ['required', 'uuid'], 'revision' => ['required', 'integer', 'min:1'], 'tenant_id' => ['prohibited'], 'total_minor' => ['prohibited']]
            + match ($this->route('operation')) {
                'line' => ['line' => ['required', 'ulid'], 'group' => ['required', 'ulid'], 'included' => ['required', 'boolean']],
                'item' => $this->itemRules(),
                'price-line' => [
                    'line' => ['required', 'ulid'],
                    'quantity' => ['required_without_all:material_rate,labour_rate,markup_percent', 'nullable', 'string', 'max:20'],
                    'material_rate' => ['nullable', 'regex:'.PlanPrice::PATTERN],
                    'labour_rate' => ['nullable', 'regex:'.PlanPrice::PATTERN],
                    'markup_percent' => ['nullable', 'string', 'max:12'],
                ],
                'remove-item' => ['line' => ['required', 'ulid']],
                'snapshot' => ['reason' => ['nullable', 'string', 'max:500']],
                'settings' => [
                    'budget' => ['required', 'string', 'max:20'],
                    'additional_charge' => ['required', 'string', 'max:20'],
                    'charge_tax_percent' => ['required', 'string', 'max:12'],
                    'charge_label' => ['required', 'string', 'max:100'],
                    'quote_valid_until' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
                    'payment_schedule_present' => ['sometimes', 'boolean'],
                    'installments' => ['sometimes', 'nullable', 'array', 'max:12'],
                    'installments.*.label' => ['nullable', 'string', 'max:100'],
                    'installments.*.percent' => ['nullable', 'numeric', 'gt:0', 'lte:100'],
                    'terms_conditions' => ['sometimes', 'nullable', 'string', 'max:3000'],
                ],
                default => [],
            };
    }

    public function withValidator(Validator $validator): void
    {
        if ($this->route('operation') !== 'settings') {
            return;
        }

        $validator->after(function (Validator $v): void {
            if ($v->errors()->isNotEmpty()) {
                return;
            }
            // A quotation prepared with a date that has passed is expired the moment it is made.
            $until = $this->input('quote_valid_until');
            if (is_string($until) && $until !== '' && $until < DisplayTime::now()->toDateString()) {
                $v->errors()->add('quote_valid_until', 'The "valid until" date has already passed. Choose today or a later date, or leave it empty.');

                return;
            }
            $rows = $this->input('installments');
            if (! is_array($rows)) {
                return;
            }
            $active = [];
            foreach ($rows as $idx => $row) {
                $label = trim((string) ($row['label'] ?? ''));
                $pctRaw = trim((string) ($row['percent'] ?? ''));
                if ($label === '' && $pctRaw === '') {
                    continue;
                }
                if ($label === '') {
                    $v->errors()->add("installments.{$idx}.label", 'Enter an installment name.');

                    return;
                }
                if ($pctRaw === '' || ! is_numeric($pctRaw)) {
                    $v->errors()->add("installments.{$idx}.percent", 'Enter an installment percentage.');

                    return;
                }
                $active[] = (int) round((float) $pctRaw * 100);
            }
            if ($active !== []) {
                // Counted in hundredths. Each percentage is rounded to two decimals, so equal shares may miss 100 by
                // half a hundredth each (33.33 × 3 = 99.99); the last installment takes that remainder on the quotation.
                $sum = array_sum($active);
                if (2 * abs($sum - 10000) > count($active)) {
                    $formatted = rtrim(rtrim(number_format($sum / 100, 2, '.', ''), '0'), '.');
                    $v->errors()->add('installments', "Payment installment percentages must total 100% (currently {$formatted}%).");
                }
            }
        });
    }

    private function itemRules(): array
    {
        $rules = [
            'line' => ['nullable', 'ulid'], 'line_stamp' => ['nullable', 'string', 'max:64'], 'copy_source' => ['nullable', 'string', 'max:180'],
            'save_to_catalogue' => ['nullable', 'boolean'], 'group' => ['required', 'ulid'], 'room_display' => ['nullable', 'ulid'], 'included' => ['required', 'boolean'],
            'catalogue_version' => ['nullable', 'ulid'], 'name' => ['required', 'string', 'max:140'],
            'code' => ['nullable', 'string', 'max:40'], 'specification' => ['nullable', 'string', 'max:1000'],
            'brand' => ['nullable', 'string', 'max:120'], 'execution_notes' => ['nullable', 'string', 'max:2000'],
            'reference_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'remove_reference_image' => ['nullable', 'boolean'],
            'category' => ['required_without_all:catalogue_version,line', 'nullable', 'ulid'],
            'subcategory' => ['nullable', 'ulid'],
            'unit' => ['required_without_all:catalogue_version,line', 'nullable', 'regex:/\A(?:[0-9A-HJKMNP-TV-Z]{26}|__custom__|preset:[a-z.]{1,12})\z/'],
            'custom_unit_code' => ['nullable', 'required_if:unit,__custom__', 'string', 'max:20', 'regex:/\A[a-zA-Z0-9._-]{1,20}\z/'],
            'custom_unit_name' => ['nullable', 'required_if:unit,__custom__', 'string', 'max:60'],
            'custom_unit_type' => ['nullable', 'required_if:unit,__custom__', 'in:area,length,volume,count,manual'],
            'material_rate' => ['required', 'regex:'.PlanPrice::PATTERN], 'labour_rate' => ['required', 'regex:'.PlanPrice::PATTERN],
        ];
        $calculation = array_diff_key((new BoqCalculationRequest)->rules(), array_flip([
            'request_key', 'revision', 'tenant_id', 'rate', 'material_rate_minor', 'labour_rate_minor', 'total_minor',
        ]));
        $calculation['formula'] = ['nullable', 'required_if:measurement.method,formula', 'string', 'max:160'];
        $rules['measurement'] = ['required', 'array:'.implode(',', array_filter(array_keys($calculation), fn ($key) => ! str_contains($key, '.')))];
        foreach ($calculation as $key => $validation) {
            $rules['measurement.'.$key] = $validation;
        }
        if ($this->isPreview()) {
            $rules = ['name' => ['nullable', 'string'], 'code' => ['nullable', 'string'], 'group' => ['nullable', 'ulid'], 'included' => ['nullable', 'boolean'],
                'category' => ['nullable'], 'custom_unit_code' => ['nullable', 'string', 'max:20'], 'custom_unit_name' => ['nullable', 'string', 'max:60']] + $rules;
        }

        return $rules;
    }

    protected function getRedirectUrl(): string
    {
        return route('workspace.boq.show', $this->route('scope'));
    }
}
