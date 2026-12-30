@php
    $hasActiveFilter = ($filters['search'] ?? '') !== '' || ($filters['category'] ?? '') !== '' || ($filters['status'] ?? '') !== '';
    $selectedCategoryFilter = ($filters['category'] ?? '') !== ''
        ? $allCategories->firstWhere('public_id', $filters['category'])
        : null;
@endphp
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Categories & subcategories', 'description' => 'Organize work categories, trades, and dependent subcategories for BOQ estimating.'])
    @slot('pageActions')
        @if($canEdit)
            @if(($totalCategories ?? $allCategories->count()) < 3)
                <form method="post" action="{{ route('workspace.taxonomy.defaults') }}" data-submit-once>
                    @csrf
                    <x-button type="submit"><x-icon name="layers" />Load standard categories</x-button>
                </form>
            @endif
            <x-button type="button" data-dialog-open="new-subcategory"><x-icon name="add" />Add subcategory</x-button>
            <x-button primary type="button" data-dialog-open="new-category"><x-icon name="add" />Add category</x-button>
        @endif
    @endslot

    <x-kpi-cards :items="[
        ['label' => 'Work categories', 'value' => $activeCategories ?? $allCategories->where('status', 'active')->count(), 'note' => ($totalCategories ?? $allCategories->count()).' total studio categories', 'icon' => 'folder'],
        ['label' => 'Subcategories', 'value' => $totalSubcategories ?? $subcategories->total(), 'note' => 'Dependent trade & room packages', 'icon' => 'layers'],
        ['label' => 'Rate catalogue items', 'value' => $classifiedItemsCount ?? 0, 'note' => 'Items classified across categories', 'icon' => 'book'],
        ['label' => 'Archived', 'value' => max(0, $totalCategories - $activeCategories), 'note' => 'Categories kept out of new BOQs', 'icon' => 'archive'],
    ]" />

    <section class="card taxonomy-toolbar" aria-label="Filter classification">
        <form class="taxonomy-filter-bar" method="get" action="{{ route('workspace.taxonomy.index') }}">
            <div class="field taxonomy-search-field">
                <x-icon name="search" />
                <input type="search" class="taxonomy-search-input" name="search" value="{{ $filters['search'] ?? '' }}" placeholder="Search category, trade, or subcategory…" aria-label="Search taxonomy">
            </div>
            <div class="field taxonomy-select-field">
                <select name="category" aria-label="Filter by category">
                    <option value="">All categories</option>
                    @foreach($allCategories as $cat)
                        <option value="{{ $cat->public_id }}" @selected(($filters['category'] ?? '') === $cat->public_id)>{{ $cat->name }}</option>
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
                    <a class="button" href="{{ route('workspace.taxonomy.index') }}">Reset</a>
                @endif
            </div>
        </form>
        @if($selectedCategoryFilter)
            <div class="taxonomy-active-pill">
                <span>Filtered by category: <strong>{{ $selectedCategoryFilter->name }}</strong></span>
                <a href="{{ route('workspace.taxonomy.index', array_filter(['search' => $filters['search'] ?? null, 'status' => $filters['status'] ?? null])) }}">Show all</a>
            </div>
        @endif
    </section>

    <x-card title="Categories" description="Primary interior work divisions and trade classifications." class="client-directory taxonomy-directory">
        @if($canEdit)
            <x-slot:actions>
                <x-button type="button" data-dialog-open="new-category"><x-icon name="add" />New category</x-button>
            </x-slot:actions>
        @endif
        <div class="table-scroll" tabindex="0" role="region" aria-label="Categories directory">
            <table>
                <thead>
                    <tr>
                        <th>Category</th>
                        <th>Trade</th>
                        <th>Subcategories</th>
                        <th>Catalogue items</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($categories as $category)
                        <tr>
                            <th scope="row">
                                <div class="taxonomy-name-cell">
                                    <span class="taxonomy-icon-badge" aria-hidden="true"><x-icon name="folder" /></span>
                                    <div>
                                        <strong>{{ $category->name }}</strong>
                                        @if($category->description)
                                            <small class="muted">{{ $category->description }}</small>
                                        @endif
                                    </div>
                                </div>
                            </th>
                            <td>
                                @if($category->trade)
                                    <span class="taxonomy-trade-pill">{{ $category->trade }}</span>
                                @else
                                    <span class="muted">General</span>
                                @endif
                            </td>
                            <td>
                                <div class="taxonomy-sub-cell">
                                    <a class="taxonomy-count-chip" href="{{ route('workspace.taxonomy.index', ['category' => $category->public_id]) }}#subcategories-card" title="Filter subcategories by {{ $category->name }}">
                                        <strong>{{ $category->subcategories_count }}</strong> {{ \Illuminate\Support\Str::plural('subcategory', (int) $category->subcategories_count) }}
                                    </a>
                                    @if($canEdit && $category->status === 'active')
                                        <button type="button" class="taxonomy-inline-add" data-dialog-open="new-subcategory" data-preset-category="{{ $category->public_id }}" title="Add subcategory under {{ $category->name }}">+ Add</button>
                                    @endif
                                </div>
                            </td>
                            <td>
                                <a class="taxonomy-count-link" href="{{ route('workspace.catalogue.index', ['category' => $category->public_id]) }}">
                                    <strong>{{ $category->items_count }}</strong> {{ \Illuminate\Support\Str::plural('item', (int) $category->items_count) }}
                                </a>
                            </td>
                            <td>
                                <x-badge :tone="$category->status === 'active' ? 'success' : 'neutral'">{{ ucfirst($category->status) }}</x-badge>
                            </td>
                            <td>
                                @if($canEdit)
                                    <div class="row taxonomy-actions">
                                        <x-button
                                            type="button"
                                            data-dialog-open="shared-edit-category"
                                            :data-edit-action="route('workspace.taxonomy.categories.update', $category->public_id)"
                                            :data-edit-name="$category->name"
                                            :data-edit-trade="$category->trade ?? ''"
                                            :data-edit-description="$category->description ?? ''"
                                            :data-edit-status="$category->status"
                                            :data-edit-revision="$category->revision"
                                        ><x-icon name="edit" />Edit</x-button>

                                        <form method="post" action="{{ route('workspace.taxonomy.categories.update', $category->public_id) }}" data-submit-once>
                                            @csrf @method('PATCH')
                                            <input type="hidden" name="revision" value="{{ $category->revision }}">
                                            <input type="hidden" name="name" value="{{ $category->name }}">
                                            <input type="hidden" name="trade" value="{{ $category->trade }}">
                                            <input type="hidden" name="description" value="{{ $category->description }}">
                                            <input type="hidden" name="status" value="{{ $category->status === 'active' ? 'archived' : 'active' }}">
                                            <x-button type="submit">{{ $category->status === 'active' ? 'Archive' : 'Restore' }}</x-button>
                                        </form>

                                        <button
                                            type="button"
                                            class="button button-danger-outline"
                                            data-dialog-open="delete-taxonomy-confirm"
                                            data-delete-kind="category"
                                            data-delete-id="{{ $category->public_id }}"
                                            data-delete-name="{{ $category->name }}"
                                            data-delete-action="{{ route('workspace.taxonomy.categories.destroy', $category->public_id) }}"
                                            data-delete-subcategories="{{ (int) $category->subcategories_count }}"
                                            data-delete-items="{{ (int) $category->items_count }}"
                                        ><x-icon name="trash" />Delete</button>
                                    </div>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6">
                                <x-empty-state title="No categories found">Add your studio's work categories or load standard interior categories to begin estimating.</x-empty-state>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <footer class="table-footer">{{ $categories->links() }}</footer>
    </x-card>

    <x-card id="subcategories-card" title="Subcategories" description="Granular work packages grouped under each parent category." class="client-directory taxonomy-directory">
        @if($canEdit)
            <x-slot:actions>
                <x-button type="button" data-dialog-open="new-subcategory" :data-preset-category="$selectedCategoryFilter?->public_id"><x-icon name="add" />New subcategory</x-button>
            </x-slot:actions>
        @endif
        <div class="table-scroll" tabindex="0" role="region" aria-label="Subcategories directory">
            <table>
                <thead>
                    <tr>
                        <th>Subcategory</th>
                        <th>Parent category</th>
                        <th>Catalogue items</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($subcategories as $subcategory)
                        <tr>
                            <th scope="row">
                                <div class="taxonomy-name-cell">
                                    <span class="taxonomy-icon-badge taxonomy-icon-badge-sub" aria-hidden="true"><x-icon name="layers" /></span>
                                    <div>
                                        <strong>{{ $subcategory->name }}</strong>
                                        @if($subcategory->description)
                                            <small class="muted">{{ $subcategory->description }}</small>
                                        @endif
                                    </div>
                                </div>
                            </th>
                            <td>
                                @if($subcategory->category)
                                    <span class="taxonomy-parent-pill"><x-icon name="folder" />{{ $subcategory->category->name }}</span>
                                @else
                                    <span class="muted">—</span>
                                @endif
                            </td>
                            <td>
                                <a class="taxonomy-count-link" href="{{ route('workspace.catalogue.index', array_filter(['category' => $subcategory->category?->public_id, 'subcategory' => $subcategory->public_id])) }}">
                                    <strong>{{ $subcategory->items_count }}</strong> {{ \Illuminate\Support\Str::plural('item', (int) $subcategory->items_count) }}
                                </a>
                            </td>
                            <td>
                                <x-badge :tone="$subcategory->status === 'active' ? 'success' : 'neutral'">{{ ucfirst($subcategory->status) }}</x-badge>
                            </td>
                            <td>
                                @if($canEdit)
                                    <div class="row taxonomy-actions">
                                        <x-button
                                            type="button"
                                            data-dialog-open="shared-edit-subcategory"
                                            :data-edit-action="route('workspace.taxonomy.subcategories.update', $subcategory->public_id)"
                                            :data-edit-category="$subcategory->category?->public_id ?? ''"
                                            :data-edit-name="$subcategory->name"
                                            :data-edit-description="$subcategory->description ?? ''"
                                            :data-edit-status="$subcategory->status"
                                            :data-edit-revision="$subcategory->revision"
                                        ><x-icon name="edit" />Edit</x-button>

                                        <form method="post" action="{{ route('workspace.taxonomy.subcategories.update', $subcategory->public_id) }}" data-submit-once>
                                            @csrf @method('PATCH')
                                            <input type="hidden" name="revision" value="{{ $subcategory->revision }}">
                                            <input type="hidden" name="category" value="{{ $subcategory->category?->public_id }}">
                                            <input type="hidden" name="name" value="{{ $subcategory->name }}">
                                            <input type="hidden" name="description" value="{{ $subcategory->description }}">
                                            <input type="hidden" name="status" value="{{ $subcategory->status === 'active' ? 'archived' : 'active' }}">
                                            <x-button type="submit">{{ $subcategory->status === 'active' ? 'Archive' : 'Restore' }}</x-button>
                                        </form>

                                        <button
                                            type="button"
                                            class="button button-danger-outline"
                                            data-dialog-open="delete-taxonomy-confirm"
                                            data-delete-kind="subcategory"
                                            data-delete-id="{{ $subcategory->public_id }}"
                                            data-delete-name="{{ $subcategory->name }}"
                                            data-delete-parent="{{ $subcategory->category?->name ?? '' }}"
                                            data-delete-action="{{ route('workspace.taxonomy.subcategories.destroy', $subcategory->public_id) }}"
                                            data-delete-items="{{ (int) $subcategory->items_count }}"
                                        ><x-icon name="trash" />Delete</button>
                                    </div>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5">
                                <x-empty-state title="No subcategories found">Group your work items into subcategories (e.g. Base Cabinets, Wardrobes, Gypsum Ceiling).</x-empty-state>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <footer class="table-footer">{{ $subcategories->links() }}</footer>
    </x-card>

    @if($canEdit)
        <x-drawer id="new-category" title="New category" :initial-open="$errors->any()">
            <form class="stack" method="post" action="{{ route('workspace.taxonomy.categories.store') }}" data-submit-once>
                @csrf
                <x-input id="new-category-name" name="name" label="Category name" maxlength="100" required placeholder="e.g. Modular Kitchen & Utility" />
                <x-input name="trade" label="Trade (optional)" maxlength="80" placeholder="e.g. Modular Woodwork" />
                <label class="field">Description (optional)<textarea name="description" rows="2" maxlength="320" placeholder="Scope covered under this work category">{{ old('description') }}</textarea></label>
                <x-button :primary="true">Create category</x-button>
            </form>
        </x-drawer>

        <x-drawer id="new-subcategory" title="New subcategory">
            <form class="stack" method="post" action="{{ route('workspace.taxonomy.subcategories.store') }}" data-submit-once>
                @csrf
                <label class="field">Parent category
                    <select id="new-subcategory-parent" name="category" required>
                        <option value="">Select category</option>
                        @foreach($allCategories->where('status', 'active') as $cat)
                            <option value="{{ $cat->public_id }}">{{ $cat->name }}</option>
                        @endforeach
                    </select>
                </label>
                <x-input id="new-subcategory-name" name="name" label="Subcategory name" maxlength="100" required placeholder="e.g. Hinged & Sliding Wardrobes" />
                <label class="field">Description (optional)<textarea name="description" rows="2" maxlength="320" placeholder="Items and specifications grouped here"></textarea></label>
                <x-button :primary="true">Create subcategory</x-button>
            </form>
        </x-drawer>

        <x-drawer id="shared-edit-category" title="Edit category">
            <form id="shared-edit-category-form" class="stack" method="post" action="{{ route('workspace.taxonomy.index') }}" data-submit-once>
                @csrf @method('PATCH')
                <input id="shared-edit-category-revision" type="hidden" name="revision" value="1">
                <x-input id="shared-edit-category-name" name="name" label="Category name" maxlength="100" required />
                <x-input id="shared-edit-category-trade" name="trade" label="Trade (optional)" maxlength="80" />
                <label class="field">Description (optional)<textarea id="shared-edit-category-description" name="description" rows="2" maxlength="320"></textarea></label>
                <label class="field">Status
                    <select id="shared-edit-category-status" name="status">
                        <option value="active">Active</option>
                        <option value="archived">Archived</option>
                    </select>
                </label>
                <x-button primary>Save category</x-button>
            </form>
        </x-drawer>

        <x-drawer id="shared-edit-subcategory" title="Edit subcategory">
            <form id="shared-edit-subcategory-form" class="stack" method="post" action="{{ route('workspace.taxonomy.index') }}" data-submit-once>
                @csrf @method('PATCH')
                <input id="shared-edit-subcategory-revision" type="hidden" name="revision" value="1">
                <label class="field">Parent category
                    <select id="shared-edit-subcategory-parent" name="category" required>
                        @foreach($allCategories as $cat)
                            <option value="{{ $cat->public_id }}">{{ $cat->name }}</option>
                        @endforeach
                    </select>
                </label>
                <x-input id="shared-edit-subcategory-name" name="name" label="Subcategory name" maxlength="100" required />
                <label class="field">Description (optional)<textarea id="shared-edit-subcategory-description" name="description" rows="2" maxlength="320"></textarea></label>
                <label class="field">Status
                    <select id="shared-edit-subcategory-status" name="status">
                        <option value="active">Active</option>
                        <option value="archived">Archived</option>
                    </select>
                </label>
                <x-button primary>Save subcategory</x-button>
            </form>
        </x-drawer>

        <dialog id="delete-taxonomy-confirm" class="confirm-dialog taxonomy-confirm-dialog" aria-labelledby="delete-taxonomy-title" closedby="any">
            <form id="delete-taxonomy-form" method="post" action="{{ route('workspace.taxonomy.index') }}" data-submit-once>
                @csrf @method('DELETE')
                <div class="drawer-heading">
                    <h2 id="delete-taxonomy-title" data-delete-taxonomy-heading>Delete category?</h2>
                    <x-button type="button" class="button-icon" data-dialog-close aria-label="Close"><x-icon name="close" /></x-button>
                </div>
                <div class="drawer-body stack">
                    <div class="taxonomy-delete-warning">
                        <x-icon name="warning" />
                        <div>
                            <strong data-delete-taxonomy-name>Selected item</strong>
                            <p data-delete-taxonomy-summary>This record will be permanently deleted.</p>
                        </div>
                    </div>
                    <label class="field" data-delete-reassign-wrap hidden>
                        <span>Move existing catalogue items to</span>
                        <select id="delete-taxonomy-reassign" name="reassign_category" disabled>
                            <option value="">Choose destination category…</option>
                            @foreach($allCategories as $cat)
                                <option value="{{ $cat->public_id }}">{{ $cat->name }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
                <div class="drawer-footer">
                    <x-button type="button" data-dialog-close>Cancel</x-button>
                    <button type="submit" class="button button-danger" data-delete-taxonomy-submit><x-icon name="trash" />Delete permanently</button>
                </div>
            </form>
        </dialog>
    @endif
@endcomponent
