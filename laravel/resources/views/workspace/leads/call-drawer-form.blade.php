@use('App\Domain\Crm\LeadFormSchema')
@use('App\Domain\Crm\ReadyQuestionnaires')
@use('App\Http\Controllers\Workspace\LeadActivityController')
@php
    $intake = json_decode($lead->intake ?? '{}', true) ?: [];
    $defaultLocation = $intake['property_address'] ?? $intake['city'] ?? '';
    $formDomId = $formId ?? ('call-outcome-form-'.$lead->public_id);
    $presetTemplates = [
        [
            'id' => '__preset_high__',
            'kind' => 'high',
            'title' => 'Interior design requirements',
            'definition' => LeadFormSchema::V61_HIGH_INTEREST,
        ],
        [
            'id' => '__preset_medium__',
            'kind' => 'medium',
            'title' => 'Follow-up qualification',
            'definition' => LeadFormSchema::V61_MEDIUM_INTEREST,
        ],
        [
            'id' => '__preset_negative__',
            'kind' => 'negative',
            'title' => 'Rejection feedback (internal)',
            'definition' => LeadFormSchema::V61_REJECTION_FEEDBACK,
        ],
    ];
    $presetForms = array_intersect_key(ReadyQuestionnaires::forLeads(), ['ready-design-requirements' => true, 'ready-follow-up' => true]);
    foreach ($templates as $tpl) {
        $tplFields = json_decode($tpl->fields ?? '[]', true) ?: [];
        // The studio's untouched copy of a preset is the preset; listed twice nobody could tell them apart.
        if (array_filter($presetForms, fn (array $preset): bool => ReadyQuestionnaires::matches($preset, (string) $tpl->title, $tplFields)) !== []) {
            continue;
        }
        $lines = array_map(function (array $f): string {
            $opts = ($f['type'] ?? 'text') === 'select' ? implode('|', $f['options'] ?? []) : '';

            return rtrim(implode(' | ', [
                $f['label'] ?? 'Question',
                $f['type'] ?? 'text',
                ! empty($f['required']) ? 'required' : '',
                $opts,
            ]), ' |');
        }, $tplFields);
        $presetTemplates[] = [
            'id' => $tpl->public_id,
            'kind' => 'any',
            'title' => $tpl->title,
            'definition' => implode("\n", $lines),
        ];
    }
    $followPresets = [
        '1h' => 'In 1 Hour',
        '2h' => 'In 2 Hours',
        'tomorrow' => 'Tomorrow',
        '2d' => 'In 2 Days',
        '3d' => 'In 3 Days',
        'next' => 'Next Week',
        'custom' => 'Custom Date',
        'none' => 'No follow-up',
    ];
    $previousAttempts = $previousCallAttempts ?? [];
    $prevCount = count($previousAttempts);
    $lastAttempt = $prevCount > 0 ? $previousAttempts[$prevCount - 1] : null;
    $attemptNum = (int) ($nextAttemptNumber ?? ($prevCount + 1));
    $leadInitials = \Illuminate\Support\Str::of((string) $lead->name)
        ->explode(' ')
        ->filter()
        ->take(2)
        ->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))
        ->implode('') ?: 'LD';
    $defaultFollowUp = ($isClosedLead ?? false) ? 'none' : '2h';
@endphp

<form
    id="{{ $formDomId }}"
    action="{{ route('workspace.leads.call.store', $lead->public_id) }}"
    method="post"
    class="stack v61-call-form"
    data-submit-once
    data-v61-call-form
    data-call-tenant="{{ app(\App\Domain\Tenancy\TenantContext::class)->id() }}"
    data-call-user="{{ auth()->id() ?? '' }}"
    data-call-lead="{{ $lead->public_id }}"
    data-call-drawer-url="{{ route('workspace.leads.call.drawer', ['lead' => $lead->public_id, 'from' => $fromPage ?? 'detail']) }}"
    @if(in_array($fromPage ?? '', ['followups', 'work', 'worked', 'dashboard', 'visits', 'boq', 'clients'], true)) data-panel-mutation @endif
    data-templates="{{ json_encode($presetTemplates, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}"
>
    @csrf
    <input type="hidden" name="form" value="call-outcome">
    <input type="hidden" name="from_page" value="{{ $fromPage ?? 'detail' }}">
    <input type="hidden" name="request_key" value="{{ old('request_key', (string) \Illuminate\Support\Str::uuid()) }}">
    <input type="hidden" name="connection" value="{{ old('connection', 'Connected') }}" data-call-connection-input>
    <input type="hidden" name="disposition" value="{{ old('disposition', 'Interested') }}" data-call-disposition-input>
    <input type="hidden" name="follow_up_preset" value="{{ old('follow_up_preset', $defaultFollowUp) }}" data-call-followup-input>

    <div class="v61-call-lead-banner">
        <div class="v61-call-lead-meta">
            <span class="v61-call-avatar" aria-hidden="true">{{ $leadInitials }}</span>
            <div>
                <div class="v61-call-lead-title">
                    <strong>{{ $lead->name }}</strong>
                    <span class="v61-attempt-pill">Attempt #{{ $attemptNum }}</span>
                </div>
                <span class="v61-call-phone">{{ $lead->phone ?: 'Manual call log' }}</span>
            </div>
        </div>
        @if($lead->phone)
            <a class="button button-primary v61-dial-btn" href="tel:{{ $lead->phone }}"><x-icon name="phone" />Dial now</a>
        @endif
    </div>

    @if($prevCount > 0 && $lastAttempt)
        @php
            $lastTone = match ($lastAttempt->status) {
                'picked' => 'is-complete',
                'follow_up' => 'is-pending',
                'rejected' => 'is-overdue',
                default => 'is-not-picked',
            };
        @endphp
        <details class="v61-prev-calls">
            <summary class="v61-prev-calls-summary">
                <span>Previous calls ({{ $prevCount }})</span>
                <span class="ld-vtip-badge {{ $lastTone }}">Last: {{ $lastAttempt->chip_label }}</span>
            </summary>
            <div class="ld-vtip-list v61-prev-calls-list">
                @foreach($previousAttempts as $att)
                    @php
                        $attTone = match ($att->status) {
                            'picked' => 'is-complete',
                            'follow_up' => 'is-pending',
                            'rejected' => 'is-overdue',
                            default => 'is-not-picked',
                        };
                    @endphp
                    <div class="ld-vtip-item">
                        <div class="ld-vtip-copy">
                            <strong>{{ $att->ordinal }} · {{ $att->detail_label }}</strong>
                            <small>{{ $att->at_ist }}</small>
                            @if(! empty($att->remark))
                                <small class="ld-vtip-remark">“{{ \Illuminate\Support\Str::limit($att->remark, 95) }}”</small>
                            @endif
                        </div>
                        <span class="ld-vtip-badge {{ $attTone }}">{{ $att->chip_label }}</span>
                    </div>
                @endforeach
            </div>
        </details>
    @endif

    <section class="lead-call-section stack v61-clean-card">
        <span class="v61-step-label">1. Call status</span>
        <div class="v61-conn-tabs v61-conn-tabs-full" role="tablist" aria-label="Call connection">
            @foreach(['Connected' => 'Picked', 'Not connected' => 'Not Picked'] as $conn => $connLabel)
                <button
                    type="button"
                    role="tab"
                    class="v61-conn-tab {{ $conn === 'Connected' ? 'is-active' : '' }}"
                    aria-selected="{{ $conn === 'Connected' ? 'true' : 'false' }}"
                    data-call-conn="{{ $conn }}"
                >
                    <span class="v61-conn-dot" data-tone="{{ $conn === 'Connected' ? 'green' : 'red' }}" aria-hidden="true"></span>
                    {{ $connLabel }}
                </button>
            @endforeach
        </div>

        @foreach(LeadActivityController::V61_OUTCOMES as $connGroup => $outcomes)
            <div class="chip-options v61-outcome-chips" data-call-group="{{ $connGroup }}" @if($connGroup !== 'Connected') hidden @endif>
                @foreach($outcomes as $outcomeLabel => $outcomeKind)
                    @php $isDefaultSelected = $connGroup === 'Connected' && $outcomeLabel === 'Interested'; @endphp
                    <button
                        type="button"
                        class="chip v61-outcome-chip {{ $isDefaultSelected ? 'is-selected' : '' }}"
                        data-call-outcome="{{ $outcomeLabel }}"
                        data-call-kind="{{ $outcomeKind }}"
                        aria-pressed="{{ $isDefaultSelected ? 'true' : 'false' }}"
                    >
                        <span class="v61-chip-check" @if(! $isDefaultSelected) hidden @endif aria-hidden="true"><x-icon name="check" class="icon-inline" /></span>
                        {{ $outcomeLabel }}
                    </button>
                @endforeach
            </div>
        @endforeach

        <p class="v61-call-notice" role="status" data-call-notice hidden>Lead will be marked Lost / Closed</p>
        @error('disposition')<p class="field-error">{{ $message }}</p>@enderror
    </section>

    <section class="lead-call-section stack v61-clean-card" data-call-followup-section>
        <span class="v61-step-label">2. Next follow-up</span>
        <div class="chip-options v61-outcome-chips">
            @foreach($followPresets as $fKey => $fLabel)
                <button
                    type="button"
                    class="chip v61-outcome-chip {{ $fKey === $defaultFollowUp ? 'is-selected' : '' }}"
                    data-call-followup="{{ $fKey }}"
                    aria-pressed="{{ $fKey === $defaultFollowUp ? 'true' : 'false' }}"
                >
                    <span class="v61-chip-check" @if($fKey !== $defaultFollowUp) hidden @endif aria-hidden="true"><x-icon name="check" class="icon-inline" /></span>
                    {{ $fLabel }}
                </button>
                @if($fKey === '1h')
                    <button
                        type="button"
                        class="chip v61-outcome-chip mobile-only-item"
                        data-call-followup-evening
                        aria-pressed="false"
                    >
                        Evening
                    </button>
                @endif
            @endforeach
        </div>
        <div class="field" data-call-followup-custom hidden>
            <label for="{{ $formDomId }}-follow-custom">Choose date &amp; time (IST)</label>
            <x-date-time-input :id="$formDomId.'-follow-custom'" name="follow_up_custom" earliest="now" :value="old('form') === 'call-outcome' ? old('follow_up_custom') : ''" data-call-followup-dt />
            @error('follow_up_custom')<p class="field-error">{{ $message }}</p>@enderror
        </div>
        {{-- When the follow-up will be due, so a choice moved into office time is not a surprise. --}}
        <p class="v61-follow-hint" data-call-followup-hint aria-live="polite"></p>
    </section>

    <section class="lead-call-section field v61-clean-card">
        <label class="v61-step-label" for="{{ $formDomId }}-notes">3. Call remark <span data-call-notes-req>*</span></label>
        <textarea
            id="{{ $formDomId }}-notes"
            name="notes"
            rows="2"
            maxlength="4000"
            placeholder="Write short call summary (e.g. asked to call in 2 hours, discussed 3BHK scope)…"
            data-call-notes
            required
        >{{ old('form') === 'call-outcome' ? old('notes') : '' }}</textarea>
        @error('notes')<p class="field-error">{{ $message }}</p>@enderror
    </section>

    <section class="lead-call-section stack v61-clean-card v61-optional-card">
        <span class="v61-step-label is-muted">Optional actions</span>

        @php
            $callLeadIntake = json_decode((string) ($lead->intake ?? '{}'), true) ?: [];
            $callDefaultVisitLoc = trim((string) ($callLeadIntake['property_address'] ?? $callLeadIntake['city'] ?? ''));
            $callDefaultVisitIst = \Carbon\CarbonImmutable::now('Asia/Kolkata')->addDay()->setTime(11, 0)->format('Y-m-d\TH:i');
            $callMembers = $assignees ?? app(\App\Domain\Crm\LeadWork::class)->members()->get();
            $callSelfMemberRef = $currentMemberPublicId ?? request()->attributes->get('membership')?->membership_public_id;
            $callOwnerMemberRef = $assignedMember->public_id ?? null;
            $callVisitAssignees = \App\Support\TaskAssignees::options($callMembers, 'site_visit', $callSelfMemberRef, $callOwnerMemberRef);
            $callVisitBlocker = app(\App\Domain\Crm\LeadWork::class)->visitBookingBlocker($lead);
            $callBoqRequest = app(\App\Domain\Crm\BoqRequests::class)->stateOf($lead);
        @endphp

        <div class="stack v61-opt-block" data-call-visit-section>
            @error('schedule_site_visit')<p class="field-error">{{ $message }}</p>@enderror
            @error('no_site_visit')<p class="field-error">{{ $message }}</p>@enderror
            @if($callVisitBlocker !== null)
                {{-- No visit can be booked for this lead right now, so the visit choices are not offered. --}}
                <p class="muted" data-call-visit-blocked>{{ $callVisitBlocker }}</p>
            @else
            <div class="v61-visit-choice-row">
                <label class="v61-visit-choice">
                    <input type="checkbox" name="schedule_site_visit" value="1" data-call-visit-toggle @checked(old('form') === 'call-outcome' && old('schedule_site_visit'))>
                    <span>Site visit required</span>
                </label>
                <label class="v61-visit-choice">
                    <input type="checkbox" name="no_site_visit" value="1" data-call-skip-visit @checked(old('form') === 'call-outcome' && old('no_site_visit'))>
                    <span>Site visit not required</span>
                </label>
            </div>

            <div class="v61-visit-subcard" data-call-visit-fields hidden>
                <div class="v61-visit-subcard-head">
                    <strong>Schedule site visit</strong>
                    <small>Unassigned · Site Visitor Lead assigns in Site Visits</small>
                </div>
                <div class="v61-visit-grid">
                    <div class="field">
                        <label for="{{ $formDomId }}-visit-dt">Date &amp; time (IST) *</label>
                        <x-date-time-input :id="$formDomId.'-visit-dt'" name="visit_starts_at" earliest="today" :value="old('form') === 'call-outcome' ? old('visit_starts_at', $callDefaultVisitIst) : $callDefaultVisitIst" data-call-visit-dt />
                    </div>
                    <label class="field">Visit purpose (optional)
                        <input type="text" name="visit_title" maxlength="150" value="{{ old('form') === 'call-outcome' ? old('visit_title') : '' }}" placeholder="e.g. Site measurement &amp; brief" data-call-visit-title>
                    </label>
                </div>
                <label class="field">Property location *
                    <input type="text" name="visit_location" maxlength="255" value="{{ old('form') === 'call-outcome' ? old('visit_location', $callDefaultVisitLoc) : $callDefaultVisitLoc }}" placeholder="Flat / House no, area, city" data-call-visit-loc>
                </label>
                @include('workspace.leads.site-pin-hint')
                <label class="field">Visit notes (optional)
                    <textarea name="visit_notes" rows="2" maxlength="4000" placeholder="Gate instructions, samples to carry, client preferences…" data-call-visit-notes>{{ old('form') === 'call-outcome' ? old('visit_notes') : '' }}</textarea>
                </label>
                @error('visit_starts_at')<p class="field-error">{{ $message }}</p>@enderror
                @error('visit_location')<p class="field-error">{{ $message }}</p>@enderror
            </div>
            @endif
        </div>

        {{-- The third choice after a call: the client confirmed the BOQ, so saving the call turns BOQ on. --}}
        <div class="stack v61-opt-block" data-call-boq-section>
            @error('boq_confirmed')<p class="field-error">{{ $message }}</p>@enderror
            @if($callBoqRequest->open !== null)
                <p class="muted" data-call-boq-sent>BOQ is already on{{ $callBoqRequest->open->requested_by_name ? ' (turned on by '.$callBoqRequest->open->requested_by_name.')' : '' }}.</p>
            @elseif($callBoqRequest->blocker !== null)
                <p class="muted" data-call-boq-blocked>BOQ: {{ $callBoqRequest->blocker }}</p>
            @else
                <label class="v61-visit-choice">
                    <input type="checkbox" name="boq_confirmed" value="1" data-call-boq-toggle @checked(old('form') === 'call-outcome' && old('boq_confirmed'))>
                    <span>Client confirmed the BOQ</span>
                </label>
                <small class="muted" data-call-boq-hint hidden>Saving this call turns BOQ on. The call remark is what the BOQ team reads.</small>
            @endif
        </div>

        <div class="stack v61-opt-block" data-call-q-section>
            <label class="row v61-call-check">
                <input type="checkbox" data-call-q-toggle>
                <span data-call-q-toggle-label>Send client questionnaire after saving</span>
            </label>
            <input type="hidden" name="prepare_questionnaire" value="0" data-call-prepare-hidden>
            <input type="hidden" name="record_internal_feedback" value="0" data-call-internal-hidden>

            <div class="stack v61-opt-expand" data-call-q-body hidden>
                <div class="v61-call-section-head">
                    <div>
                        <strong data-call-q-heading>High interest questionnaire</strong>
                        <p class="muted v61-opt-hint" data-call-q-hint>Select a prebuilt form or create a new one directly here.</p>
                    </div>
                    <x-button type="button" class="button-small" data-call-create-form>+ Create form</x-button>
                </div>

                <label class="field">Template
                    <select data-call-form-select></select>
                </label>

                <div class="card stack v61-inline-builder" data-call-builder>
                    <div class="v61-call-section-head">
                        <div>
                            <strong data-call-builder-heading>Customize selected template</strong>
                            <p class="muted v61-opt-hint" data-call-builder-sub>Changes apply only to this lead; original template stays unchanged.</p>
                        </div>
                        <span class="pill" data-call-field-count>10 fields</span>
                    </div>

                    <label class="field">Form title *
                        <input type="text" name="custom_form_title" maxlength="150" placeholder="Enter questionnaire title" data-call-form-title>
                    </label>

                    <textarea name="definition" data-call-definition hidden></textarea>

                    <div class="stack" data-call-q-rows></div>

                    <template data-call-q-row-tpl>
                        <fieldset class="lead-question-row v61-q-row" data-call-q-row>
                            <div class="v61-call-section-head">
                                <strong data-q-num>Question 1</strong>
                                <x-button type="button" data-q-remove>Remove</x-button>
                            </div>
                            <label class="field">Question
                                <input type="text" maxlength="100" data-q-label placeholder="e.g. Project area (sq.ft)">
                            </label>
                            <div class="form-grid">
                                <label class="field">Answer type
                                    <select data-q-type>
                                        <option value="text">Short text</option>
                                        <option value="location">Address + Google Map</option>
                                        <option value="textarea">Long text</option>
                                        <option value="number">Number</option>
                                        <option value="date">Date</option>
                                        <option value="select">Dropdown</option>
                                    </select>
                                </label>
                                <label class="row v61-q-req">
                                    <input type="checkbox" data-q-required>
                                    <span>Required</span>
                                </label>
                            </div>
                            <label class="field" data-q-options-wrap hidden>Dropdown options (separate with |)
                                <input type="text" maxlength="800" data-q-options placeholder="Residential|Commercial|Hospitality|Other">
                            </label>
                        </fieldset>
                    </template>

                    <div class="row">
                        <x-button type="button" data-call-q-add><x-icon name="add" />Add field</x-button>
                        <x-button type="button" data-call-q-reset>Reset to template</x-button>
                        <x-button type="button" data-call-q-preview-btn>Preview form</x-button>
                    </div>

                    <div class="card stack v61-q-preview" data-call-q-preview hidden></div>
                </div>

                <div class="card stack" data-call-internal-box hidden>
                    <strong>Internal rejection answers</strong>
                    <div class="stack" data-call-internal-fields></div>
                </div>
            </div>
            @error('definition')<p class="field-error">{{ $message }}</p>@enderror
            @error('internal_answers')<p class="field-error">{{ $message }}</p>@enderror
        </div>
    </section>

    <div class="row v61-call-footer">
        <x-button type="button" data-dialog-close>Cancel</x-button>
        <x-button type="button" data-call-discard-draft hidden>Discard draft</x-button>
        <x-button primary type="submit" data-call-submit>Save call log</x-button>
    </div>
</form>
