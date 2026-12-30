<?php

namespace App\Domain\Crm;

use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class WorkspaceSettings
{
    public function __construct(private TenantContext $tenant) {}

    public function read(bool $fresh = false): array
    {
        $tenantId = $this->tenant->id();
        $cacheKey = 'workspace_settings_memo_'.$tenantId;
        if (! $fresh && DB::transactionLevel() === 0 && app()->bound('request') && request()->attributes->has($cacheKey)) {
            return request()->attributes->get($cacheKey);
        }

        $row = DB::table('workspace_settings')->where('tenant_id', $tenantId)->first();

        $payload = ['revision' => $row->revision ?? 0, 'values' => array_replace([
            'project_types' => ['Residential interiors', 'Commercial interiors', 'Modular kitchen'], 'property_types' => ['Apartment', 'Villa', 'Office'],
            'markup_percent' => '0', 'discount_percent' => '0', 'tax_percent' => '0', 'brand_name' => '', 'brand_tagline' => '',
            'brand_logo_path' => '', 'brand_logo_v' => 0,
            'brand_favicon_path' => '', 'brand_favicon_v' => 0, 'browser_title' => '',
            'quotation_banner_path' => '', 'signature_path' => '',
            'quote_terms' => '', 'quote_footer' => '',
            'office_opens' => OfficeHours::DEFAULT_OPENS, 'office_closes' => OfficeHours::DEFAULT_CLOSES,
            'tour_enabled' => false, 'assistant_enabled' => false,
        ], $row === null ? [] : json_decode($row->preferences, true, flags: JSON_THROW_ON_ERROR))];

        foreach (['markup_percent', 'discount_percent', 'tax_percent'] as $percent) {
            $payload['values'][$percent] = self::plainDecimal((string) $payload['values'][$percent]);
        }

        if (DB::transactionLevel() === 0 && app()->bound('request')) {
            request()->attributes->set($cacheKey, $payload);
        }

        return $payload;
    }

    public function officeHours(): OfficeHours
    {
        $values = $this->read()['values'];

        return new OfficeHours($values['office_opens'], $values['office_closes']);
    }

    public function save(User $actor, array $input): void
    {
        $rules = ['revision' => ['required', 'integer', 'min:0'], 'project_types' => ['required', 'array', 'min:1', 'max:30'], 'property_types' => ['required', 'array', 'min:1', 'max:30'],
            'project_types.*' => ['required', 'string', 'max:80', 'distinct:ignore_case'], 'property_types.*' => ['required', 'string', 'max:80', 'distinct:ignore_case'],
            'markup_percent' => ['required', 'string', 'regex:/\A(?:1000(?:\.0{1,4})?|[0-9]{1,3}(?:\.[0-9]{1,4})?)\z/'],
            'discount_percent' => ['required', 'string', 'regex:/\A(?:100(?:\.0{1,4})?|[0-9]{1,2}(?:\.[0-9]{1,4})?)\z/'],
            'tax_percent' => ['required', 'string', 'regex:/\A(?:100(?:\.0{1,4})?|[0-9]{1,2}(?:\.[0-9]{1,4})?)\z/'],
            'brand_name' => ['nullable', 'string', 'max:120'], 'brand_tagline' => ['nullable', 'string', 'max:160'],
            'browser_title' => ['nullable', 'string', 'max:60'],
            'quote_terms' => ['nullable', 'string', 'max:1000'], 'quote_footer' => ['nullable', 'string', 'max:240'],
            'office_opens' => ['sometimes', 'required', 'date_format:H:i'], 'office_closes' => ['sometimes', 'required', 'date_format:H:i']];
        $unknown = array_diff(array_keys($input), ['revision', 'project_types', 'property_types', 'markup_percent', 'discount_percent', 'tax_percent', 'brand_name', 'brand_tagline', 'browser_title', 'quote_terms', 'quote_footer', 'office_opens', 'office_closes']);
        if ($unknown !== []) {
            throw ValidationException::withMessages(array_fill_keys($unknown, 'This setting is not available.'));
        }
        // Each refusal names the field in the studio's own words: the settings page shows it under that field.
        $messages = ['project_types.required' => 'Add at least one project type.', 'property_types.required' => 'Add at least one property type.',
            'project_types.max' => 'Keep at most 30 project types.', 'property_types.max' => 'Keep at most 30 property types.',
            'project_types.*.max' => 'A project type can have at most 80 characters.', 'property_types.*.max' => 'A property type can have at most 80 characters.',
            'project_types.*.distinct' => 'Each project type can be listed only once.', 'property_types.*.distinct' => 'Each property type can be listed only once.',
            'markup_percent.regex' => 'Default markup must be a number from 0 to 1000, with at most 4 decimals.',
            'discount_percent.regex' => 'Default discount must be a number from 0 to 100, with at most 4 decimals.',
            'tax_percent.regex' => 'Default tax / GST must be a number from 0 to 100, with at most 4 decimals.',
            'markup_percent.required' => 'Enter the default markup % (0 for none).', 'discount_percent.required' => 'Enter the default discount % (0 for none).',
            'tax_percent.required' => 'Enter the default tax / GST % (0 for none).',
            'office_opens.required' => 'Choose the office opening time.', 'office_closes.required' => 'Choose the office closing time.',
            'office_opens.date_format' => 'Choose a valid office opening time.', 'office_closes.date_format' => 'Choose a valid office closing time.'];
        $names = ['brand_name' => 'quotation brand name', 'brand_tagline' => 'company tagline', 'quote_footer' => 'quotation footer note',
            'quote_terms' => 'default quotation terms', 'browser_title' => 'browser title', 'project_types' => 'project types', 'property_types' => 'property types',
            'project_types.*' => 'project type', 'property_types.*' => 'property type'];
        $data = Validator::make($input, $rules, $messages, $names)->validate();
        foreach (['markup_percent', 'discount_percent', 'tax_percent'] as $percent) {
            $data[$percent] = self::plainDecimal((string) $data[$percent]);
        }
        DB::transaction(function () use ($actor, $data): void {
            DB::table('tenants')->where('id', $this->tenant->id())->where('status', 'active')->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize(Permission::ManageCompany->value);
            $current = $this->read(fresh: true);
            if ((int) $data['revision'] !== (int) $current['revision']) {
                throw new PlanConflict('Workspace settings changed. Reload before saving.');
            }
            $values = array_replace($current['values'], array_diff_key($data, ['revision' => true]), ['tour_enabled' => false, 'assistant_enabled' => false]);
            if ($values['office_closes'] <= $values['office_opens']) {
                throw ValidationException::withMessages(['office_closes' => 'Office closing time must be after the opening time.']);
            }
            DB::table('workspace_settings')->upsert(['tenant_id' => $this->tenant->id(), 'revision' => $current['revision'] + 1,
                'preferences' => json_encode($values, JSON_THROW_ON_ERROR), 'updated_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()], ['tenant_id'], ['revision', 'preferences', 'updated_by', 'updated_at']);
            if (app()->bound('request')) {
                request()->attributes->remove('workspace_settings_memo_'.$this->tenant->id());
            }
        }, 3);
    }

    /** "05" and "5" are the same percentage; the costing engine only accepts the second form. */
    private static function plainDecimal(string $value): string
    {
        return preg_replace('/\A0+(?=\d)/', '', $value) ?? $value;
    }

    public function saveBrandLogo(User $actor, string $relativePath): void
    {
        $this->put($actor, ['brand_logo_path' => $relativePath, 'brand_logo_v' => time()]);
    }

    public function removeBrandLogo(User $actor): void
    {
        $this->put($actor, ['brand_logo_path' => '', 'brand_logo_v' => 0]);
    }

    public function saveBrandFavicon(User $actor, string $relativePath): void
    {
        $this->put($actor, ['brand_favicon_path' => $relativePath, 'brand_favicon_v' => time()]);
    }

    public function removeBrandFavicon(User $actor): void
    {
        $this->put($actor, ['brand_favicon_path' => '', 'brand_favicon_v' => 0]);
    }

    public function saveBrowserTitle(User $actor, string $browserTitle): void
    {
        $this->put($actor, ['browser_title' => trim($browserTitle)]);
    }

    /** One of StudioImages::KINDS; an empty path takes the picture away. */
    public function saveImage(User $actor, string $kind, string $relativePath): void
    {
        $this->put($actor, [$kind.'_path' => $relativePath]);
    }

    /** @param  array<string, mixed>  $changed */
    private function put(User $actor, array $changed): void
    {
        DB::transaction(function () use ($actor, $changed): void {
            $tenantId = $this->tenant->id();
            DB::table('tenants')->where('id', $tenantId)->where('status', 'active')->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize(Permission::ManageCompany->value);
            $current = $this->read(fresh: true);
            DB::table('workspace_settings')->upsert([
                'tenant_id' => $tenantId,
                'revision' => (int) $current['revision'] + 1,
                'preferences' => json_encode(array_replace($current['values'], $changed), JSON_THROW_ON_ERROR),
                'updated_by' => $actor->id,
                'created_at' => now(),
                'updated_at' => now(),
            ], ['tenant_id'], ['revision', 'preferences', 'updated_by', 'updated_at']);
            if (app()->bound('request')) {
                request()->attributes->remove('workspace_settings_memo_'.$tenantId);
            }
        }, 3);
    }
}
