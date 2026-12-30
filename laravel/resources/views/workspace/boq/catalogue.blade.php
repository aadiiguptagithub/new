@php
    $hasActiveFilter = array_filter($filters) !== [];
    $activeUnitsCount = $allUnits->where('status', 'active')->count();
    // The unit form and the new-item form share the field names "code" and "name": a refused unit opens the units drawer again, not the new-item one.
    $unitRefused = (bool) old('unit_form') && $errors->any();
@endphp
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Rate Catalogue', 'description' => 'Reusable finishes, fixtures, joinery and service rates ready to add into any room.'])
    @slot('pageActions')
        <x-button type="button" data-dialog-open="catalogue-units"><x-icon name="layers" />Configured units ({{ $activeUnitsCount }})</x-button>
        @if($canEdit)
            <x-button type="button" data-dialog-open="catalogue-import"><x-icon name="cloud" />Import CSV</x-button>
            <x-button type="button" primary data-dialog-open="new-catalogue-item"><x-icon name="add" />Create custom item</x-button>
        @endif
    @endslot

    @if($canEdit && $scope?->status === 'active' && $rooms->isNotEmpty())
        <section class="card catalogue-scope-bar" aria-label="BOQ room target">
            <div class="catalogue-scope-copy">
                <span class="taxonomy-icon-badge" aria-hidden="true"><x-icon name="home" /></span>
                <div>
                    <strong>Adding items to {{ $scope->name }}</strong>
                    <small class="muted">Pick a target room to add catalogue rates in one click.</small>
                </div>
            </div>
            <form method="get" action="{{ route('workspace.catalogue.index') }}" class="row catalogue-scope-form" id="rate-catalogue-room">
                <input type="hidden" name="scope" value="{{ $scope->public_id }}">
                @foreach(array_filter($filters) as $filterName => $filterValue)
                    <input type="hidden" name="{{ $filterName }}" value="{{ $filterValue }}">
                @endforeach
                <x-lead-select id="catalogue-room" name="room" label="Add to:">
                    <option value="">Choose room</option>
                    @foreach($rooms as $option)
                        <option value="{{ $option->public_id }}" @selected($room?->public_id === $option->public_id)>{{ $option->name }}</option>
                    @endforeach
                </x-lead-select>
                <x-button type="submit">Use room</x-button>
            </form>
        </section>
    @endif

    {{-- A refused action that no drawer of this page opens again for (such as "Add to BOQ" with a quantity of 0) says why here. --}}
    @if($errors->any() && ! $unitRefused && ! $errors->hasAny(['code', 'name', 'category', 'unit', 'material_rate', 'labour_rate', 'csv_file']))
        <div class="notice" role="alert" data-catalogue-errors><ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
    @endif

    <section class="card taxonomy-toolbar" aria-label="Filter Rate Catalogue">
        <form class="taxonomy-filter-bar" method="get" action="{{ route('workspace.catalogue.index') }}">
            @foreach($catalogueContext as $ctxKey => $ctxVal)
                <input type="hidden" name="{{ $ctxKey }}" value="{{ $ctxVal }}">
            @endforeach
            <div class="field taxonomy-search-field">
                <x-icon name="search" />
                <input type="search" class="taxonomy-search-input" name="search" value="{{ $filters['search'] ?? '' }}" maxlength="80" placeholder="Search item name or code…" aria-label="Search rate catalogue">
            </div>
            <div class="field taxonomy-select-field">
                <select name="category" aria-label="Filter by category">
                    <option value="">All categories</option>
                    @foreach($categories as $cat)
                        <option value="{{ $cat->public_id }}" @selected(($filters['category'] ?? '') === $cat->public_id)>{{ $cat->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field taxonomy-select-field">
                <select name="unit" aria-label="Filter by unit">
                    <option value="">All units</option>
                    @foreach($allUnits as $u)
                        <option value="{{ $u->public_id }}" @selected(($filters['unit'] ?? '') === $u->public_id)>{{ $u->code }} · {{ $u->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field taxonomy-select-field">
                <select name="status" aria-label="Filter by status">
                    <option value="">All statuses</option>
                    <option value="active" @selected(($filters['status'] ?? '') === 'active')>Active</option>
                    <option value="archived" @selected(($filters['status'] ?? '') === 'archived')>Archived</option>
                </select>
            </div>
            <div class="row taxonomy-filter-actions">
                <x-button primary type="submit"><x-icon name="filter" />Filter</x-button>
                @if($hasActiveFilter)
                    <a class="button" href="{{ route('workspace.catalogue.index', $catalogueContext) }}">Reset</a>
                @endif
            </div>
        </form>
    </section>

    <div class="sales-cards catalogue-cards-grid">
        @forelse($items as $item)
            @php($rate = $item->currentVersion)
            <article class="card sales-item-card catalogue-card">
                <div class="catalogue-card-head">
                    <div class="catalogue-card-tags">
                        <span class="catalogue-category-tag">{{ $item->category?->name ?? 'Uncategorized' }}</span>
                        @if($item->subcategory)
                            <span class="catalogue-subcategory-tag">{{ $item->subcategory->name }}</span>
                        @endif
                    </div>
                    <div class="row catalogue-card-badges">
                        @if($item->status !== 'active')
                            <x-badge tone="neutral">Archived</x-badge>
                        @endif
                        <span class="catalogue-code-chip">{{ $item->code }}</span>
                    </div>
                </div>

                <h2 class="catalogue-card-title">{{ $item->name }}</h2>
                @if($item->specification)
                    <p class="catalogue-card-spec muted">{{ $item->specification }}</p>
                @endif

                <dl class="catalogue-rate-grid">
                    <div>
                        <dt>Material</dt>
                        <dd>{{ $rate ? '₹'.$rate->materialPrice() : '—' }}</dd>
                    </div>
                    <div>
                        <dt>Labour</dt>
                        <dd>{{ $rate ? '₹'.$rate->labourPrice() : '—' }}</dd>
                    </div>
                    <div class="catalogue-rate-total">
                        <dt>Base rate</dt>
                        <dd>{{ $rate ? '₹'.$rate->compositePrice() : '—' }}</dd>
                    </div>
                </dl>

                <footer class="catalogue-card-footer">
                    <span class="catalogue-unit-pill">Per {{ $item->unit?->code ?? 'unit' }}</span>
                    <div class="row catalogue-card-actions">
                        <x-button
                            type="button"
                            data-dialog-open="catalogue-item-details"
                            :data-drawer-url="route('workspace.catalogue.items.detail', \App\Support\FriendlyUrl::id($item->public_id, $item->code, $item->name))"
                            :data-drawer-title="$item->name"
                        ><x-icon name="eye" />View details</x-button>
                        @if($canEdit && $scope?->status === 'active' && $rate && $item->status === 'active' && $rooms->isNotEmpty())
                            @if($room)
                                @include('workspace.boq.catalogue-add', ['rate' => $rate])
                            @else
                                <x-button primary type="button" data-dialog-open="catalogue-add-{{ $item->public_id }}"><x-icon name="add" />Add</x-button>
                            @endif
                        @endif
                    </div>
                </footer>
            </article>
        @empty
            <div class="card sales-empty">
                <x-empty-state title="No catalogue items match">Adjust your search filters or create a custom rate item.</x-empty-state>
            </div>
        @endforelse
    </div>

    <footer class="table-footer">{{ $items->links() }}</footer>

    @foreach($items as $item)
        @php($v = $item->currentVersion)
        @if($canEdit && $scope?->status === 'active' && $v && $item->status === 'active' && ! $room && $rooms->isNotEmpty())
            <x-drawer :id="'catalogue-add-'.$item->public_id" title="Add catalogue item" :description="$item->name" class="sales-form-drawer">
                @include('workspace.boq.catalogue-add', ['rate' => $v])
                <x-slot:footer>
                    <x-button type="button" data-dialog-close>Cancel</x-button>
                    <x-button primary :form="'rate-add-'.$item->public_id">Add to BOQ</x-button>
                </x-slot:footer>
            </x-drawer>
        @endif
    @endforeach

    <x-drawer id="catalogue-item-details" title="Catalogue item" class="sales-form-drawer">
        <div class="stack" data-drawer-fragment></div>
    </x-drawer>

    <x-drawer id="catalogue-units" title="Configured units" description="Standard measurement units used across your Rate Catalogue and BOQ items." class="sales-form-drawer" :initial-open="$unitRefused">
        <div class="stack">
            @if($canEdit)
                <form class="catalogue-unit-form stack" method="post" action="{{ route('workspace.catalogue.units.store') }}" data-submit-once>
                    @csrf
                    <input type="hidden" name="unit_form" value="1">
                    <div class="catalogue-unit-form-head">
                        <strong>Add measurement unit</strong>
                    </div>
                    <div class="form-grid">
                        <x-input id="new-unit-code" name="code" label="Unit code" maxlength="20" :fresh="! $unitRefused" required placeholder="e.g. sqft, rft, nos" />
                        <x-input id="new-unit-name" name="name" label="Unit name" maxlength="60" :fresh="! $unitRefused" required placeholder="e.g. Square feet" />
                        <label class="field">Measurement type
                            <select name="measurement_type" required>
                                @foreach($measurementTypes as $mType)
                                    <option value="{{ $mType }}">{{ ucfirst($mType) }}</option>
                                @endforeach
                            </select>
                            @if($unitRefused) @error('measurement_type')<p class="field-error">{{ $message }}</p>@enderror @endif
                        </label>
                    </div>
                    <div class="row catalogue-unit-form-actions">
                        <x-button :primary="true" type="submit"><x-icon name="add" />Add unit</x-button>
                    </div>
                </form>

                @if($allUnits->count() < 5)
                    <form method="post" action="{{ route('workspace.catalogue.units.seed') }}" data-submit-once>
                        @csrf
                        <x-button type="submit">Load standard units (sqft, sqm, rft, nos, set)</x-button>
                    </form>
                @endif
            @endif

            <div class="table-scroll catalogue-units-table" tabindex="0" role="region" aria-label="Configured units">
                <table>
                    <thead>
                        <tr>
                            <th>Code</th>
                            <th>Name</th>
                            <th>Type</th>
                            <th>Status</th>
                            @if($canEdit)<th>Action</th>@endif
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($allUnits as $unit)
                            <tr>
                                <td><span class="catalogue-code-chip">{{ $unit->code }}</span></td>
                                <td><strong>{{ $unit->name }}</strong></td>
                                <td>{{ ucfirst($unit->measurement_type) }}</td>
                                <td><x-badge :tone="$unit->status === 'active' ? 'success' : 'neutral'">{{ ucfirst($unit->status) }}</x-badge></td>
                                @if($canEdit)
                                    <td>
                                        <form method="post" action="{{ route('workspace.catalogue.units.update', $unit->public_id) }}" data-submit-once>
                                            @csrf @method('PATCH')
                                            <input type="hidden" name="revision" value="{{ $unit->revision }}">
                                            <input type="hidden" name="code" value="{{ $unit->code }}">
                                            <input type="hidden" name="name" value="{{ $unit->name }}">
                                            <input type="hidden" name="measurement_type" value="{{ $unit->measurement_type }}">
                                            <input type="hidden" name="status" value="{{ $unit->status === 'active' ? 'archived' : 'active' }}">
                                            <x-button type="submit">{{ $unit->status === 'active' ? 'Archive' : 'Restore' }}</x-button>
                                        </form>
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="{{ $canEdit ? 5 : 4 }}" class="muted">No units configured yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </x-drawer>

    @if($canEdit)
        <x-drawer id="new-catalogue-item" title="Create rate catalogue item" class="sales-form-drawer" :initial-open="$openCreate || (! $unitRefused && $errors->hasAny(['code', 'name', 'category', 'unit', 'material_rate', 'labour_rate']))">
            <form id="catalogue-create-form" class="stack" method="post" action="{{ route('workspace.catalogue.items.store') }}" data-catalogue-item-form data-submit-once>
                @csrf
                <x-ai-autofill
                    context="catalogue_item"
                    placeholder="e.g. 18mm BWP marine ply base cabinets with soft-close hinges, ₹1250 material + ₹250 labour/sqft…"
                />
                <div class="form-grid">
                    <x-input name="name" label="Item name" maxlength="140" :fresh="$unitRefused" required placeholder="e.g. 18mm BWP Plywood Wardrobe" />
                    <x-input name="code" label="Item code" maxlength="40" :fresh="$unitRefused" required placeholder="e.g. WRD-003" />
                    <label class="field">Category
                        <select name="category" data-catalogue-category-select required>
                            <option value="">Select category</option>
                            @foreach($categories->where('status', 'active') as $cat)
                                <option value="{{ $cat->public_id }}">{{ $cat->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="field">Subcategory (optional)
                        <select name="subcategory" data-catalogue-subcategory-select>
                            <option value="">None</option>
                            @foreach($subcategories->where('status', 'active') as $sub)
                                <option value="{{ $sub->public_id }}" data-parent-category="{{ $sub->category?->public_id }}">{{ $sub->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <x-input name="material_rate" label="Material rate (₹)" value="{{ old('material_rate', '0.00') }}" required placeholder="1450.00" />
                    <x-input name="labour_rate" label="Labour rate (₹)" value="{{ old('labour_rate', '0.00') }}" required placeholder="450.00" />
                    <label class="field">Unit
                        <select name="unit" required>
                            <option value="">Select unit</option>
                            @foreach($allUnits->where('status', 'active') as $u)
                                <option value="{{ $u->public_id }}">{{ $u->code }} ({{ $u->name }})</option>
                            @endforeach
                        </select>
                    </label>
                    <x-input name="default_waste_pct" label="Default wastage (%)" type="number" step="0.01" min="0" max="50" value="{{ old('default_waste_pct', '5') }}" />
                </div>
                <label class="field">Specification (optional)<textarea id="catalogue-create-spec" name="specification" rows="2" maxlength="1000" placeholder="Materials, ply grade, finish & hardware included">{{ old('specification') }}</textarea></label>
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button primary form="catalogue-create-form">Create item</x-button>
            </x-slot:footer>
        </x-drawer>

        <x-drawer id="catalogue-import" title="Import Rate Catalogue (CSV)" description="Bulk-upload your studio rate sheet from Excel / Google Sheets (saved as .csv)." class="sales-form-drawer" :initial-open="$errors->has('csv_file')">
            <form id="catalogue-import-form" class="stack" method="post" enctype="multipart/form-data" action="{{ route('workspace.catalogue.import') }}" data-submit-once>
                @csrf
                @if($errors->has('csv_file'))
                    <div class="notice" role="alert">{{ $errors->first('csv_file') }}</div>
                @endif

                <div class="stack catalogue-unit-form">
                    <strong>1. Download sample template</strong>
                    <small class="muted">Columns: <code>code, name, category, subcategory, unit, material_rate, labour_rate, wastage_percent, specification</code></small>
                    <div class="row">
                        <a class="button" href="{{ route('workspace.catalogue.sample') }}" data-no-soft-nav><x-icon name="download" />Download sample CSV</a>
                    </div>
                </div>

                <div class="stack catalogue-unit-form">
                    <strong>2. Upload your CSV rate file</strong>
                    <small class="muted">Missing categories, subcategories, and units are created automatically. Matching item codes save a new immutable rate version (up to 500 items per file).</small>
                    <small class="muted" data-catalogue-import-rates>Leave a rate blank to keep an item's current rate. A new item needs both rates (type 0 if there is none).</small>
                    <label class="field" for="catalogue-csv-file">Select CSV file *
                        <input id="catalogue-csv-file" type="file" name="csv_file" accept=".csv,text/csv" required>
                    </label>
                </div>
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button primary form="catalogue-import-form"><x-icon name="cloud" />Upload &amp; Import</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
@endcomponent
