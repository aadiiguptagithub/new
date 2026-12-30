    @if($canEdit)
        <x-drawer class="sales-form-drawer" id="manage-template" title="Template details">
            <form id="template-meta" class="stack" method="post" action="{{ route('workspace.boq-templates.mutate', [$document->public_id, 'update']) }}" data-submit-once>
                @include('workspace.boq.template-controls')
                <x-input :id="'scope-'.\Illuminate\Support\Str::ulid()" name="name" label="Name" :value="$document->name" required maxlength="140" />
                <label class="field">Status
                    <select name="status">
                        <option value="active" @selected($document->status === 'active')>Active</option>
                        <option value="archived" @selected($document->status === 'archived')>Archived</option>
                    </select>
                </label>
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button primary form="template-meta">Save</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
    @if($canEdit && $document->status === 'active')
        <x-drawer class="sales-form-drawer" id="new-group" title="Add room or work group" description="Add a room to this template or group related work items inside a room.">
            <form id="group-create" method="post" class="stack" action="{{ route('workspace.boq-templates.mutate', [$document->public_id, 'group']) }}" data-submit-once>
                @include('workspace.boq.template-controls')
                <x-ai-autofill
                    context="boq_template_group"
                    placeholder="e.g. Cove & Profile Lighting work group inside Living Room, or Master Bedroom room…"
                />
                <x-input :id="'scope-'.\Illuminate\Support\Str::ulid()" name="name" label="Room / group name" required maxlength="140" placeholder="e.g. Kids Bedroom or Electrical Works" />
                <div class="form-grid">
                    <label class="field">Type
                        <select name="type">
                            <option value="room" @selected(!$room)>Room</option>
                            <option value="work" @selected($room)>Work group</option>
                        </select>
                    </label>
                    <label class="field">Parent room
                        <select name="parent">
                            <option value="">Top level (Room)</option>
                            @foreach($groups as $group)
                                <option value="{{ $group->public_id }}" @selected($room?->id === $group->id)>{{ str_repeat('— ', $group->depth) }}{{ $group->name }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button primary form="group-create">Add group</x-button>
            </x-slot:footer>
        </x-drawer>

        <x-drawer class="sales-form-drawer" id="new-line" title="Add catalogue item" description="Pick an item from your Rate Catalogue and set a default quantity.">
            <form id="line-create" method="post" class="stack" action="{{ route('workspace.boq-templates.mutate', [$document->public_id, 'line']) }}" data-submit-once>
                @include('workspace.boq.template-controls')
                <x-ai-autofill
                    context="boq_template_line"
                    placeholder="e.g. Gypsum false ceiling 160 sqft in Living Room…"
                />
                <label class="field">Target room / group
                    <select name="group" required>
                        @foreach($groups as $group)
                            <option value="{{ $group->public_id }}">{{ $group->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="field">Rate Catalogue item
                    <select name="catalogue_version" required>
                        @foreach($versions as $version)
                            <option value="{{ $version->public_id }}">{{ $version->name }}</option>
                        @endforeach
                    </select>
                </label>
                <x-input :id="'scope-'.\Illuminate\Support\Str::ulid()" name="quantity" label="Default quantity" value="1" inputmode="decimal" required />
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button primary form="line-create">Add item</x-button>
            </x-slot:footer>
        </x-drawer>

        <x-drawer class="sales-form-drawer" id="clone-template" title="Duplicate template" description="Create an independent reusable copy of this template or one of its rooms.">
            <form id="template-clone" method="post" class="stack" action="{{ route('workspace.boq-templates.mutate', [$document->public_id, 'clone']) }}" data-submit-once>
                @include('workspace.boq.template-controls')
                <x-input :id="'scope-'.\Illuminate\Support\Str::ulid()" name="name" label="New template name" :value="$document->name.' copy'" required maxlength="140" />
                <label class="field">What to copy
                    <select name="root">
                        <option value="">Entire template</option>
                        @foreach($groups as $group)
                            <option value="{{ $group->public_id }}" @selected($room?->id === $group->id)>{{ str_repeat('— ', $group->depth) }}{{ $group->name }} only</option>
                        @endforeach
                    </select>
                </label>
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button primary form="template-clone">Duplicate template</x-button>
            </x-slot:footer>
        </x-drawer>

        @if($document->kind === 'template')
            <x-drawer class="sales-form-drawer" id="apply-template" title="Apply template to a Lead BOQ" description="Select an active Lead BOQ to insert this template's rooms and items in one click." :initialOpen="request()->boolean('apply')">
                <div class="stack">
                    @forelse($targets as $target)
                        <form method="post" class="stack template-source-card" action="{{ route('workspace.boq-templates.mutate', [$document->public_id, 'apply']) }}" data-submit-once>
                            @include('workspace.boq.template-controls')
                            <input type="hidden" name="builder" value="1">
                            <input type="hidden" name="target" value="{{ $target->public_id }}">
                            <input type="hidden" name="target_revision" value="{{ $target->revision }}">
                            <div class="template-source-head">
                                <span class="taxonomy-icon-badge" aria-hidden="true"><x-icon name="layers" /></span>
                                <div>
                                    <strong>{{ $target->name }}</strong>
                                    <small class="muted">Active Lead BOQ · Revision {{ $target->revision }}</small>
                                </div>
                            </div>
                            <label class="field">Rooms / section to insert
                                <select name="root">
                                    <option value="">Entire template ({{ $rooms->count() }} {{ \Illuminate\Support\Str::plural('room', $rooms->count()) }})</option>
                                    @foreach($groups as $group)
                                        <option value="{{ $group->public_id }}" @selected($room?->id === $group->id)>{{ str_repeat('— ', $group->depth) }}{{ $group->name }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <div class="row">
                                <x-button primary type="submit"><x-icon name="check" />Apply to {{ $target->name }}</x-button>
                            </div>
                        </form>
                    @empty
                        <div class="template-empty-drawer">
                            <x-empty-state title="No active Lead BOQ open yet">Open BOQ Builder, select a client lead to start their BOQ, and then apply this template.</x-empty-state>
                            <div class="row template-empty-actions">
                                <a class="button button-primary" href="{{ route('workspace.boq.index') }}"><x-icon name="layers" />Select lead in BOQ Builder</a>
                            </div>
                        </div>
                    @endforelse
                </div>
                <x-slot:footer>
                    <x-button type="button" data-dialog-close>Close</x-button>
                </x-slot:footer>
            </x-drawer>
        @endif

        @foreach($groups as $group)
            <x-drawer class="sales-form-drawer" :id="'group-'.$group->public_id" :title="'Edit '.$group->name">
                <div class="stack">
                    <form method="post" class="stack" action="{{ route('workspace.boq-templates.mutate', [$document->public_id, 'move']) }}" data-submit-once>
                        @include('workspace.boq.template-controls')
                        <input type="hidden" name="group" value="{{ $group->public_id }}">
                        <x-input :id="'scope-'.\Illuminate\Support\Str::ulid()" name="name" label="Name" :value="$group->name" required maxlength="140" />
                        <label class="field">Parent room
                            <select name="parent">
                                <option value="">Top level (Room)</option>
                                @foreach($groups as $option)
                                    @if($option->id !== $group->id)
                                        <option value="{{ $option->public_id }}" @selected($option->id === $group->parent_id)>{{ $option->name }}</option>
                                    @endif
                                @endforeach
                            </select>
                        </label>
                        <div class="row">
                            <x-button primary type="submit">Save group</x-button>
                        </div>
                    </form>

                    <div class="catalogue-detail-actions">
                        <small class="muted">Only empty rooms or work groups can be removed.</small>
                        <form method="post" action="{{ route('workspace.boq-templates.mutate', [$document->public_id, 'remove-group']) }}" data-submit-once>
                            @include('workspace.boq.template-controls')
                            <input type="hidden" name="group" value="{{ $group->public_id }}">
                            <button type="submit" class="button button-danger-outline"><x-icon name="trash" />Remove empty group</button>
                        </form>
                    </div>
                </div>
            </x-drawer>
        @endforeach

        @foreach($lines as $line)
            @php
                $pricing = json_decode($line->details ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            @endphp
            <x-drawer class="sales-form-drawer" :id="'line-'.$line->public_id" :title="'Edit '.$line->name">
                <div class="stack">
                    <form method="post" class="stack" action="{{ route('workspace.boq-templates.mutate', [$document->public_id, 'edit-line']) }}" data-submit-once>
                        @include('workspace.boq.template-controls')
                        <input type="hidden" name="line" value="{{ $line->public_id }}">
                        <x-ai-autofill
                            context="boq_template_line"
                            placeholder="e.g. Quantity 180, material ₹90, labour ₹45, 15% markup…"
                        />
                        <div class="form-grid">
                            <x-input :id="'scope-'.\Illuminate\Support\Str::ulid()" name="quantity" label="Default quantity ({{ $line->unit_code }})" :value="rtrim(rtrim($line->quantity, '0'), '.')" required inputmode="decimal" />
                            <label class="field">Room / work group
                                <select name="group">
                                    @foreach($groups as $option)
                                        <option value="{{ $option->public_id }}" @selected($option->id === $line->group_id)>{{ $option->name }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <x-input :id="'material-'.$line->public_id" name="material_rate" label="Material rate (₹)" :value="number_format(($pricing['material_rate_minor'] ?? $line->material_rate_minor) / 100, 2, '.', '')" required inputmode="decimal" />
                            <x-input :id="'labour-'.$line->public_id" name="labour_rate" label="Labour rate (₹)" :value="number_format(($pricing['labour_rate_minor'] ?? $line->labour_rate_minor) / 100, 2, '.', '')" required inputmode="decimal" />
                            <x-input :id="'markup-'.$line->public_id" name="markup_percent" label="Markup (%)" :value="$pricing['markup_percent'] ?? '0'" required inputmode="decimal" />
                        </div>
                        <div class="row">
                            <x-button primary type="submit">Save item</x-button>
                        </div>
                    </form>

                    <div class="catalogue-detail-actions">
                        <small class="muted">Remove this item from the template preset.</small>
                        <form method="post" action="{{ route('workspace.boq-templates.mutate', [$document->public_id, 'remove-line']) }}" data-submit-once>
                            @include('workspace.boq.template-controls')
                            <input type="hidden" name="line" value="{{ $line->public_id }}">
                            <button type="submit" class="button button-danger-outline"><x-icon name="trash" />Remove item</button>
                        </form>
                    </div>
                </div>
            </x-drawer>
        @endforeach

        @if($groups->isNotEmpty() || $lines->isNotEmpty())
            <details class="card template-order">
                <summary class="template-order-summary">
                    <div class="template-order-title">
                        <span class="taxonomy-icon-badge" aria-hidden="true"><x-icon name="list" /></span>
                        <div>
                            <strong>Group and item ordering</strong>
                            <small class="muted">Arrange the display order of rooms and items using Up / Down, then save.</small>
                        </div>
                    </div>
                    <span class="template-order-chevron" aria-hidden="true"><x-icon name="chevron" /></span>
                </summary>

                <div class="template-order-body">
                    @foreach($groups->groupBy('parent_id') as $siblings)
                        @php
                            $parentGroupRow = $groups->firstWhere('id', $siblings->first()->parent_id);
                            $groupHeading = $parentGroupRow ? 'Work groups in '.$parentGroupRow->name : 'Rooms order';
                        @endphp
                        <form method="post" class="template-order-panel" action="{{ route('workspace.boq-templates.mutate', [$document->public_id, 'order']) }}" data-submit-once>
                            @include('workspace.boq.template-controls')
                            <input type="hidden" name="kind" value="groups">
                            <input type="hidden" name="parent" value="{{ $parentGroupRow?->public_id }}">
                            <div class="template-order-panel-head">
                                <div>
                                    <strong>{{ $groupHeading }}</strong>
                                    <small class="muted">{{ $siblings->count() }} {{ \Illuminate\Support\Str::plural('space', $siblings->count()) }}</small>
                                </div>
                                <x-button primary type="submit" :disabled="$siblings->count() < 2">Save group order</x-button>
                            </div>
                            @include('workspace.boq.template-order', ['rows' => $siblings])
                        </form>
                    @endforeach

                    @foreach($lines->groupBy('group_id') as $groupId => $siblings)
                        @php
                            $ownerGroup = $groups->firstWhere('id', $groupId);
                        @endphp
                        @if($ownerGroup)
                            <form method="post" class="template-order-panel" action="{{ route('workspace.boq-templates.mutate', [$document->public_id, 'order']) }}" data-submit-once>
                                @include('workspace.boq.template-controls')
                                <input type="hidden" name="kind" value="items">
                                <input type="hidden" name="parent" value="{{ $ownerGroup->public_id }}">
                                <div class="template-order-panel-head">
                                    <div>
                                        <strong>Items in {{ $ownerGroup->name }}</strong>
                                        <small class="muted">{{ $siblings->count() }} {{ \Illuminate\Support\Str::plural('item', $siblings->count()) }}</small>
                                    </div>
                                    <x-button primary type="submit" :disabled="$siblings->count() < 2">Save item order</x-button>
                                </div>
                                @include('workspace.boq.template-order', ['rows' => $siblings])
                            </form>
                        @endif
                    @endforeach
                </div>
            </details>
        @endif
    @endif
