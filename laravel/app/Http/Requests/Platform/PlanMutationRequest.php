<?php

namespace App\Http\Requests\Platform;

use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\PlanPrice;
use App\Domain\Entitlements\StorageAllowance;
use App\Domain\Identity\Models\PlatformUser;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

abstract class PlanMutationRequest extends FormRequest
{
    abstract public function rules(): array;

    public function actor(): PlatformUser
    {
        $actor = $this->user();
        if (! $actor instanceof PlatformUser) {
            throw new AuthorizationException;
        }

        return $actor;
    }

    public function authorize(): bool
    {
        return Gate::allows('manage', Plan::class);
    }

    protected function prepareForValidation(): void
    {
        if ($this->header('Idempotency-Key') && ! $this->has('request_key')) {
            $this->merge(['request_key' => $this->header('Idempotency-Key')]);
        }
    }

    /** @var list<string> */
    public const FEATURE_FLAGS = ['unlimited_leads', 'boq_pdf_only', 'conversion_api', 'personal_whatsapp', 'whatsapp_business_api', 'site_visit', 'mobile_app', 'web_access', 'custom_seats', 'custom_storage'];

    protected function controls(bool $existing = false): array
    {
        return ['request_key' => ['required', 'uuid'], 'form' => ['sometimes', 'string', 'max:80']] + ($existing ? ['revision' => ['required', 'integer', 'min:1', 'max:2147483647']] : []);
    }

    protected function prices(): array
    {
        return ['currency' => ['required', 'in:INR'], 'monthly_price' => ['required', 'string', 'regex:'.PlanPrice::PATTERN], 'annual_price' => ['required', 'string', 'regex:'.PlanPrice::PATTERN]] + $this->termPrices();
    }

    protected function limits(): array
    {
        return ['seat_limit' => ['sometimes', 'integer', 'between:0,100000'], 'project_limit' => ['sometimes', 'integer', 'between:0,1000000'], 'boq_limit' => ['sometimes', 'integer', 'between:0,1000000'], 'quotation_limit' => ['sometimes', 'integer', 'between:0,1000000'], 'widget_limit' => ['sometimes', 'integer', 'between:0,100000'], 'lead_limit' => ['sometimes', 'integer', 'between:0,1000000'], 'ai_limit' => ['sometimes', 'nullable', 'integer', 'between:0,100000'], 'whatsapp_qr_limit' => ['sometimes', 'integer', 'between:0,100'], 'whatsapp_api_limit' => ['sometimes', 'integer', 'between:0,100'], 'storage_limit_bytes' => ['sometimes', 'integer', 'between:0,1099511627776', Rule::prohibitedIf($this->has('storage_limit_gb'))], 'storage_limit_gb' => ['sometimes', 'string', 'regex:'.StorageAllowance::PATTERN], 'meta_integration' => ['sometimes', 'boolean'], 'google_integration' => ['sometimes', 'boolean']]
            + array_fill_keys(self::FEATURE_FLAGS, ['sometimes', 'boolean'])
            + ['automation_level' => ['sometimes', 'in:none,standard,advanced']];
    }

    /**
     * Quarterly and half-yearly prices are optional. Left empty they follow the monthly price.
     *
     * @return array<string, list<string>>
     */
    protected function termPrices(): array
    {
        return ['quarterly_price' => ['sometimes', 'nullable', 'string', 'regex:'.PlanPrice::PATTERN], 'half_yearly_price' => ['sometimes', 'nullable', 'string', 'regex:'.PlanPrice::PATTERN]];
    }

    /**
     * A plan is either free on every term or priced on every term, so no term can be given away by
     * leaving one price at zero. A longer term never costs more than paying month by month.
     */
    private function checkPrices(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['monthly_price', 'annual_price', 'quarterly_price', 'half_yearly_price'])
            || ! is_string($this->input('monthly_price')) || ! is_string($this->input('annual_price'))) {
            return;
        }
        $monthly = PlanPrice::minor($this->input('monthly_price'));
        $annual = PlanPrice::minor($this->input('annual_price'));
        if ($monthly > 0 && $annual === 0) {
            $validator->errors()->add('annual_price', 'A paid plan needs a yearly price. Enter it, or set the monthly price to 0 for a free plan.');
        }
        if ($monthly === 0 && $annual > 0) {
            $validator->errors()->add('monthly_price', 'A paid plan needs a monthly price. Enter it, or set the yearly price to 0 for a free plan.');
        }
        foreach (['quarterly_price' => ['Quarterly', 3], 'half_yearly_price' => ['Half-yearly', 6]] as $field => [$label, $months]) {
            $typed = $this->input($field);
            if (! is_string($typed) || $typed === '') {
                continue;
            }
            $term = PlanPrice::minor($typed);
            if ($term > 0 && $monthly === 0) {
                $validator->errors()->add($field, $label.' price must be empty or 0 on a free plan.');
            } elseif ($term > $monthly * $months) {
                $validator->errors()->add($field, $label.' price cannot be more than '.$months.' × the monthly price. Leave it empty to follow the monthly price.');
            }
        }
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if (array_key_exists('storage_limit_gb', $this->rules()) && $this->has('storage_limit_gb') && ! $validator->errors()->has('storage_limit_gb')) {
                try {
                    StorageAllowance::bytes($this->input('storage_limit_gb'));
                } catch (\InvalidArgumentException $exception) {
                    $validator->errors()->add('storage_limit_gb', $exception->getMessage());
                }
            }
            $this->checkPrices($validator);
            foreach (array_diff(array_keys($this->all()), array_merge(array_keys($this->rules()), ['_token', '_method', 'admin_password'])) as $field) {
                $validator->errors()->add($field, 'This field is not allowed.');
            }
            if ($this->header('Idempotency-Key') && $this->header('Idempotency-Key') !== $this->input('request_key')) {
                $validator->errors()->add('request_key', 'The request key must match the Idempotency-Key header.');
            }
        }];
    }
}
