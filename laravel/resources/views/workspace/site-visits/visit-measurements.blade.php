@use('Carbon\CarbonImmutable')
@use('Illuminate\Support\Str')
@php
    $formulas = $measurementFormulas ?? \App\Domain\Crm\SiteVisitMeasurements::FORMULAS;
    $units = $measurementUnits ?? \App\Domain\Crm\SiteVisitMeasurements::UNITS;
    $entries = $visitMeasurements ?? [];
    $leadVisitRef = $task->lead_reference ?? $task->lead_public_id;
    $taskVisitSlug = \App\Support\FriendlyUrl::id($task->public_id, $task->lead_name ?? $lead->name ?? 'visit', 'visit');
    $nowIstLabel = CarbonImmutable::now($visitTimezone ?? 'Asia/Kolkata')->format('d M Y, g:i a').' IST';
    $roomPresets = ['Living Room', 'Modular Kitchen', 'Master Bedroom', 'Guest Bedroom', 'Dining Area', 'Bathroom', 'Balcony', 'Foyer'];
    $membershipRole = request()->attributes->get('membership')?->role;
    $isMeasurementSupervisor = empty(request()->attributes->get('membership')?->custom_role_id) && in_array($membershipRole, ['owner', 'site_visitor_lead'], true);
@endphp

<div class="sv-meas-stack">
    @if($measurementError = \App\Support\VisitFormErrors::for('measurements', $errors))
        <p class="field-error" role="alert" data-visit-form-error="measurements">{{ $measurementError }}</p>
    @endif

    @if($editableVisitNotes)
        <form
            method="post"
            action="{{ route('workspace.site-visits.measurements.store', [$task->lead_public_id, $task->public_id]) }}"
            enctype="multipart/form-data"
            class="sv-meas-form"
            data-sv-meas-form
            data-submit-once
        >
            @csrf
            <input type="hidden" name="visit_form" value="measurements">
            <input type="hidden" name="request_key" value="{{ (string) Str::uuid() }}">

            <div class="sv-meas-form-head">
                <div>
                    <span class="sv-sm-eyebrow">Formula-based site measurements</span>
                    <h3>Record room measurements &amp; photos</h3>
                </div>
                <span class="sv-meas-time-pill" title="Timestamp will be saved automatically in IST">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg>
                    <span>{{ $nowIstLabel }}</span>
                </span>
            </div>

            <div class="sv-meas-room-bar">
                <div class="sv-meas-room-input-wrap">
                    <label for="sv-meas-room-{{ $task->public_id }}">Room / Area name <span aria-hidden="true">*</span></label>
                    <input
                        id="sv-meas-room-{{ $task->public_id }}"
                        type="text"
                        name="room_title"
                        maxlength="120"
                        required
                        value="{{ old('room_title') }}"
                        placeholder="e.g. Living Room, Master Bedroom, Kitchen..."
                        data-sv-meas-room-input
                    >
                </div>
                <div class="sv-meas-chips" aria-label="Quick room names">
                    @foreach($roomPresets as $preset)
                        <button type="button" class="sv-meas-chip" data-sv-meas-room-chip="{{ $preset }}">+ {{ $preset }}</button>
                    @endforeach
                </div>
            </div>

            <div class="sv-meas-rows" data-sv-meas-rows>
                <div class="sv-meas-row" data-sv-meas-row>
                    <div class="sv-meas-row-head">
                        <span class="sv-meas-row-badge" data-sv-meas-row-num>#1</span>
                        <input
                            type="text"
                            name="items[0][label]"
                            maxlength="120"
                            placeholder="Surface / item (e.g. TV Unit Wall, Floor Area, False Ceiling)"
                            aria-label="Measurement label"
                            class="sv-meas-label-input"
                        >
                        <button type="button" class="button sv-meas-remove-btn" data-sv-meas-remove aria-label="Remove measurement row" title="Remove row" disabled><x-icon name="close" class="icon-inline" /></button>
                    </div>

                    <div class="sv-meas-formula-row">
                        <div class="sv-meas-field sv-meas-field--formula">
                            <label>Formula</label>
                            <select name="items[0][formula]" data-sv-meas-formula aria-label="Measurement formula">
                                @foreach($formulas as $fKey => $fMeta)
                                    <option
                                        value="{{ $fKey }}"
                                        data-fields="{{ implode(',', $fMeta['fields']) }}"
                                        data-expression="{{ $fMeta['expression'] }}"
                                        data-unit-imp="{{ $fMeta['unit_imperial'] }}"
                                        data-unit-met="{{ $fMeta['unit_metric'] }}"
                                    >{{ $fMeta['label'] }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="sv-meas-field sv-meas-field--unit" data-sv-meas-unit-wrap>
                            <label>Unit</label>
                            <select name="items[0][unit]" data-sv-meas-unit aria-label="Measurement unit">
                                @foreach($units as $uKey => $uMeta)
                                    <option value="{{ $uKey }}" data-system="{{ $uMeta['system'] }}" data-factor="{{ $uMeta['factor'] }}">{{ $uMeta['label'] }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="sv-meas-live-result">
                            <small data-sv-meas-expr>L &times; W &times; Qty</small>
                            <strong data-sv-meas-result>0.00 sq.ft</strong>
                        </div>
                    </div>

                    <div class="sv-meas-inputs-grid">
                        <div class="sv-meas-field" data-sv-meas-field="length">
                            <label>Length (<span data-sv-meas-unit-tag>ft</span>)</label>
                            <input type="number" name="items[0][length]" step="any" min="0" max="100000" placeholder="0" data-sv-meas-input="length" required>
                        </div>
                        <div class="sv-meas-field" data-sv-meas-field="width">
                            <label>Width (<span data-sv-meas-unit-tag>ft</span>)</label>
                            <input type="number" name="items[0][width]" step="any" min="0" max="100000" placeholder="0" data-sv-meas-input="width" required>
                        </div>
                        <div class="sv-meas-field" data-sv-meas-field="height" hidden>
                            <label>Height (<span data-sv-meas-unit-tag>ft</span>)</label>
                            <input type="number" name="items[0][height]" step="any" min="0" max="100000" placeholder="0" data-sv-meas-input="height" disabled>
                        </div>
                        <div class="sv-meas-field" data-sv-meas-field="deduction" hidden>
                            <label>Deduction (<span data-sv-meas-area-tag>sq.ft</span>)</label>
                            <input type="number" name="items[0][deduction]" step="any" min="0" max="100000" placeholder="0 (optional)" data-sv-meas-input="deduction" disabled>
                        </div>
                        <div class="sv-meas-field" data-sv-meas-field="qty">
                            <label>Qty</label>
                            <input type="number" name="items[0][qty]" step="any" min="0.01" max="10000" value="1" placeholder="1" data-sv-meas-input="qty">
                        </div>
                    </div>

                    <div class="sv-meas-row-extras">
                        <label class="sv-meas-photo-picker" title="Attach measurement photo (JPG, PNG, WebP · max 10 MB · saved in Measurements folder)">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
                            <span data-sv-meas-photo-label>Attach photo</span>
                            <input type="file" name="item_photos[0]" accept="image/jpeg,image/png,image/webp,image/gif" data-sv-meas-photo data-shrink-photos hidden>
                        </label>
                        <div class="sv-meas-photo-preview" data-sv-meas-photo-preview hidden>
                            <img src="" alt="Preview" data-sv-meas-photo-img>
                            <button type="button" class="sv-meas-photo-clear" data-sv-meas-photo-clear aria-label="Remove photo"><x-icon name="close" class="icon-inline" /></button>
                        </div>
                        <input
                            type="text"
                            name="items[0][notes]"
                            maxlength="500"
                            placeholder="Optional note (e.g. beam drop 1 ft, window opening 4×5)"
                            aria-label="Measurement notes"
                            class="sv-meas-notes-input"
                        >
                    </div>
                </div>
            </div>

            <template data-sv-meas-row-tpl>
                <div class="sv-meas-row" data-sv-meas-row>
                    <div class="sv-meas-row-head">
                        <span class="sv-meas-row-badge" data-sv-meas-row-num>#2</span>
                        <input
                            type="text"
                            name="items[__IDX__][label]"
                            maxlength="120"
                            placeholder="Surface / item (e.g. TV Unit Wall, Floor Area, False Ceiling)"
                            aria-label="Measurement label"
                            class="sv-meas-label-input"
                        >
                        <button type="button" class="button sv-meas-remove-btn" data-sv-meas-remove aria-label="Remove measurement row" title="Remove row"><x-icon name="close" class="icon-inline" /></button>
                    </div>

                    <div class="sv-meas-formula-row">
                        <div class="sv-meas-field sv-meas-field--formula">
                            <label>Formula</label>
                            <select name="items[__IDX__][formula]" data-sv-meas-formula aria-label="Measurement formula">
                                @foreach($formulas as $fKey => $fMeta)
                                    <option
                                        value="{{ $fKey }}"
                                        data-fields="{{ implode(',', $fMeta['fields']) }}"
                                        data-expression="{{ $fMeta['expression'] }}"
                                        data-unit-imp="{{ $fMeta['unit_imperial'] }}"
                                        data-unit-met="{{ $fMeta['unit_metric'] }}"
                                    >{{ $fMeta['label'] }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="sv-meas-field sv-meas-field--unit" data-sv-meas-unit-wrap>
                            <label>Unit</label>
                            <select name="items[__IDX__][unit]" data-sv-meas-unit aria-label="Measurement unit">
                                @foreach($units as $uKey => $uMeta)
                                    <option value="{{ $uKey }}" data-system="{{ $uMeta['system'] }}" data-factor="{{ $uMeta['factor'] }}">{{ $uMeta['label'] }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="sv-meas-live-result">
                            <small data-sv-meas-expr>L &times; W &times; Qty</small>
                            <strong data-sv-meas-result>0.00 sq.ft</strong>
                        </div>
                    </div>

                    <div class="sv-meas-inputs-grid">
                        <div class="sv-meas-field" data-sv-meas-field="length">
                            <label>Length (<span data-sv-meas-unit-tag>ft</span>)</label>
                            <input type="number" name="items[__IDX__][length]" step="any" min="0" max="100000" placeholder="0" data-sv-meas-input="length" required>
                        </div>
                        <div class="sv-meas-field" data-sv-meas-field="width">
                            <label>Width (<span data-sv-meas-unit-tag>ft</span>)</label>
                            <input type="number" name="items[__IDX__][width]" step="any" min="0" max="100000" placeholder="0" data-sv-meas-input="width" required>
                        </div>
                        <div class="sv-meas-field" data-sv-meas-field="height" hidden>
                            <label>Height (<span data-sv-meas-unit-tag>ft</span>)</label>
                            <input type="number" name="items[__IDX__][height]" step="any" min="0" max="100000" placeholder="0" data-sv-meas-input="height" disabled>
                        </div>
                        <div class="sv-meas-field" data-sv-meas-field="deduction" hidden>
                            <label>Deduction (<span data-sv-meas-area-tag>sq.ft</span>)</label>
                            <input type="number" name="items[__IDX__][deduction]" step="any" min="0" max="100000" placeholder="0 (optional)" data-sv-meas-input="deduction" disabled>
                        </div>
                        <div class="sv-meas-field" data-sv-meas-field="qty">
                            <label>Qty</label>
                            <input type="number" name="items[__IDX__][qty]" step="any" min="0.01" max="10000" value="1" placeholder="1" data-sv-meas-input="qty">
                        </div>
                    </div>

                    <div class="sv-meas-row-extras">
                        <label class="sv-meas-photo-picker" title="Attach measurement photo (JPG, PNG, WebP · max 10 MB · saved in Measurements folder)">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
                            <span data-sv-meas-photo-label>Attach photo</span>
                            <input type="file" name="item_photos[__IDX__]" accept="image/jpeg,image/png,image/webp,image/gif" data-sv-meas-photo data-shrink-photos hidden>
                        </label>
                        <div class="sv-meas-photo-preview" data-sv-meas-photo-preview hidden>
                            <img src="" alt="Preview" data-sv-meas-photo-img>
                            <button type="button" class="sv-meas-photo-clear" data-sv-meas-photo-clear aria-label="Remove photo"><x-icon name="close" class="icon-inline" /></button>
                        </div>
                        <input
                            type="text"
                            name="items[__IDX__][notes]"
                            maxlength="500"
                            placeholder="Optional note (e.g. beam drop 1 ft, window opening 4×5)"
                            aria-label="Measurement notes"
                            class="sv-meas-notes-input"
                        >
                    </div>
                </div>
            </template>

            <div class="sv-meas-form-foot">
                <div class="sv-meas-foot-left">
                    <button type="button" class="button" data-sv-meas-add>
                        <x-icon name="add" />Add measurement
                    </button>
                    <span class="sv-meas-grand-total" data-sv-meas-grand-total hidden></span>
                </div>
                <x-button type="submit" primary>Save measurements</x-button>
            </div>
        </form>
    @endif

    <div class="sv-meas-list">
        @forelse($entries as $entry)
            @php
                $entryItems = is_array($entry['items'] ?? null) ? $entry['items'] : [];
                $recordedLabel = ! empty($entry['recorded_at'])
                    ? \App\Support\DisplayTime::format($entry['recorded_at'], 'd M Y, g:i a', true)
                    : '—';
                $unitTotals = [];
                foreach ($entryItems as $it) {
                    $u = (string) ($it['result_unit'] ?? 'sq.ft');
                    $unitTotals[$u] = ($unitTotals[$u] ?? 0.0) + (float) ($it['result'] ?? 0);
                }
                $canDeleteEntry = $editableVisitNotes && ($isMeasurementSupervisor || (int) ($entry['author_id'] ?? 0) === (int) $account->id);
            @endphp
            <article class="sv-meas-card">
                <header class="sv-meas-card-head">
                    <div class="sv-meas-card-title">
                        <div class="sv-meas-card-title-row">
                            <h4>{{ $entry['room_title'] ?? 'Room measurement' }}</h4>
                            <span class="sv-client-count">{{ count($entryItems) }} {{ Str::plural('row', count($entryItems)) }}</span>
                        </div>
                        <div class="sv-meas-card-meta">
                            <span class="sv-meas-meta-time">
                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg>
                                {{ $recordedLabel }}
                            </span>
                            <span>&middot;</span>
                            <span>{{ $entry['author_name'] ?? 'Visitor' }}</span>
                        </div>
                    </div>
                    <div class="sv-meas-card-head-right">
                        <div class="sv-meas-summary-pills">
                            @foreach($unitTotals as $uLabel => $uSum)
                                <span class="sv-meas-total-pill">{{ number_format($uSum, 2) }} {{ $uLabel }}</span>
                            @endforeach
                        </div>
                        @if($canDeleteEntry)
                            <form method="post" action="{{ route('workspace.site-visits.measurements.destroy', [$task->lead_public_id, $task->public_id, $entry['id']]) }}" data-submit-once data-confirm="Delete this room measurement entry?">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="button sv-remark-delete" aria-label="Delete measurement">Delete</button>
                            </form>
                        @endif
                    </div>
                </header>

                <div class="sv-meas-items">
                    @foreach($entryItems as $item)
                        @php
                            $uShort = $item['unit'] ?? 'ft';
                            $dims = [];
                            if ($item['length'] !== null) {
                                $dims[] = 'L: '.rtrim(rtrim(number_format((float) $item['length'], 3, '.', ''), '0'), '.').' '.$uShort;
                            }
                            if ($item['width'] !== null) {
                                $dims[] = 'W: '.rtrim(rtrim(number_format((float) $item['width'], 3, '.', ''), '0'), '.').' '.$uShort;
                            }
                            if ($item['height'] !== null) {
                                $dims[] = 'H: '.rtrim(rtrim(number_format((float) $item['height'], 3, '.', ''), '0'), '.').' '.$uShort;
                            }
                            if ($item['deduction'] !== null && (float) $item['deduction'] > 0) {
                                $dims[] = 'Ded: −'.rtrim(rtrim(number_format((float) $item['deduction'], 3, '.', ''), '0'), '.');
                            }
                            if (($item['qty'] ?? 1) != 1 || ($item['formula'] ?? '') === 'count') {
                                $dims[] = 'Qty: '.rtrim(rtrim(number_format((float) ($item['qty'] ?? 1), 2, '.', ''), '0'), '.');
                            }
                            $photo = is_array($item['photo'] ?? null) ? $item['photo'] : null;
                            $photoInlineUrl = $photo && ! empty($photo['public_id'])
                                ? route('workspace.site-visits.attachments.show', [$leadVisitRef, $taskVisitSlug, $photo['public_id'], 'inline' => 1])
                                : null;
                        @endphp
                        <div class="sv-meas-item">
                            <div class="sv-meas-item-main">
                                <div class="sv-meas-item-top">
                                    <strong>{{ $item['label'] ?? 'Measurement' }}</strong>
                                    <span class="sv-meas-formula-tag">{{ $item['formula_label'] ?? $item['formula'] ?? '' }}</span>
                                </div>
                                @if($dims !== [])
                                    <p class="sv-meas-dims">{{ implode(' · ', $dims) }}</p>
                                @endif
                                @if(! empty($item['notes']))
                                    <p class="sv-meas-item-note">{{ $item['notes'] }}</p>
                                @endif
                            </div>

                            <div class="sv-meas-item-side">
                                <span class="sv-meas-result-badge">{{ number_format((float) ($item['result'] ?? 0), 2) }} <small>{{ $item['result_unit'] ?? '' }}</small></span>
                                @if($photoInlineUrl)
                                    <a href="{{ $photoInlineUrl }}" target="_blank" rel="noopener noreferrer" class="sv-meas-thumb" data-no-soft-nav title="Open photo: {{ $photo['name'] ?? 'Measurement photo' }}">
                                        <img src="{{ $photoInlineUrl }}" alt="{{ $photo['name'] ?? ($item['label'] ?? 'Measurement photo') }}" loading="lazy">
                                    </a>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            </article>
        @empty
            <p class="sv-notes-empty">No room measurements recorded yet.@if($editableVisitNotes) Select a room &amp; formula above to start measuring.@endif</p>
        @endforelse
    </div>
</div>
