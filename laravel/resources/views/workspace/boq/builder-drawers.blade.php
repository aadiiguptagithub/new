<x-drawer id="boq-room" title="Manage rooms" description="Add spaces in the client's property (e.g. Living Room, Kitchen, Master Bedroom), then add BOQ items inside each room." class="sales-form-drawer">
    <div class="stack">
        <form id="boq-room-form" method="post" class="stack boq-room-add-box" action="{{ route('workspace.boq-templates.mutate', [$boq['scope'], 'group', 'builder' => 1]) }}" data-submit-once>
            @include('workspace.boq.template-controls')
            <input type="hidden" name="type" value="room">
            <input type="hidden" name="parent" value="">
            <div class="boq-room-presets" aria-label="Quick room suggestions">
                <small class="muted">Quick pick a space:</small>
                <div class="boq-room-preset-chips">
                    @foreach(['Living Room', 'Modular Kitchen', 'Master Bedroom', 'Kids / Guest Bedroom', 'Bathroom', 'Dining & Foyer', 'Balcony / Utility', 'Pooja / Study Room'] as $presetRoom)
                        <button type="button" class="boq-room-chip" data-room-preset="{{ $presetRoom }}">+ {{ $presetRoom }}</button>
                    @endforeach
                </div>
            </div>
            <div class="boq-room-add-bar">
                <x-input name="name" id="boq-room-name" label="Room name" required maxlength="140" placeholder="e.g. Living Room, Master Bedroom, Kitchen" />
                <x-button primary type="submit"><x-icon name="add" />Add room</x-button>
            </div>
        </form>

        @if($rooms->isNotEmpty())
            <section class="stack boq-room-manager-section" aria-label="Existing rooms">
                <div class="boq-room-manager-head">
                    <strong>Rooms in this BOQ ({{ $rooms->count() }})</strong>
                    <small class="muted">Rooms with calculation history or quotations cannot be deleted.</small>
                </div>
                <div class="boq-room-manager-list">
                    @foreach($rooms as $existingRoom)
                        @php
                            $rId = $existingRoom['group'];
                            $rItemCount = (int) ($roomItemCounts[$rId] ?? 0);
                        @endphp
                        <div class="boq-room-manager-card">
                            <form method="post" class="boq-room-rename-form" action="{{ route('workspace.boq-templates.mutate', [$boq['scope'], 'move', 'builder' => 1]) }}" data-submit-once>
                                @include('workspace.boq.template-controls')
                                <input type="hidden" name="group" value="{{ $rId }}">
                                <input type="hidden" name="parent" value="">
                                <div class="field boq-room-rename-field">
                                    <input type="text" name="name" value="{{ $existingRoom['name'] }}" required maxlength="140" aria-label="Rename {{ $existingRoom['name'] }}">
                                </div>
                                <x-button type="submit">Save</x-button>
                            </form>
                            <div class="boq-room-manager-meta">
                                <span class="muted">{{ $rItemCount }} {{ \Illuminate\Support\Str::plural('item', $rItemCount) }} · {{ $money($groupTotals[$rId] ?? 0) }}</span>
                                <div class="row boq-room-manager-actions">
                                    <form method="post" action="{{ route('workspace.boq-templates.mutate', [$boq['scope'], 'clone-group', 'builder' => 1]) }}" data-submit-once>
                                        @include('workspace.boq.template-controls')
                                        <input type="hidden" name="group" value="{{ $rId }}">
                                        <x-button type="submit"><x-icon name="copy" />Duplicate</x-button>
                                    </form>
                                    <button
                                        type="button"
                                        class="button button-danger-outline"
                                        data-dialog-open="delete-boq-room-confirm"
                                        @disabled(isset($calculatedRooms[$rId]) || $boqQuotations->isNotEmpty())
                                        data-delete-room-id="{{ $rId }}"
                                        data-delete-room-name="{{ $existingRoom['name'] }}"
                                        data-delete-room-items="{{ $rItemCount }}"
                                    ><x-icon name="trash" />Delete</button>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif
    </div>
    <x-slot:footer><x-button type="button" data-dialog-close>Done</x-button></x-slot:footer>
</x-drawer>

@if($canAdd)
    @include('workspace.boq.builder-item-editor')
@endif

@can(\App\Domain\Identity\Permission::ViewBoq->value)
<x-drawer id="boq-clone" title="Save BOQ as reusable template" description="Save these rooms and items into BOQ Templates so you can reuse them on future leads." class="sales-form-drawer">
    <form id="boq-clone-form" class="stack" method="post" action="{{ route('workspace.boq-templates.mutate', [$boq['scope'], 'clone']) }}" data-submit-once>
        @include('workspace.boq.template-controls')
        <x-input name="name" id="boq-clone-name" label="Template name" :value="$boq['name'].' Template'" required maxlength="140" />
        <label class="field">What to include
            <select name="root">
                <option value="">Entire BOQ ({{ $rooms->count() }} {{ \Illuminate\Support\Str::plural('room', $rooms->count()) }})</option>
                @foreach($rooms as $roomOpt)
                    <option value="{{ $roomOpt['group'] }}">Only {{ $roomOpt['name'] }} (Room Template)</option>
                @endforeach
            </select>
        </label>
    </form>
    <x-slot:footer><x-button type="button" data-dialog-close>Cancel</x-button><x-button primary form="boq-clone-form">Save template</x-button></x-slot:footer>
</x-drawer>
@endcan

@php
    $savedSchedule = old('installments', $boq['payment_schedule'] ?? []);
    if (! is_array($savedSchedule)) {
        $savedSchedule = [];
    }
    $savedTerms = old('terms_conditions', $boq['terms_conditions'] ?? '');
    $settingsHasErrors = (bool) old('boq_settings') && $errors->any();
@endphp
<x-drawer id="boq-settings" title="Edit project details" description="Configure validity, budget, payment installments, and quotation terms." class="sales-form-drawer" :initial-open="$settingsHasErrors">
    <form id="boq-settings-form" class="stack" method="post" action="{{ route('workspace.boq.mutate', [$boq['scope'], 'settings']) }}" data-submit-once>
        @include('workspace.boq.template-controls')
        <input type="hidden" name="boq_settings" value="1">
        <input type="hidden" name="payment_schedule_present" value="1">
        @if($settingsHasErrors)
            <div class="notice" role="alert">
                <ul>@foreach($errors->all() as $errMessage)<li>{{ $errMessage }}</li>@endforeach</ul>
            </div>
        @endif

        <x-ai-autofill
            context="boq_settings"
            placeholder="e.g. Budget 9.5 lakh, valid 15 days, 20/40/30/10% payment stages & standard wood warranty…"
        />

        <div class="form-grid">
            <x-input name="quote_valid_until" id="boq-quote-valid-until" type="date" label="Quote validity" :value="$projectOverview['valid_until'] ?? ''" />
            <x-input name="budget" label="Budget target (INR)" :value="bcdiv((string) $totals['budget_minor'], '100', 2)" inputmode="decimal" required />
        </div>

        <section class="stack boq-installments-box" data-installments-builder aria-label="Payment installments">
            <div class="boq-installments-head">
                <div>
                    <strong class="boq-installments-title">Payment installments (optional)</strong>
                    <small class="muted">Prints on Quotation PDF &amp; Web Link with auto-calculated ₹ amounts. Must total 100%.</small>
                </div>
                <span class="boq-installments-badge" data-installments-total>No stages</span>
            </div>

            <div class="row boq-installments-toolbar">
                <x-button type="button" data-add-installment-row><x-icon name="add" />Add installment</x-button>
                <x-button type="button" data-preset-installments>4-stage preset (10 / 45 / 35 / 10%)</x-button>
            </div>

            <div class="stack boq-installment-rows" data-installment-rows>
                @foreach($savedSchedule as $idx => $stage)
                    <div class="boq-installment-row" data-installment-row>
                        <input
                            type="text"
                            class="boq-installment-name"
                            name="installments[{{ $idx }}][label]"
                            value="{{ $stage['label'] ?? '' }}"
                            maxlength="100"
                            placeholder="Installment name (e.g. Booking Advance)"
                            aria-label="Installment name"
                            data-installment-label
                        >
                        <div class="boq-installment-pct-wrap">
                            <input
                                type="number"
                                class="boq-installment-pct"
                                name="installments[{{ $idx }}][percent]"
                                value="{{ $stage['percent'] ?? '' }}"
                                step="0.01"
                                min="0.01"
                                max="100"
                                placeholder="%"
                                aria-label="Installment percentage"
                                data-installment-percent
                            >
                            <span class="boq-installment-pct-unit" aria-hidden="true">%</span>
                        </div>
                        <button type="button" class="button button-icon" title="Remove installment" aria-label="Remove installment" data-remove-installment-row><x-icon name="close" class="icon-inline" /></button>
                    </div>
                @endforeach
            </div>

            <template data-installment-row-template>
                <div class="boq-installment-row" data-installment-row>
                    <input
                        type="text"
                        class="boq-installment-name"
                        maxlength="100"
                        placeholder="Installment name (e.g. Booking Advance)"
                        aria-label="Installment name"
                        data-installment-label
                    >
                    <div class="boq-installment-pct-wrap">
                        <input
                            type="number"
                            class="boq-installment-pct"
                            step="0.01"
                            min="0.01"
                            max="100"
                            placeholder="%"
                            aria-label="Installment percentage"
                            data-installment-percent
                        >
                        <span class="boq-installment-pct-unit" aria-hidden="true">%</span>
                    </div>
                    <button type="button" class="button button-icon" title="Remove installment" aria-label="Remove installment" data-remove-installment-row><x-icon name="close" class="icon-inline" /></button>
                </div>
            </template>
        </section>

        <section class="stack boq-terms-box" data-terms-builder>
            <div class="boq-installments-head">
                <div>
                    <strong class="boq-installments-title">Terms &amp; conditions (optional)</strong>
                    <small class="muted">One point per line — printed directly on Quotation PDF &amp; Client Web Link.</small>
                </div>
                <x-button type="button" data-preset-terms>Insert standard terms</x-button>
            </div>
            <label class="field" for="boq-terms-conditions">
                <span class="sr-only">Terms and conditions</span>
                <textarea id="boq-terms-conditions" name="terms_conditions" rows="4" maxlength="3000" placeholder="e.g. Material dispatch begins after 2D/3D design sign-off and stage payment…">{{ $savedTerms }}</textarea>
            </label>
        </section>

        <details class="boq-optional-details" @if((int) $totals['additional_charge_minor'] > 0) open @endif>
            <summary>Additional charges &amp; fees (optional)</summary>
            <div class="stack boq-optional-body">
                <x-input name="charge_label" label="Additional work description" :value="$boq['charge_label']" required maxlength="100" data-charge-summary-label />
                <div class="form-grid">
                    <x-input name="additional_charge" label="Additional work total (INR)" :value="bcdiv((string) $totals['additional_charge_minor'], '100', 2)" inputmode="decimal" required data-charge-summary-total />
                    <x-input name="charge_tax_percent" label="Tax on additional work (%)" :value="$boq['charge_tax_percent']" inputmode="decimal" required />
                </div>
                <div class="stack" data-charges-builder>
                    <div class="row">
                        <strong>Itemized additional charges</strong>
                        <x-button type="button" data-add-charge-row>+ Add charge</x-button>
                    </div>
                    <div class="stack" data-charge-rows></div>
                    <template data-charge-row-template>
                        <div class="row" data-charge-row>
                            <input type="text" maxlength="40" placeholder="e.g. Design fee" aria-label="Charge label" data-charge-item-label>
                            <input type="number" step="0.01" min="0" placeholder="0.00" aria-label="Charge amount INR" data-charge-item-amount>
                            <button type="button" class="button" data-remove-charge-row>Remove</button>
                        </div>
                    </template>
                </div>
            </div>
        </details>

        <a href="{{ $projectOverview['project'] ? route('workspace.projects.show', \App\Support\FriendlyUrl::ref($projectOverview['project']->url_reference ?? null, $projectOverview['project']->public_id, $boq['lead']['name'] ?? null, $projectOverview['project']->name)) : $projectOverview['lead_url'] }}">
            {{ $projectOverview['project'] ? 'Open project profile' : 'Open lead details' }}
        </a>
    </form>
    <x-slot:footer><x-button type="button" data-dialog-close>Cancel</x-button><x-button primary form="boq-settings-form">Save settings</x-button></x-slot:footer>
</x-drawer>

<x-drawer id="boq-save-version" title="Publish BOQ V{{ $versionCount + 1 }}" description="Lock an immutable published version of this BOQ so you can generate and share a client quotation.">
    <form id="boq-version-form" class="stack" method="post" action="{{ route('workspace.boq.mutate', [$boq['scope'], 'snapshot']) }}">
        @include('workspace.boq.template-controls')
        <label class="field">{{ $latest ? 'Revision / publish note' : 'Version note' }}<textarea name="reason" maxlength="500" rows="4" required placeholder="e.g. Initial room-wise costing or client material update">{{ old('reason') }}</textarea></label>
        <p class="muted">Current working total {{ $money($totals['grand_total_minor']) }}</p>
    </form>
    <x-slot:footer><x-button type="button" data-dialog-close>Cancel</x-button><x-button primary form="boq-version-form">Publish BOQ V{{ $versionCount + 1 }}</x-button></x-slot:footer>
</x-drawer>

@if($templates->isNotEmpty())
    <x-drawer id="boq-apply-template" title="Apply BOQ template" description="Insert pre-built rooms and items from your BOQ Templates library in one click." class="sales-form-drawer">
        <div class="stack">
            @foreach($templates as $template)
                @php
                    $tplIcon = match ($template->type) {
                        'room' => 'home',
                        'work' => 'layers',
                        default => 'template',
                    };
                    $tplBadge = match ($template->type) {
                        'room' => 'Room Template',
                        'work' => 'Work Package',
                        default => 'Full Project Template',
                    };
                @endphp
                <form method="post" class="stack template-source-card" action="{{ route('workspace.boq-templates.mutate', [$template->public_id, 'apply', 'builder' => 1]) }}" data-submit-once>
                    @include('workspace.boq.template-controls', ['document' => null])
                    <input type="hidden" name="target" value="{{ $boq['scope'] }}">
                    <input type="hidden" name="target_revision" value="{{ $boq['revision'] }}">
                    <input type="hidden" name="revision" value="{{ $template->revision }}">
                    <div class="template-source-head">
                        <span class="taxonomy-icon-badge" aria-hidden="true"><x-icon :name="$tplIcon" /></span>
                        <div class="boq-apply-card-copy">
                            <div class="row boq-apply-card-head">
                                <strong>{{ $template->name }}</strong>
                                <span class="template-tag">{{ $tplBadge }}</span>
                            </div>
                            @if($template->description)
                                <small class="muted">{{ $template->description }}</small>
                            @endif
                        </div>
                    </div>
                    @if($template->type === 'work' && $rooms->isNotEmpty())
                        <label class="field">Add inside room
                            <select name="parent" required>
                                @foreach($rooms as $roomTarget)
                                    <option value="{{ $roomTarget['group'] }}">{{ $roomTarget['name'] }}</option>
                                @endforeach
                            </select>
                        </label>
                    @else
                        <input type="hidden" name="parent" value="">
                    @endif
                    <div class="row">
                        <x-button primary type="submit"><x-icon name="add" />{{ $template->type === 'work' ? 'Add package to room' : 'Apply template to BOQ' }}</x-button>
                    </div>
                </form>
            @endforeach
        </div>
        <x-slot:footer>
            @can(\App\Domain\Identity\Permission::ViewBoq->value)<a class="button" href="{{ route('workspace.boq-templates.index') }}">Manage templates</a>@endcan
            <x-button type="button" data-dialog-close>Close</x-button>
        </x-slot:footer>
    </x-drawer>
@endif

<dialog id="delete-boq-room-confirm" class="confirm-dialog taxonomy-confirm-dialog" aria-labelledby="delete-boq-room-title" closedby="any">
    <form id="delete-boq-room-form" method="post" action="{{ route('workspace.boq-templates.mutate', [$boq['scope'], 'remove-group', 'builder' => 1]) }}" data-submit-once>
        @include('workspace.boq.template-controls')
        <input id="delete-boq-room-id" type="hidden" name="group" value="">
        <input type="hidden" name="force" value="1">
        <div class="drawer-heading">
            <h2 id="delete-boq-room-title">Delete room from BOQ?</h2>
            <x-button type="button" class="button-icon" data-dialog-close aria-label="Close"><x-icon name="close" /></x-button>
        </div>
        <div class="drawer-body stack">
            <div class="taxonomy-delete-warning">
                <x-icon name="warning" />
                <div>
                    <strong data-delete-boq-room-name>Selected room</strong>
                    <p data-delete-boq-room-summary>This room will be removed from the working BOQ.</p>
                </div>
            </div>
        </div>
        <div class="drawer-footer">
            <x-button type="button" data-dialog-close>Cancel</x-button>
            <button type="submit" class="button button-danger"><x-icon name="trash" />Delete room</button>
        </div>
    </form>
</dialog>

<x-drawer id="remove-boq-item" title="Remove BOQ item">
    <p data-remove-boq-description></p>
    <p>Remove this item from the working BOQ. Saved versions and quotations keep their original history.</p>
    <form id="remove-boq-item-form" action="{{ route('workspace.boq.mutate', [$boq['scope'], 'remove-item']) }}" method="post" data-submit-once>
        @include('workspace.boq.template-controls')
        <input type="hidden" name="line">
    </form>
    <x-slot:footer>
        <x-button type="button" data-dialog-close>Cancel</x-button>
        <x-button primary form="remove-boq-item-form">Remove item</x-button>
    </x-slot:footer>
</x-drawer>
