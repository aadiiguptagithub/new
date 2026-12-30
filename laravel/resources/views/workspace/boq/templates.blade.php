@php
    $activeType = $filters['type'] ?? '';
    $searchQuery = $filters['search'] ?? '';
    $totalTemplates = (int) $counts->sum();
@endphp
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'BOQ Templates', 'description' => 'Ready-made BOQ presets for full homes, single rooms, and trade packages so you never build estimates from scratch.'])
    @slot('pageActions')
        @if($canEdit)
            <x-button type="button" data-dialog-open="save-current-template"><x-icon name="copy" />Save from current BOQ</x-button>
            <x-button primary type="button" data-dialog-open="create-template"><x-icon name="add" />Add New Template</x-button>
        @endif
    @endslot

    <div class="boq-template-ui">
        {{-- A refused save says why: the toast alone only says that something was refused. --}}
        @if($errors->any())<div class="notice" role="alert" data-boq-template-errors><ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif
        <x-kpi-cards :items="[
            ['label' => 'All Templates', 'value' => (int) $counts->sum(), 'note' => 'Ready to use in any BOQ', 'icon' => 'folder'],
            ['label' => 'Project Templates', 'value' => (int) ($counts['project'] ?? 0), 'note' => 'Full home rooms + items preset (e.g. 2BHK / 3BHK)', 'icon' => 'template'],
            ['label' => 'Room Templates', 'value' => (int) ($counts['room'] ?? 0), 'note' => 'Single room package (e.g. Modular Kitchen)', 'icon' => 'home'],
            ['label' => 'Work Templates', 'value' => (int) ($counts['work'] ?? 0), 'note' => 'Trade bundle inside a room (e.g. False Ceiling)', 'icon' => 'layers'],
        ]" />

        <x-card title="Reusable template library" description="Apply a template to any lead BOQ in 1 click. Editing a template never alters existing client BOQs." class="client-directory template-library">
            <div class="template-toolbar">
                <nav class="template-tabs" aria-label="Template types">
                    @foreach(['' => 'All Templates', 'project' => 'Project Templates', 'room' => 'Room Templates', 'work' => 'Work Templates'] as $type => $label)
                        <a
                            href="{{ route('workspace.boq-templates.index', array_filter(['type' => $type ?: null, 'search' => $searchQuery ?: null])) }}"
                            @class(['template-tab', 'is-active' => $activeType === $type])
                            @if($activeType === $type) aria-current="page" @endif
                        >
                            <span>{{ $label }}</span>
                            <strong class="template-tab-count">{{ $type ? (int) ($counts[$type] ?? 0) : $totalTemplates }}</strong>
                        </a>
                    @endforeach
                </nav>

                <form class="template-search-form" method="get" action="{{ route('workspace.boq-templates.index') }}">
                    @if($activeType !== '')
                        <input type="hidden" name="type" value="{{ $activeType }}">
                    @endif
                    <div class="field taxonomy-search-field template-search-box">
                        <x-icon name="search" />
                        <input type="search" class="taxonomy-search-input" name="search" value="{{ $searchQuery }}" maxlength="80" placeholder="Search template name…" aria-label="Search templates">
                    </div>
                    <x-button type="submit">Search</x-button>
                    @if($searchQuery !== '' || $activeType !== '')
                        <a class="button" href="{{ route('workspace.boq-templates.index') }}">Reset</a>
                    @endif
                </form>
            </div>

            <div class="table-scroll" role="region" aria-label="Template library" tabindex="0">
                <table class="template-table">
                    <thead>
                        <tr>
                            <th>Template name</th>
                            <th>Template type</th>
                            <th>Rooms / scope</th>
                            <th>Groups</th>
                            <th>Items</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($documents as $row)
                            @php
                                $friendlyTemplate = \App\Support\FriendlyUrl::ref($row->url_reference ?? null, $row->public_id, $row->name);
                                $typeIcon = match ($row->type) {
                                    'room' => 'home',
                                    'work' => 'layers',
                                    default => 'template',
                                };
                            @endphp
                            <tr>
                                <th scope="row">
                                    <div class="taxonomy-name-cell">
                                        <span class="taxonomy-icon-badge" aria-hidden="true"><x-icon :name="$typeIcon" /></span>
                                        <div>
                                            <a class="template-title-link" href="{{ route('workspace.boq-templates.show', $friendlyTemplate) }}">{{ $row->name }}</a>
                                            @if($row->description)
                                                <small class="muted">{{ $row->description }}</small>
                                            @endif
                                        </div>
                                    </div>
                                </th>
                                <td>
                                    <span class="template-tag">{{ ucfirst($row->type) }}</span>
                                    @if($row->property_type)
                                        <small class="template-submeta">{{ $row->property_type }}</small>
                                    @endif
                                </td>
                                <td><strong>{{ $row->type === 'work' ? (int) $row->groups_count : (int) $row->rooms_count }}</strong></td>
                                <td>{{ (int) $row->groups_count }}</td>
                                <td><strong>{{ (int) $row->items_count }}</strong></td>
                                <td>
                                    <x-badge :tone="$row->publication_status === 'published' ? 'success' : 'neutral'">{{ ucfirst($row->publication_status) }}</x-badge>
                                </td>
                                <td>
                                    <div class="row template-row-actions">
                                        <a class="button" href="{{ route('workspace.boq-templates.show', $friendlyTemplate) }}"><x-icon name="edit" />{{ $canEdit ? 'Edit' : 'View' }}</a>
                                        @if($canEdit)
                                            @if($row->publication_status === 'published')
                                                <a class="button button-primary" href="{{ route('workspace.boq-templates.show', $friendlyTemplate) }}?apply=1">Apply</a>
                                            @endif
                                            <x-button
                                                type="button"
                                                data-dialog-open="shared-duplicate-template"
                                                :data-duplicate-action="route('workspace.boq-templates.mutate', [$row->public_id, 'clone'])"
                                                :data-duplicate-name="$row->name"
                                                :data-duplicate-revision="$row->revision"
                                            >Duplicate</x-button>
                                            <button
                                                type="button"
                                                class="button button-danger-outline"
                                                data-dialog-open="delete-template-confirm"
                                                data-delete-action="{{ route('workspace.boq-templates.mutate', [$row->public_id, 'update']) }}"
                                                data-delete-name="{{ $row->name }}"
                                                data-delete-revision="{{ $row->revision }}"
                                            ><x-icon name="trash" />Delete</button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7">
                                    <x-empty-state title="No templates found">Create a project, room or work template to build your studio's reusable BOQ presets.</x-empty-state>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <footer class="table-footer">{{ $documents->links() }}</footer>
        </x-card>
    </div>

    @if($canEdit)
        <x-drawer class="sales-form-drawer" id="create-template" title="Add new BOQ template" description="Create a reusable preset of rooms and rate items for faster client quoting.">
            <form id="new-template" class="stack" method="post" action="{{ route('workspace.boq-templates.store') }}" data-submit-once>
                @include('workspace.boq.template-controls')
                <input type="hidden" name="kind" value="template">
                <input type="hidden" name="publication_status" value="draft">
                <input type="hidden" name="initialize_scope" value="1">
                <x-ai-autofill
                    context="boq_template"
                    placeholder="e.g. Complete 3BHK Contemporary Apartment Interior covering living, kitchen & 3 bedrooms…"
                />
                <div class="form-grid">
                    <label class="field">Template type
                        <select name="type" data-template-type>
                            <option value="project">Project Template (Full home rooms + items)</option>
                            <option value="room">Room Template (Single room preset)</option>
                            <option value="work">Work Template (Trade package inside a room)</option>
                        </select>
                    </label>
                    <x-input name="property_type" label="Property / space type (optional)" maxlength="100" placeholder="e.g. 2BHK / 3BHK Apartment, Kitchen" />
                </div>
                <x-input name="name" label="Template name" value="New Project Template" maxlength="140" required data-template-name placeholder="e.g. Standard 3BHK Full Interior" />
                <label class="field">Description (optional)<textarea name="description" rows="2" maxlength="500" placeholder="What rooms and work items are included in this preset"></textarea></label>
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button primary form="new-template"><x-icon name="forward" />Continue to editor</x-button>
            </x-slot:footer>
        </x-drawer>

        <x-drawer class="sales-form-drawer" id="save-current-template" title="Save from current BOQ" description="Turn any active lead BOQ into a reusable studio template.">
            <div class="stack">
                @forelse($sources as $source)
                    <form class="stack template-source-card" method="post" action="{{ route('workspace.boq-templates.mutate', [$source->public_id, 'clone']) }}" data-submit-once>
                        @csrf
                        <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                        <input type="hidden" name="revision" value="{{ $source->revision }}">
                        <div class="template-source-head">
                            <span class="taxonomy-icon-badge" aria-hidden="true"><x-icon name="layers" /></span>
                            <div>
                                <strong>{{ $source->name }}</strong>
                                <small class="muted">Active lead BOQ · Revision {{ $source->revision }}</small>
                            </div>
                        </div>
                        <x-input :id="'source-'.$source->public_id" name="name" label="Save as template name" :value="$source->name.' Template'" required maxlength="140" />
                        <div class="row">
                            <x-button primary type="submit"><x-icon name="copy" />Save as template</x-button>
                        </div>
                    </form>
                @empty
                    <div class="template-empty-drawer">
                        <x-empty-state title="No active lead BOQ yet">Start a BOQ for any lead first — once built, you can save its rooms and items here as a reusable template.</x-empty-state>
                        <div class="row template-empty-actions">
                            <a class="button button-primary" href="{{ route('workspace.boq.index') }}"><x-icon name="layers" />Open BOQ Builder</a>
                        </div>
                    </div>
                @endforelse
            </div>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Close</x-button>
            </x-slot:footer>
        </x-drawer>

        <x-drawer id="shared-duplicate-template" title="Duplicate BOQ template" description="Create an independent copy you can customize separately.">
            <form id="shared-duplicate-template-form" method="post" class="stack" action="{{ route('workspace.boq-templates.index') }}" data-submit-once>
                @csrf
                <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <input id="shared-duplicate-template-revision" type="hidden" name="revision" value="1">
                <x-input id="shared-duplicate-template-name" name="name" label="New template name" required maxlength="140" />
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button primary form="shared-duplicate-template-form"><x-icon name="copy" />Duplicate template</x-button>
            </x-slot:footer>
        </x-drawer>

        <dialog id="delete-template-confirm" class="confirm-dialog taxonomy-confirm-dialog" aria-labelledby="delete-template-title" closedby="any">
            <form id="delete-template-form" method="post" action="{{ route('workspace.boq-templates.index') }}" data-submit-once>
                @csrf
                <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <input id="delete-template-revision" type="hidden" name="revision" value="1">
                <input id="delete-template-name-input" type="hidden" name="name" value="">
                <input type="hidden" name="status" value="archived">
                <div class="drawer-heading">
                    <h2 id="delete-template-title">Delete BOQ template?</h2>
                    <x-button type="button" class="button-icon" data-dialog-close aria-label="Close"><x-icon name="close" /></x-button>
                </div>
                <div class="drawer-body stack">
                    <div class="taxonomy-delete-warning">
                        <x-icon name="warning" />
                        <div>
                            <strong data-delete-template-label>Selected template</strong>
                            <p>This template will be removed from your active library. Any lead BOQs already created from it remain completely untouched.</p>
                        </div>
                    </div>
                </div>
                <div class="drawer-footer">
                    <x-button type="button" data-dialog-close>Cancel</x-button>
                    <button type="submit" class="button button-danger"><x-icon name="trash" />Delete template</button>
                </div>
            </form>
        </dialog>
    @endif
@endcomponent
