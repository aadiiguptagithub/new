@use('App\Domain\Boq\BoqCatalogueService')
@use('App\Domain\Boq\BoqWorkspace')
@use('App\Domain\Boq\MeasurementEngine')
@use('App\Domain\Entitlements\PlanPrice')
@php
    $editing = $editorLine !== null && ! $copyItem;
    $copying = $editorLine !== null && $copyItem;
    $editorTitle = $editing ? 'Edit BOQ item' : ($copying ? 'Duplicate BOQ item' : 'Add new BOQ item');
    $scopeReference = $friendlyScope ?? \App\Support\FriendlyUrl::ref($boqReference ?? null, $boq['scope'], $boq['lead']['name'] ?? null, $boq['name']);
    // "24.0000" is shown as 24, and a size that is not set is an empty box, not 0.
    $plain = fn ($value) => is_string($value) && preg_match('/\A\d+\.\d+\z/', $value) === 1 ? rtrim(rtrim($value, '0'), '.') : (string) $value;
    $inputs = $editorLine['inputs'] ?? [];
    $rateInput = fn ($value) => \Illuminate\Support\Str::chopEnd(str_replace(',', '', PlanPrice::format((int) $value)), '.00');
    $nextGroup = $filters['add_item_group'] ?? null;
    $nextGroup = isset($roomFor[$nextGroup]) ? $nextGroup : null;
    $groupValue = old('group', $editorLine['group'] ?? $nextGroup ?? $selectedRoom);
    $rootValue = $groupValue ? ($roomFor[$groupValue] ?? '') : ($rooms->first()['group'] ?? '');
    // An item typed for this BOQ only, or one taken out of the catalogue since, is duplicated as a custom item.
    $catalogueValue = old('catalogue_version', $copying && $editorLine['in_catalogue'] ? $editorLine['rate_version'] : '');
    $categoryValue = old('category', $editorLine['category_id'] ?? '');
    $subcategoryValue = old('subcategory', $editorLine['subcategory_id'] ?? '');
    $unitValue = old('unit', $editorLine['unit_id'] ?? '');
    $targetName = $projectOverview['project']->name ?? $boq['name'];
    $categoryIds = $categories->keyBy('id');
    $existingUnits = $units->map(fn ($unit) => MeasurementEngine::unitKey($unit->code))->all();
    $newUnits = array_filter(array_map(BoqCatalogueService::standardUnit(...), BoqCatalogueService::ITEM_FORM_UNITS),
        fn ($unit) => ! in_array(MeasurementEngine::unitKey($unit['code']), $existingUnits, true));
    $hasOptionalDetails = filled(old('brand', $editorLine['brand'] ?? '')) || filled(old('execution_notes', $editorLine['execution_notes'] ?? ''));
    $hasTaxOverrides = (float) old('measurement.discount_percent', $inputs['discount_percent'] ?? 0) > 0;
@endphp
<x-drawer id="boq-item" :title="$editorTitle" :description="$editing ? 'Update room assignment, quantity and unit rate.' : 'Pick an item from your Rate Catalogue or enter a custom work item for any room.'"
    class="sales-form-drawer boq-item-editor" :initial-open="$editorLine !== null || $nextGroup !== null || (old('boq_editor') && $errors->any())">
    <form id="boq-item-form" method="post" enctype="multipart/form-data" class="stack boq-editor-cards" action="{{ route('workspace.boq.mutate', [$boq['scope'], 'item']) }}" data-submit-once data-panel-mutation data-panel-errors
        data-boq-item-editor="{{ $editing ? 'edit' : ($copying ? 'copy' : 'add') }}" data-preview-url="{{ route('workspace.boq.item-preview', $boq['scope']) }}" data-boq-url="{{ route('workspace.boq.show', $scopeReference) }}"
        data-boq-methods="{{ json_encode(MeasurementEngine::METHODS_BY_TYPE) }}" data-boq-known-units="{{ json_encode(array_map(array_keys(...), MeasurementEngine::UNIT_FACTORS)) }}">
        @include('workspace.boq.template-controls')
        <input type="hidden" name="boq_editor" value="1">
        <input type="hidden" name="line_stamp" value="{{ $editing ? BoqWorkspace::lineStamp($editorLine) : 'new' }}">
        @if($copyItem)<input type="hidden" name="copy_source" value="{{ $editorLine['line'] ?? '' }}">@endif
        @if($editing)<input type="hidden" name="line" value="{{ $editorLine['line'] }}">@endif
        @if($errors->any() && old('boq_editor'))
            <div class="notice" role="alert"><ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
        @endif

        <div class="boq-editor-context">
            <x-icon name="home" />
            <div>
                <small>{{ $editing ? 'Editing an item in the' : ($copying ? 'Duplicating an item in the' : 'Adding an item to the') }} {{ $projectOverview['project'] ? 'project' : 'lead BOQ' }}</small>
                <strong>{{ $boq['lead']['name'] }} · {{ $targetName }}</strong>
            </div>
        </div>

        <x-ai-autofill
            context="boq_item"
            placeholder="e.g. Master bedroom 8x7 ft sliding acrylic wardrobe, ₹1450/sqft, 15% markup…"
        />

        <section class="stack boq-editor-card">
            <div class="boq-editor-step-head">
                <span class="boq-editor-step-num">1</span>
                <div>
                    <h3>Select work item &amp; room</h3>
                    <small class="muted">Every Rate Catalogue item works across any room — choose the item and assign its space.</small>
                </div>
            </div>

            <div class="form-grid">
                <x-lead-select id="boq-editor-room" name="room_display" label="Room / Space">
                    @if(in_array(null, $roomFor, true))<option value="" @selected($rootValue === '')>No room</option>@endif
                    @foreach($rooms as $room)
                        <option value="{{ $room['group'] }}" @selected($rootValue === $room['group'])>{{ $room['name'] }}</option>
                    @endforeach
                </x-lead-select>

                @unless($editing)
                    <div class="boq-catalogue-picker">
                        <x-lead-select id="boq-item-catalogue" name="catalogue_version" label="Pick from Rate Catalogue">
                            <option value="">— Custom item (enter manually) —</option>
                            @if($catalogueValue !== '' && ! $catalogue->contains(fn ($item) => $item->currentVersion?->public_id === $catalogueValue))
                                <option value="{{ $catalogueValue }}" selected>Original catalogue version</option>
                            @endif
                            @include('workspace.boq.builder-catalogue-options', ['chosenRate' => $catalogueValue])
                        </x-lead-select>
                        @if($catalogueSearch)
                            <label class="field"><span class="muted">Only the first {{ $catalogue->count() }} items are listed. Search for the others:</span>
                                <input type="search" maxlength="80" placeholder="Item name or code" autocomplete="off" data-boq-catalogue-search="{{ route('workspace.boq.item.catalogue', $boq['scope']) }}">
                            </label>
                            <p class="boq-editor-help" role="status" data-boq-catalogue-found></p>
                        @endif
                    </div>
                @else
                    <x-input name="code" label="Item code" :value="$editorLine['code'] ?? ''" maxlength="40" />
                @endunless
            </div>

            <x-input name="name" label="Item / work description *" :autofocus="$nextGroup !== null" :value="$editorLine['name'] ?? ''" required maxlength="140" placeholder="e.g. Hinged Wardrobe, Modular Base Cabinets, False Ceiling" />

            <div class="form-grid">
                <x-lead-select id="boq-item-category" name="category" label="Work category">
                    <option value="">Choose category</option>
                    @if($editorLine && $categoryValue === $editorLine['category_id'] && ! $categories->contains('public_id', $categoryValue))
                        <option value="{{ $categoryValue }}" selected>{{ $editorLine['trade'] }}</option>
                    @endif
                    @foreach($categories as $category)
                        <option value="{{ $category->public_id }}" @selected($categoryValue === $category->public_id)>{{ $category->name }}</option>
                    @endforeach
                </x-lead-select>

                <x-lead-select id="boq-item-subcategory" name="subcategory" label="Subcategory (optional)">
                    <option value="">No subcategory</option>
                    @if($editorLine && filled($subcategoryValue) && $subcategoryValue === $editorLine['subcategory_id'] && ! $subcategories->contains('public_id', $subcategoryValue))
                        <option value="{{ $subcategoryValue }}" data-category="{{ $editorLine['category_id'] }}" selected>{{ $editorLine['subcategory'] }}</option>
                    @endif
                    @foreach($subcategories as $subcategory)
                        @if($categoryIds->has($subcategory->category_id))
                            <option value="{{ $subcategory->public_id }}" data-category="{{ $categoryIds->get($subcategory->category_id)->public_id }}" @selected($subcategoryValue === $subcategory->public_id)>{{ $subcategory->name }}</option>
                        @endif
                    @endforeach
                </x-lead-select>
            </div>

            <div class="form-grid">
                <x-lead-select id="boq-item-unit" name="unit" label="Measurement unit">
                    <option value="">Choose unit</option>
                    @if($editorLine && $unitValue === $editorLine['unit_id'] && ! $units->contains('public_id', $unitValue))
                        <option value="{{ $unitValue }}" data-unit-code="{{ $editorLine['unit'] }}" data-unit-type="{{ $editorLine['unit_type'] }}" selected>{{ $editorLine['unit_name'] }} ({{ $editorLine['unit'] }})</option>
                    @endif
                    @foreach($units as $unit)
                        <option value="{{ $unit->public_id }}" data-unit-code="{{ $unit->code }}" data-unit-type="{{ $unit->measurement_type }}" @selected($unitValue === $unit->public_id)>{{ $unit->name }} ({{ $unit->code }})</option>
                    @endforeach
                    @foreach($newUnits as $preset)
                        <option value="preset:{{ $preset['code'] }}" data-unit-code="{{ $preset['code'] }}" data-unit-type="{{ $preset['measurement_type'] }}" @selected($unitValue === 'preset:'.$preset['code'])>{{ $preset['name'] }} ({{ $preset['code'] }})</option>
                    @endforeach
                    <option value="__custom__" @selected($unitValue === '__custom__')>+ Create custom unit…</option>
                </x-lead-select>

                @unless($editing)
                    <x-input name="code" label="Item code (optional)" :value="$editorLine['code'] ?? ''" maxlength="40" placeholder="Automatic if left empty" />
                @endunless
            </div>

            <div class="form-grid" data-boq-custom-unit @if($unitValue !== '__custom__') hidden @endif>
                <x-input name="custom_unit_code" label="Custom unit code" :value="old('custom_unit_code', '')" maxlength="20" placeholder="e.g. slab" />
                <x-input name="custom_unit_name" label="Custom unit name" :value="old('custom_unit_name', '')" maxlength="60" placeholder="e.g. Marble slab" />
                <x-lead-select id="boq-custom-unit-type" name="custom_unit_type" label="Measurement type">
                    @foreach(['manual' => 'Lump sum or other', 'count' => 'Count (like nos)', 'area' => 'Area (like sqft)', 'length' => 'Length (like rft)', 'volume' => 'Volume (like cu.ft)'] as $uType => $uLabel)
                        <option value="{{ $uType }}" @selected(old('custom_unit_type', 'manual') === $uType)>{{ $uLabel }}</option>
                    @endforeach
                </x-lead-select>
            </div>

            <div hidden>
                <x-lead-select id="boq-item-group" name="group" label="Work group" required>
                    @foreach($groups as $group)
                        <option value="{{ $group['group'] }}" data-room="{{ $roomFor[$group['group']] ?? '' }}" @selected(($groupValue ?? $rootValue) === $group['group'])>{{ $group['name'] }}</option>
                    @endforeach
                </x-lead-select>
            </div>

            <label class="field" for="boq-item-spec">Specification &amp; material details (shown on quotation)
                <textarea id="boq-item-spec" name="specification" rows="2" maxlength="1000" placeholder="Plywood grade, laminate/finish, hardware make…">{{ old('specification', $editorLine['specification'] ?? '') }}</textarea>
            </label>

            <div class="stack boq-image-upload-box" data-boq-image-picker>
                <div class="boq-installments-head">
                    <div>
                        <strong class="boq-installments-title">Reference finish / design image (optional)</strong>
                        <small class="muted">JPG, PNG or WebP. Shown in the BOQ and on the quotation PDF and web link.</small>
                    </div>
                </div>
                <div class="boq-image-preview-row" data-boq-image-preview @if(empty($editorLine['image'])) hidden @endif>
                    <img class="boq-image-preview-thumb" data-boq-image-thumb src="{{ $editorLine['image'] ?? '' }}" alt="Reference finish preview" width="52" height="52">
                    @if(!empty($editorLine['image']) && $editing)
                        <label class="boq-include-check">
                            <input type="checkbox" name="remove_reference_image" value="1">
                            <span>Remove current image</span>
                        </label>
                    @else
                        <small class="muted">Selected image will be attached to this line item.</small>
                    @endif
                </div>
                <input type="file" name="reference_image" accept="image/jpeg,image/png,image/webp" aria-label="Reference finish or design image">
                <p class="field-error" role="alert" data-boq-image-error hidden></p>
            </div>

            <details class="boq-optional-details" @if($hasOptionalDetails) open @endif>
                <summary>Brand &amp; execution notes (optional)</summary>
                <div class="stack boq-optional-body">
                    <x-input name="brand" label="Brand / manufacturer" :value="$editorLine['brand'] ?? ''" maxlength="120" placeholder="e.g. CenturyPly, Hettich, Saint-Gobain, Asian Paints" />
                    <label class="field" for="boq-item-notes">Execution notes / exclusions
                        <textarea id="boq-item-notes" name="execution_notes" rows="2" maxlength="2000" placeholder="Internal or client execution notes">{{ old('execution_notes', $editorLine['execution_notes'] ?? '') }}</textarea>
                    </label>
                </div>
            </details>
        </section>

        @include('workspace.boq.builder-item-measurement')

        <section class="stack boq-editor-card">
            <div class="boq-editor-step-head">
                <span class="boq-editor-step-num">3</span>
                <div>
                    <h3>Unit rate &amp; client pricing</h3>
                    <small class="muted">Adjust material, labour, or margin for this client if needed.</small>
                </div>
            </div>

            <div class="form-grid boq-editor-price">
                <x-input name="material_rate" label="Material / unit (₹)" :value="$rateInput($editorLine['material_rate_minor'] ?? 0)" inputmode="decimal" required />
                <x-input name="labour_rate" label="Labour / unit (₹)" :value="$rateInput($editorLine['labour_rate_minor'] ?? 0)" inputmode="decimal" required />
                <x-input name="measurement[markup_percent]" id="boq-item-markup" error-key="measurement.markup_percent" label="Markup (%)"
                    :value="$plain(old('measurement.markup_percent', $inputs['markup_percent'] ?? $workspaceDefaults['markup_percent'] ?? '0'))" inputmode="decimal" required />
            </div>

            <details class="boq-optional-details" @if($hasTaxOverrides) open @endif>
                <summary>Discount &amp; GST (%) (default GST: {{ $inputs['tax_percent'] ?? $workspaceDefaults['tax_percent'] ?? '18' }}%)</summary>
                <div class="form-grid boq-optional-body">
                    @foreach(['discount_percent' => 'Line discount (%)', 'tax_percent' => 'GST (%)'] as $key => $label)
                        <x-input :name="'measurement['.$key.']'" :id="'boq-item-'.$key" :error-key="'measurement.'.$key" :label="$label"
                            :value="$plain(old('measurement.'.$key, $inputs[$key] ?? $workspaceDefaults[$key] ?? '0'))" inputmode="decimal" required />
                    @endforeach
                </div>
            </details>

            <dl class="boq-editor-quantities boq-editor-money">
                <div class="boq-editor-billable"><dt>Client unit selling rate</dt><dd><output data-boq-selling-rate>—</output></dd></div>
                <div><dt>Amount</dt><dd><output data-boq-line-amount>—</output></dd></div>
                <div data-boq-discount-row hidden><dt>Discount</dt><dd><output data-boq-line-discount>—</output></dd></div>
                <div><dt>GST</dt><dd><output data-boq-line-tax>—</output></dd></div>
                <div class="boq-editor-billable"><dt>Line total</dt><dd><output data-boq-line-total>—</output></dd></div>
            </dl>
            <p class="boq-editor-help" role="status" data-boq-preview-result></p>
            <ul class="boq-editor-warnings" role="status" data-boq-preview-warnings hidden></ul>

            <input type="hidden" name="included" value="0">
            <label class="boq-include-check">
                <input type="checkbox" name="included" value="1" @checked(old('included', $editorLine['included'] ?? true))>
                <span><strong>Include in client quotation</strong><small class="muted">Uncheck to keep as an optional/excluded line item</small></span>
            </label>
            @unless($editing)
                <label class="boq-include-check" data-boq-save-catalogue>
                    <input type="checkbox" name="save_to_catalogue" value="1" @checked(old('save_to_catalogue'))>
                    <span><strong>Save this item in the Rate Catalogue too</strong><small class="muted">Then it can be picked in other BOQs. Otherwise it stays in this BOQ only.</small></span>
                </label>
            @endunless
        </section>
    </form>
    <x-slot:footer>
        <div class="boq-item-bar" role="alert" data-boq-item-bar hidden></div>
        @if($editing)<a class="button boq-item-history" href="{{ route('workspace.boq.calculations.show', [$scopeReference, \App\Support\FriendlyUrl::id($editorLine['line'], $editorLine['name'] ?? null)]) }}">Calculation history</a>@endif
        <x-button type="button" class="boq-item-cancel" data-dialog-close>Cancel</x-button>
        @unless($editing)<x-button form="boq-item-form" name="add_another" value="1">Save &amp; add another</x-button>@endunless
        <x-button primary form="boq-item-form"><x-icon name="check" />{{ $editing ? 'Save changes' : 'Add to BOQ' }}</x-button>
    </x-slot:footer>
</x-drawer>
