<?php

namespace App\Domain\Boq;

use App\Domain\Boq\Models\BoqCatalogueItem;
use App\Domain\Boq\Models\BoqCatalogueItemVersion;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Boq\Models\BoqSubcategory;
use App\Domain\Boq\Models\BoqUnit;
use App\Domain\Crm\WorkspaceSettings;
use App\Domain\Entitlements\PlanPrice;
use App\Models\User;
use App\Support\FriendlyUrl;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BoqLineEditor
{
    public function __construct(private BoqTemplateService $templates, private BoqCalculations $calculations, private BoqCatalogueService $catalogue) {}

    /**
     * What the item would cost with the values typed so far. The name, code and category do not change the
     * price, so they may still be empty.
     *
     * @return array<string, mixed>
     */
    public function preview(object $scope, array $data, CostingEngine $engine): array
    {
        $line = isset($data['line']) ? $this->calculations->line($scope, $data['line']) : null;
        $saved = $line === null ? null : $this->calculations->rate($line);
        $version = $line === null && isset($data['catalogue_version']) ? $this->catalogueVersion($data['catalogue_version']) : null;
        $unit = isset($data['unit']) ? Arr::except($this->chosenUnit($data), ['id']) : match (true) {
            $saved !== null => ['code' => $saved->code, 'name' => $saved->unit_name, 'measurement_type' => $saved->measurement_type],
            $version !== null => $version->unit()->firstOrFail()->only(['code', 'name', 'measurement_type']),
            default => throw ValidationException::withMessages(['unit' => 'Choose a measurement unit.']),
        };
        $rates = ['material_rate_minor' => PlanPrice::minor($data['material_rate']), 'labour_rate_minor' => PlanPrice::minor($data['labour_rate'])];
        $result = $engine->calculate($data['measurement'], $unit, $rates);
        MeasurementRefused::whenEmpty($result, $data['measurement']);

        return $result + ['warnings' => $this->warnings($scope, $data, $result, $rates, $saved, $version)];
    }

    /**
     * Things that are allowed but are usually a slip. They never stop a save.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $result
     * @param  array{material_rate_minor: int, labour_rate_minor: int}  $rates
     * @param  object|null  $saved  the rate of the line being edited
     * @return list<string>
     */
    private function warnings(object $scope, array $data, array $result, array $rates, ?object $saved, ?BoqCatalogueItemVersion $version): array
    {
        $warnings = [];
        if ($result['unit_selling_rate_minor'] === 0) {
            $warnings[] = 'The rate is ₹0, so the client sees this item as free.';
        }
        if (bccomp($result['discount_percent'], '100', 4) === 0) {
            $warnings[] = 'The discount is 100%, so the client pays nothing for this item.';
        }
        if (bccomp($result['markup_percent'], '200', 4) > 0) {
            $warnings[] = 'The markup is '.$result['markup_percent'].'%. Check that this is what you want.';
        }
        $source = $saved ?? ($version === null ? null : (object) [
            'code' => $version->unit()->value('code'), 'material_rate_minor' => $version->material_rate_minor, 'labour_rate_minor' => $version->labour_rate_minor,
        ]);
        if ($source !== null && MeasurementEngine::unitKey((string) $source->code) !== MeasurementEngine::unitKey($result['unit_snapshot']['code'])
            && $rates['material_rate_minor'] + $rates['labour_rate_minor'] > 0
            && $rates['material_rate_minor'] === (int) $source->material_rate_minor && $rates['labour_rate_minor'] === (int) $source->labour_rate_minor) {
            $warnings[] = 'The rate is still the one for 1 '.$source->code.', but the unit is now '.$result['unit_snapshot']['code'].'. Check the rate.';
        }
        // Duplicating a line repeats the item on purpose.
        if ($version !== null && empty($data['copy_source'])) {
            $twin = $this->templates->lines($scope->id)
                ->join('boq_catalogue_item_versions as rate', fn ($join) => $join->on('rate.id', '=', 'boq_template_lines.catalogue_version_id')->on('rate.tenant_id', '=', 'boq_template_lines.tenant_id'))
                ->join('boq_template_groups as room', fn ($join) => $join->on('room.id', '=', 'boq_template_lines.group_id')->on('room.tenant_id', '=', 'boq_template_lines.tenant_id'))
                ->where('rate.catalogue_item_id', $version->catalogue_item_id)
                ->orderByRaw('room.public_id = ? DESC', [$data['room_display'] ?? $data['group'] ?? ''])->orderBy('boq_template_lines.id')
                ->first(['room.name', 'boq_template_lines.quantity']);
            if ($twin !== null) {
                $quantity = rtrim(rtrim((string) $twin->quantity, '0'), '.');
                $warnings[] = 'This item is already in this BOQ: '.$twin->name.', quantity '.$quantity.'. Add it again only if you need it twice.';
            }
        }

        return $warnings;
    }

    /** The workspace owns the transaction, authorization and request receipt. */
    public function save(User $actor, object $scope, array $data): array
    {
        $line = empty($data['line']) ? null : $this->calculations->line($scope, $data['line']);
        $group = $this->groupInRoom($scope, $data['group'], $data['room_display'] ?? null);
        $previous = json_decode($line->details ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $data['code'] = $this->itemCode($scope, $data, $line, $previous);
        $classification = isset($data['category']) ? $this->classification($data['category'], $data['subcategory'] ?? null) : null;
        if (isset($data['unit'])) {
            $data['unit'] = $this->chosenUnit($data, create: true)['id'];
        }
        $revision = $scope->revision;
        if ($line === null) {
            $created = $this->templates->mutate('line', [
                'group' => $group->public_id, 'catalogue_version' => $data['catalogue_version'] ?? $this->customRate($actor, $data), 'quantity' => '1',
                'revision' => $revision, 'request_key' => (string) Str::uuid(),
            ], $scope->public_id);
            $line = $this->calculations->line($scope, $created['line']);
            $previous = json_decode($line->details ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $revision = $created['revision'];
        }

        $details = Arr::only($data, ['name', 'code', 'specification', 'brand', 'execution_notes']);
        $details += Arr::only($previous, ['classification', 'unit', 'image']);
        if (! isset($details['image']) && ! empty($data['copy_source']) && is_string($data['copy_source'])) {
            $shortSource = FriendlyUrl::extractShortId($data['copy_source']);
            $sourceRow = $this->templates->lines($scope->id)
                ->where(function ($q) use ($data, $shortSource): void {
                    $q->where('public_id', $data['copy_source']);
                    if ($shortSource !== null) {
                        $q->orWhere('public_id', 'like', '%'.strtoupper($shortSource));
                    }
                })
                ->first(['details']);
            if ($sourceRow !== null) {
                $sourceDetails = json_decode($sourceRow->details ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                if (! empty($sourceDetails['image'])) {
                    $details['image'] = $sourceDetails['image'];
                }
            }
        }
        if (! empty($data['remove_reference_image'])) {
            unset($details['image']);
        }
        if (! empty($data['reference_image_data']) && is_string($data['reference_image_data']) && str_starts_with($data['reference_image_data'], 'data:image/webp;base64,')) {
            $details['image'] = $data['reference_image_data'];
        }
        if ($classification !== null) {
            $details['classification'] = $classification;
        }
        if (isset($data['unit'])) {
            $details['unit'] = $this->unit($data['unit']);
        }
        $details['material_rate_minor'] = PlanPrice::minor($data['material_rate']);
        $details['labour_rate_minor'] = PlanPrice::minor($data['labour_rate']);
        $placement = $line->group_id === $group->id ? [] : [
            'group_id' => $group->id,
            'position' => (int) $this->templates->lines($scope->id)->where('group_id', $group->id)->max('position') + 1,
        ];
        $this->templates->lines($scope->id)->where('id', $line->id)->update($placement + [
            'included' => (bool) $data['included'], 'details' => json_encode($details, JSON_THROW_ON_ERROR), 'updated_at' => now(),
        ]);

        return $this->saveCost($actor, $scope, $line, $data['measurement'], $data['request_key'], $revision);
    }

    public static function hasDirectQuantity(array $inputs): bool
    {
        $rows = $inputs['rows'] ?? [['Q' => '1']];
        if (($inputs['method'] ?? 'manual') !== 'manual' || count($rows) !== 1) {
            return false;
        }

        $row = reset($rows);

        return bccomp((string) ($inputs['multiplier'] ?? '1'), '1', 4) === 0
            && bccomp((string) ($row['N'] ?? '1'), '1', 4) === 0;
    }

    public function saveInline(User $actor, object $scope, array $data): array
    {
        $line = $this->calculations->line($scope, $data['line']);
        $rate = $this->calculations->rate($line);
        $current = $line->current_calculation_id === null ? null
            : $this->calculations->history($scope, $line)->where('id', $line->current_calculation_id)->firstOrFail(['inputs']);
        $defaults = app(WorkspaceSettings::class)->read()['values'];
        $templateDetails = json_decode($line->details ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        // A copied line (duplicated room, applied template) brings the inputs it was priced with.
        $carried = is_array($templateDetails['pricing_inputs'] ?? null) ? $templateDetails['pricing_inputs'] : [];
        $inputs = $current === null ? $carried + [
            'method' => 'manual', 'dimension_unit' => 'ft', 'rows' => [['Q' => $line->quantity]],
            'waste_percent' => bcdiv((string) $rate->default_waste_bps, '100', 2),
            'markup_percent' => $templateDetails['markup_percent'] ?? $defaults['markup_percent'], 'discount_percent' => $defaults['discount_percent'], 'tax_percent' => $defaults['tax_percent'],
        ] : json_decode($current->inputs, true, flags: JSON_THROW_ON_ERROR);

        if (isset($data['quantity'])) {
            if (! self::hasDirectQuantity($inputs)) {
                throw ValidationException::withMessages(['quantity' => 'Edit the takeoff to change this measured quantity.']);
            }
            $inputs['rows'] = [['Q' => $data['quantity']]];
        }
        if (isset($data['markup_percent'])) {
            $inputs['markup_percent'] = $data['markup_percent'];
        }
        $details = json_decode($line->details ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        unset($details['pricing_inputs']);
        foreach (['material_rate', 'labour_rate'] as $rateKey) {
            if (isset($data[$rateKey])) {
                $details[$rateKey.'_minor'] = PlanPrice::minor($data[$rateKey]);
            }
        }
        $this->templates->lines($scope->id)->where('id', $line->id)->update([
            'details' => json_encode($details, JSON_THROW_ON_ERROR), 'updated_at' => now(),
        ]);

        return $this->saveCost($actor, $scope, $line, $inputs, $data['request_key'], $scope->revision);
    }

    /**
     * The work group an item goes into. The room the member sees in the form decides: a group left over from
     * another room is replaced by the chosen room itself.
     */
    private function groupInRoom(object $scope, string $groupId, ?string $room): object
    {
        $groups = $this->templates->orderedGroups($scope->id)->keyBy('id');
        $group = $groups->firstWhere('public_id', $groupId);
        $top = $group;
        while ($top !== null && $top->type !== 'room' && $top->parent_id !== null) {
            $top = $groups->get($top->parent_id);
        }
        if ($group !== null && ($room === null || $top?->public_id === $room)) {
            return $group;
        }
        $chosen = $room === null ? null : $groups->firstWhere('public_id', $room);
        if ($chosen === null || ($chosen->type !== 'room' && $chosen->parent_id !== null)) {
            throw ValidationException::withMessages(['group' => 'This room is no longer in the BOQ. Choose another room.']);
        }

        return $chosen;
    }

    /** The code typed for the item, or the next free one when the box is left empty. */
    private function itemCode(object $scope, array $data, ?object $line, array $previous): string
    {
        $code = trim((string) ($data['code'] ?? ''));
        $source = match (true) {
            $line !== null => BoqCatalogueItemVersion::where('id', $line->catalogue_version_id)->value('catalogue_item_id'),
            isset($data['catalogue_version']) => $this->catalogueVersion($data['catalogue_version'])->catalogue_item_id,
            default => null,
        };
        $current = $previous['code'] ?? ($source === null ? null : BoqCatalogueItem::where('id', $source)->value('code'));
        if ($code === '') {
            return $current ?? $this->nextCode($scope, (string) $data['name']);
        }
        if ($current !== null && mb_strtoupper($current) === mb_strtoupper($code)) {
            return $code;
        }
        $owner = BoqCatalogueItem::where('code', mb_strtoupper($code))->first(['id', 'name']);
        if ($owner !== null && $owner->id !== $source) {
            throw ValidationException::withMessages(['code' => 'The code '.$code.' belongs to "'.$owner->name.'" in the Rate Catalogue. Use another code, or leave it empty for an automatic one.']);
        }

        return $code;
    }

    /** WRD-001, WRD-002 … after the first letters of the name, free in this BOQ and in the Rate Catalogue. */
    private function nextCode(object $scope, string $name): string
    {
        $letters = preg_replace('/[^A-Z]/', '', mb_strtoupper(Str::ascii($name))) ?? '';
        $prefix = (strlen($letters) >= 2 ? substr($letters, 0, 3) : 'ITM').'-';
        $used = $this->templates->lines($scope->id)->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(details, '$.code')) LIKE ?", [$prefix.'%'])
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(details, '$.code')) AS code")->pluck('code')
            ->concat(BoqCatalogueItem::where('code', 'like', $prefix.'%')->pluck('code'))
            ->mapWithKeys(fn (string $code): array => [mb_strtoupper($code) => true]);
        for ($number = 1; $used->has($candidate = sprintf('%s%03d', $prefix, $number)); $number++);

        return $candidate;
    }

    private function catalogueVersion(string $id): BoqCatalogueItemVersion
    {
        return BoqCatalogueItemVersion::where('public_id', $id)
            ->whereIn('catalogue_item_id', BoqCatalogueItem::where('status', 'active')->select('id'))->first()
            ?? throw ValidationException::withMessages(['catalogue_version' => 'This item is no longer in the Rate Catalogue. Pick another one, or choose "Custom item".']);
    }

    private function classification(string $categoryId, ?string $subcategoryId): array
    {
        $category = BoqCategory::where('public_id', $categoryId)->first()
            ?? throw ValidationException::withMessages(['category' => 'This category was removed. Choose another one.']);
        $subcategory = $subcategoryId === null ? null : (BoqSubcategory::where('public_id', $subcategoryId)->where('category_id', $category->id)->first()
            ?? throw ValidationException::withMessages(['subcategory' => 'This subcategory is not part of the chosen category. Choose another one.']));

        return ['category_id' => $category->public_id, 'trade' => $category->name,
            'subcategory_id' => $subcategory?->public_id, 'subcategory' => $subcategory?->name];
    }

    private function unit(string $id): array
    {
        $unit = BoqUnit::where('public_id', $id)->first() ?? throw ValidationException::withMessages(['unit' => 'This unit was removed. Choose another one.']);

        return ['id' => $unit->public_id] + $unit->only(['code', 'name', 'measurement_type']);
    }

    /**
     * The unit picked in the form: one of the studio's, a standard one it has not used yet, or a new one
     * typed there. "Sq.Ft" typed as a new unit is the sqft the studio already has.
     *
     * @return array{id: ?string, code: string, name: string, measurement_type: string}
     */
    private function chosenUnit(array $data, bool $create = false): array
    {
        $choice = (string) $data['unit'];
        if ($choice !== '__custom__' && ! str_starts_with($choice, 'preset:')) {
            return $this->unit($choice);
        }
        $wanted = $choice === '__custom__'
            ? ['code' => mb_strtolower(trim((string) ($data['custom_unit_code'] ?? ''))), 'name' => trim((string) ($data['custom_unit_name'] ?? '')), 'measurement_type' => (string) ($data['custom_unit_type'] ?? 'manual')]
            : (BoqCatalogueService::standardUnit(substr($choice, 7)) ?? throw ValidationException::withMessages(['unit' => 'Choose a measurement unit from the list.']));
        if ($wanted['code'] === '') {
            throw ValidationException::withMessages(['custom_unit_code' => 'Enter a short code for the new unit, for example slab.']);
        }
        $key = MeasurementEngine::unitKey($wanted['code']);
        $unit = BoqUnit::query()->orderBy('status')->orderBy('id')->get()->first(fn (BoqUnit $unit): bool => MeasurementEngine::unitKey($unit->code) === $key);
        if ($unit === null) {
            return $create ? $this->unit($this->catalogue->createUnit($wanted)->public_id) : ['id' => null] + $wanted;
        }
        $sizes = ['length', 'area', 'volume'];
        if ($unit->measurement_type !== $wanted['measurement_type'] && array_intersect($sizes, [$unit->measurement_type, $wanted['measurement_type']]) !== []) {
            throw ValidationException::withMessages([$choice === '__custom__' ? 'custom_unit_code' : 'unit' => 'The unit '.$unit->code.' already exists as '.$unit->name.' ('.$unit->measurement_type.'). Choose it from the list, or use another code.']);
        }
        if ($create && $unit->status !== 'active') {
            $unit->forceFill(['status' => 'active', 'revision' => $unit->revision + 1])->save();
        }

        return ['id' => $unit->public_id] + $unit->only(['code', 'name', 'measurement_type']);
    }

    private function saveCost(User $actor, object $scope, object $line, array $measurement, string $key, int $revision): array
    {
        $calculation = $this->calculations->save($actor, $scope->public_id, $line->public_id, $measurement + [
            'request_key' => $key, 'revision' => $revision,
        ]);

        return ['line' => $line->public_id, 'revision' => $calculation['revision'], 'result' => $calculation['result']];
    }

    /** The rate version a custom item's line rests on; it joins the Rate Catalogue only when the member asks for that. */
    private function customRate(User $actor, array $data): string
    {
        $data['default_waste_pct'] = DecimalMath::field($data['measurement']['waste_percent'], '50', 'Material wastage (%)', 'waste_percent');
        $item = empty($data['save_to_catalogue'])
            ? $this->catalogue->createOneOff($actor, $data)
            : $this->catalogue->createItem($actor, $data);

        return $item->currentVersion()->firstOrFail()->public_id;
    }
}
