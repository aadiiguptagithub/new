@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => $document->name, 'breadcrumbTitle' => 'BOQ Template Editor', 'description' => 'Define reusable rooms and default items. Applying this template copies rooms & items into a client BOQ.'])
    @slot('pageActions')
        <a class="button" href="{{ route('workspace.boq-templates.index') }}"><x-icon name="back" />All templates</a>
        @if($canEdit && $document->status === 'active')
            @if($document->kind === 'template' && $document->publication_status === 'published')
                <x-button type="button" data-dialog-open="apply-template"><x-icon name="layers" />Apply to Lead BOQ</x-button>
            @endif
            <x-button form="template-details" name="publication_status" value="draft">Save Draft</x-button>
            <x-button primary form="template-details" name="publication_status" value="published"><x-icon name="check" />Publish Template</x-button>
        @endif
    @endslot

    <div class="boq-template-ui">
        {{-- A refused save says why: the toast alone only says that something was refused. --}}
        @if($errors->any())<div class="notice" role="alert" data-boq-template-errors><ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif
        <section class="card template-details">
            <div class="template-details-head">
                <h2>Template details</h2>
                <div class="row">
                    <span class="template-tag">{{ ucfirst($document->type) }} template</span>
                    <x-badge :tone="$document->publication_status === 'published' ? 'success' : 'neutral'">{{ ucfirst($document->publication_status) }}</x-badge>
                </div>
            </div>
            <form id="template-details" method="post" action="{{ route('workspace.boq-templates.mutate', [$document->public_id, 'update']) }}" class="template-metadata">
                @include('workspace.boq.template-controls')
                <input type="hidden" name="status" value="{{ $document->status }}">
                @if($canEdit && $document->status === 'active')
                    <x-ai-autofill
                        context="boq_template"
                        placeholder="e.g. False Ceiling & Cove Lighting Package for 2BHK/3BHK homes covering gypsum, cove & LED spotlights…"
                    />
                @endif
                <x-input id="template-name" name="name" label="Template name *" :value="old('name', $document->name)" required maxlength="140" :disabled="!$canEdit" />
                <x-input id="template-property" name="property_type" label="Property / service type" :value="old('property_type', $document->property_type)" maxlength="100" :disabled="!$canEdit" placeholder="e.g. 2BHK / 3BHK Apartment" />
                <label class="field template-description">Description<textarea name="description" rows="2" maxlength="2000" @disabled(!$canEdit)>{{ old('description', $document->description) }}</textarea></label>
            </form>
        </section>

        <div class="template-workspace">
            <section class="card template-rooms">
                <div class="template-panel-head">
                    <h2>Template Rooms</h2>
                    <span class="template-tag">{{ $rooms->count() }} {{ $document->type === 'work' ? 'scopes' : 'rooms' }}</span>
                </div>
                @php
                    $friendlyDoc = \App\Support\FriendlyUrl::ref($document->url_reference ?? null, $document->public_id, $document->name);
                @endphp
                <div class="template-room-list">
                    @foreach($rooms as $scopeRoom)
                        @php
                            $roomIds = $groups->where('parent_id', $scopeRoom->id)->pluck('id')->push($scopeRoom->id);
                            $roomItemTotal = $lines->whereIn('group_id', $roomIds)->count();
                        @endphp
                        <div @class(['template-room', 'is-active' => $room?->id === $scopeRoom->id])>
                            <a href="{{ route('workspace.boq-templates.show', [$friendlyDoc, 'room' => $scopeRoom->public_id]) }}">
                                <x-icon name="home" />
                                <span>{{ $scopeRoom->name }}</span>
                            </a>
                            <span class="template-room-count">{{ $roomItemTotal }}</span>
                            @if($canEdit && $document->status === 'active')
                                <x-button type="button" class="button-icon" data-dialog-open="group-{{ $scopeRoom->public_id }}" title="Edit room" aria-label="Edit {{ $scopeRoom->name }}"><x-icon name="edit" /></x-button>
                            @endif
                        </div>
                    @endforeach
                </div>
                @if($canEdit && $document->status === 'active' && ($document->type === 'project' || $rooms->isEmpty()))
                    <x-button type="button" data-dialog-open="new-group"><x-icon name="add" />Add room / scope</x-button>
                @else
                    <p class="muted template-single-hint">Single-scope template. Click the edit icon above to rename it.</p>
                @endif
            </section>

            <section class="card template-scope">
                <div class="template-scope-inner">
                <div class="template-scope-heading">
                    <div>
                        <h2>{{ $room?->name ?? 'Template scope' }}</h2>
                        <p class="muted">Add standard Rate Catalogue items and default quantities for this space.</p>
                    </div>
                    <div class="row">
                        <span class="template-tag">{{ $roomLines->count() }} {{ \Illuminate\Support\Str::plural('item', $roomLines->count()) }}</span>
                        @if($room && $canEdit && $document->status === 'active')
                            <x-button type="button" data-dialog-open="new-group"><x-icon name="add" />Add work group</x-button>
                            @if($workTemplates->isNotEmpty())
                                <x-button type="button" data-dialog-open="add-work-template"><x-icon name="copy" />Insert Work Template</x-button>
                            @endif
                        @endif
                    </div>
                </div>

                @if($room)
                    @php
                        $subGroups = $roomGroups->where('id', '!=', $room->id);
                    @endphp
                    @if($subGroups->isNotEmpty())
                        <div class="template-work-groups">
                            <small class="muted">Work groups inside {{ $room->name }}:</small>
                            <div class="template-group-chips">
                                @foreach($subGroups as $workGroup)
                                    <span class="template-group-chip">
                                        <span>{{ $workGroup->name }}</span>
                                        @if($canEdit && $document->status === 'active')
                                            <button type="button" class="template-chip-edit" data-dialog-open="group-{{ $workGroup->public_id }}" title="Edit work group" aria-label="Edit {{ $workGroup->name }}"><x-icon name="edit" /></button>
                                        @endif
                                    </span>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    @if($canEdit && $document->status === 'active')
                        <form class="template-catalogue" method="post" action="{{ route('workspace.boq-templates.mutate', [$document->public_id, 'line']) }}" data-submit-once>
                            @include('workspace.boq.template-controls')
                            <input type="hidden" name="group" value="{{ $room->public_id }}">
                            <x-ai-autofill
                                context="boq_template_line"
                                placeholder="e.g. Plain gypsum false ceiling 180 sqft (picks matching Rate Catalogue item & default qty)…"
                            />
                            <label class="field">Add item from Rate Catalogue
                                <select name="catalogue_version" required>
                                    <option value="">Choose a Rate Catalogue item…</option>
                                    @foreach($versions as $version)
                                        <option value="{{ $version->public_id }}">{{ $version->name }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="field template-catalogue-qty">Default Qty
                                <input type="text" name="quantity" value="1" inputmode="decimal" required>
                            </label>
                            <x-button primary type="submit"><x-icon name="add" />Add Item</x-button>
                        </form>
                    @endif
                @endif

                <div class="table-scroll" tabindex="0" role="region" aria-label="Template items">
                    <table class="template-table template-lines">
                        <thead>
                            <tr>
                                <th>Item &amp; work group</th>
                                <th>Unit</th>
                                <th>Default Qty</th>
                                <th>Material ₹</th>
                                <th>Labour ₹</th>
                                <th>Markup %</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($roomLines as $line)
                                @php
                                    $detail = json_decode($line->details ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                                @endphp
                                <tr>
                                    <th scope="row">
                                        <strong>{{ $detail['name'] ?? $line->name }}</strong>
                                        <small class="muted">{{ $groups->firstWhere('id', $line->group_id)?->name }}</small>
                                    </th>
                                    <td><span class="catalogue-code-chip">{{ $detail['unit']['code'] ?? $line->unit_code }}</span></td>
                                    <td><input aria-label="Quantity for {{ $line->name }}" form="inline-{{ $line->public_id }}" name="quantity" value="{{ rtrim(rtrim($line->quantity, '0'), '.') }}" inputmode="decimal" required @disabled(!$canEdit || $document->status !== 'active')></td>
                                    <td><input aria-label="Material rate for {{ $line->name }}" form="inline-{{ $line->public_id }}" name="material_rate" value="{{ number_format(($detail['material_rate_minor'] ?? $line->material_rate_minor) / 100, 2, '.', '') }}" inputmode="decimal" required @disabled(!$canEdit || $document->status !== 'active')></td>
                                    <td><input aria-label="Labour rate for {{ $line->name }}" form="inline-{{ $line->public_id }}" name="labour_rate" value="{{ number_format(($detail['labour_rate_minor'] ?? $line->labour_rate_minor) / 100, 2, '.', '') }}" inputmode="decimal" required @disabled(!$canEdit || $document->status !== 'active')></td>
                                    <td><input aria-label="Markup for {{ $line->name }}" form="inline-{{ $line->public_id }}" name="markup_percent" value="{{ $detail['markup_percent'] ?? '0' }}" inputmode="decimal" required @disabled(!$canEdit || $document->status !== 'active')></td>
                                    <td>
                                        @if($canEdit && $document->status === 'active')
                                            <div class="row template-line-actions">
                                                <form id="inline-{{ $line->public_id }}" method="post" action="{{ route('workspace.boq-templates.mutate', [$document->public_id, 'edit-line']) }}" data-submit-once>
                                                    @include('workspace.boq.template-controls')
                                                    <input type="hidden" name="line" value="{{ $line->public_id }}">
                                                    <x-button class="button-icon" aria-label="Save {{ $line->name }}" title="Save row"><x-icon name="check" /></x-button>
                                                </form>
                                                <x-button type="button" class="button-icon" data-dialog-open="line-{{ $line->public_id }}" aria-label="Edit {{ $line->name }}" title="Edit or remove item"><x-icon name="edit" /></x-button>
                                            </div>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7">
                                        <x-empty-state title="No items in this room yet">Pick items from your Rate Catalogue above to include them in this template room.</x-empty-state>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                </div>
            </section>
        </div>

        @if($canEdit && $document->status === 'active')
            @if($document->publication_status === 'published')
                <div class="template-bottom-actions">
                    <x-button type="button" data-dialog-open="clone-template"><x-icon name="copy" />Duplicate template</x-button>
                    <x-button primary type="button" data-dialog-open="apply-template"><x-icon name="layers" />Apply template to Lead BOQ</x-button>
                </div>
            @endif
            @if($room)
                <x-drawer class="sales-form-drawer" id="add-work-template" title="Insert Work Template" :description="'Append a reusable work package directly into '.$room->name.'.'">
                    <div class="stack">
                        @forelse($workTemplates as $workTemplate)
                            <form method="post" class="template-source-card stack" action="{{ route('workspace.boq-templates.mutate', [$workTemplate->public_id, 'apply']) }}" data-submit-once>
                                @csrf
                                <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                                <input type="hidden" name="revision" value="{{ $workTemplate->revision }}">
                                <input type="hidden" name="target" value="{{ $document->public_id }}">
                                <input type="hidden" name="target_revision" value="{{ $document->revision }}">
                                <input type="hidden" name="parent" value="{{ $room->public_id }}">
                                <strong>{{ $workTemplate->name }}</strong>
                                @if($workTemplate->description)<small class="muted">{{ $workTemplate->description }}</small>@endif
                                <div class="row"><x-button primary type="submit"><x-icon name="add" />Insert work package</x-button></div>
                            </form>
                        @empty
                            <p class="muted">No published work templates yet. Create and publish a Work Template in the library first.</p>
                        @endforelse
                    </div>
                    <x-slot:footer><x-button type="button" data-dialog-close>Close</x-button></x-slot:footer>
                </x-drawer>
            @endif
        @endif
    </div>
    @include('workspace.boq.template-drawers')
@endcomponent
