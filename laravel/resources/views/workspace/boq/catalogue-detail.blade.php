<div class="stack catalogue-detail-body">
    <section class="catalogue-detail-hero" aria-label="Current item rate">
        <div class="catalogue-detail-meta">
            <span class="catalogue-code-chip">{{ $item->code }}</span>
            <span class="catalogue-category-tag">{{ $item->category?->name ?? 'Uncategorized' }}</span>
            @if($item->subcategory)
                <span class="catalogue-subcategory-tag">{{ $item->subcategory->name }}</span>
            @endif
            <x-badge :tone="$item->status === 'active' ? 'success' : 'neutral'">{{ ucfirst($item->status) }}</x-badge>
        </div>

        @if($v !== null)
            <dl class="catalogue-detail-rates">
                <div>
                    <dt>Material</dt>
                    <dd>₹{{ $v->materialPrice() }}</dd>
                </div>
                <div>
                    <dt>Labour</dt>
                    <dd>₹{{ $v->labourPrice() }}</dd>
                </div>
                <div class="catalogue-rate-total">
                    <dt>Base rate / {{ $item->unit?->code ?? 'unit' }}</dt>
                    <dd>₹{{ $v->compositePrice() }}</dd>
                </div>
            </dl>
        @endif
    </section>

    @if($canEdit && $v !== null)
        <form id="catalogue-item-edit-form" method="post" action="{{ route('workspace.catalogue.items.update', $item->public_id) }}" class="stack" data-catalogue-item-form data-submit-once>
            @csrf @method('PATCH')
            <input type="hidden" name="revision" value="{{ $item->revision }}">
            <input type="hidden" name="status" value="{{ $item->status }}">
            <div class="form-grid">
                <x-input name="name" label="Item name" :value="$item->name" maxlength="140" required />
                <x-input name="code" label="Item code" :value="$item->code" maxlength="40" required />
                <label class="field">Category
                    <select name="category" data-catalogue-category-select required>
                        @foreach($categories as $cat)
                            <option value="{{ $cat->public_id }}" @selected($item->category?->public_id === $cat->public_id)>{{ $cat->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="field">Subcategory (optional)
                    <select name="subcategory" data-catalogue-subcategory-select>
                        <option value="">None</option>
                        @foreach($subcategories as $sub)
                            <option value="{{ $sub->public_id }}" data-parent-category="{{ $sub->category?->public_id }}" @selected($item->subcategory?->public_id === $sub->public_id)>{{ $sub->name }}</option>
                        @endforeach
                    </select>
                </label>
                <x-input name="material_rate" label="Material rate (₹)" :value="str_replace(',', '', $v->materialPrice())" required />
                <x-input name="labour_rate" label="Labour rate (₹)" :value="str_replace(',', '', $v->labourPrice())" required />
                <label class="field">Unit
                    <select name="unit" required>
                        @foreach($allUnits as $u)
                            <option value="{{ $u->public_id }}" @selected($item->unit?->public_id === $u->public_id)>{{ $u->code }} ({{ $u->name }})</option>
                        @endforeach
                    </select>
                </label>
                <x-input name="default_waste_pct" label="Default wastage (%)" type="number" step="0.01" min="0" max="50" :value="$v->default_waste_bps / 100" />
            </div>
            <label class="field">Specification<textarea name="specification" rows="2" maxlength="1000" placeholder="Materials, ply grade, finish & hardware">{{ $item->specification }}</textarea></label>
        </form>

        <div class="catalogue-detail-actions">
            <form method="post" action="{{ route('workspace.catalogue.items.update', $item->public_id) }}" data-submit-once>
                @csrf @method('PATCH')
                <input type="hidden" name="revision" value="{{ $item->revision }}">
                <input type="hidden" name="code" value="{{ $item->code }}">
                <input type="hidden" name="name" value="{{ $item->name }}">
                <input type="hidden" name="specification" value="{{ $item->specification }}">
                <input type="hidden" name="category" value="{{ $item->category?->public_id }}">
                <input type="hidden" name="subcategory" value="{{ $item->subcategory?->public_id }}">
                <input type="hidden" name="unit" value="{{ $item->unit?->public_id }}">
                <input type="hidden" name="material_rate" value="{{ str_replace(',', '', $v->materialPrice()) }}">
                <input type="hidden" name="labour_rate" value="{{ str_replace(',', '', $v->labourPrice()) }}">
                <input type="hidden" name="default_waste_pct" value="{{ $v->default_waste_bps / 100 }}">
                <input type="hidden" name="status" value="{{ $item->status === 'active' ? 'archived' : 'active' }}">
                <x-button type="submit">{{ $item->status === 'active' ? 'Archive item' : 'Restore item' }}</x-button>
            </form>
            <x-button primary type="submit" form="catalogue-item-edit-form">Save new rate version</x-button>
        </div>
    @elseif($item->specification)
        <div class="catalogue-readonly-spec">
            <strong>Specification</strong>
            <p class="muted">{{ $item->specification }}</p>
        </div>
    @endif

    @if($item->versions->count() > 1)
        <details class="catalogue-version-details">
            <summary>Previous rate versions ({{ $item->versions->count() }})</summary>
            <ul class="catalogue-version-list">
                @foreach($item->versions as $version)
                    <li>
                        <span><strong>V{{ $version->version }}</strong></span>
                        <span>Material ₹{{ $version->materialPrice() }} · Labour ₹{{ $version->labourPrice() }}</span>
                    </li>
                @endforeach
            </ul>
        </details>
    @endif
</div>
