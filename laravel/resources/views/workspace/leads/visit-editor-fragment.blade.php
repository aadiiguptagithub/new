@use('Carbon\CarbonImmutable')
@use('Illuminate\Support\Str')
@php
    $editor = 'visit-'.$task->public_id;
    $editable = $task->state === 'open' && empty($task->visit_started_at);
    $filesEditable = empty($task->visit_submitted_at);
    $reopen = $reopen ?? false;
    $returnTarget = $returnTo ?? 'visits';
    $visitIst = CarbonImmutable::parse($task->starts_at, 'UTC')->setTimezone($visitTimezone);
    $visitDate = $visitIst->format('Y-m-d\TH:i');
    $rescheduleCount = (int) ($task->reschedule_count ?? 0);
    $prevIst = ! empty($task->previous_starts_at)
        ? CarbonImmutable::parse((string) $task->previous_starts_at, 'UTC')->setTimezone($visitTimezone)
        : null;
    $memberOptions = $assignees ?? collect();
    $canAssign = $canAssignVisit ?? false;
    $hasPendingReq = ($task->reassign_request_state ?? null) === 'pending';
    $savedVisitStatus = ! empty($task->visit_status_public_id) ? $task->visit_status_public_id : $task->state;
    $chosenVisitStatus = $reopen ? old('state', $savedVisitStatus) : $savedVisitStatus;
@endphp
<div class="stack">
    <div class="sv-editor-banner">
        <div class="sv-editor-banner-main">
            <div class="ld-identity-line">
                <strong>{{ $task->lead_name }}</strong>
                @if(! empty($task->title))
                    <span class="ld-source-badge">{{ $task->title }}</span>
                @endif
                @php $leadOwnerLabel = $task->lead_owner_name ?? $task->on_behalf_name ?? null; @endphp
                @if(! empty($leadOwnerLabel))
                    <span class="sv-behalf-badge">Lead owner: {{ $leadOwnerLabel }}</span>
                @endif
                @if($rescheduleCount > 0)
                    <span class="sv-resched-badge" title="Rescheduled {{ $rescheduleCount }} {{ Str::plural('time', $rescheduleCount) }}"><x-icon name="refresh" class="icon-inline" /> Rescheduled {{ $rescheduleCount }}×</span>
                @endif
            </div>
            <small class="muted">
                Current slot: <strong>{{ $visitIst->format('D, d M Y · g:i a') }} IST</strong>
                @if(! empty($task->assignee)) · Visitor: {{ $task->assignee }} @endif
                @if(! empty($task->lead_owner_name)) · Lead owner: {{ $task->lead_owner_name }} @endif
            </small>
            @if($prevIst)
                <small class="sv-prev-slot">
                    Previous slot: {{ $prevIst->format('d M Y, g:i a') }} IST
                    @if(! empty($task->reschedule_reason)) · “{{ $task->reschedule_reason }}” @endif
                </small>
            @endif
        </div>
    </div>



    @if($editable && $hasPendingReq)
        <section class="sv-req-banner stack" aria-label="Visitor reassignment request">
            <div>
                <strong>Reassignment requested{{ ! empty($task->reassign_requested_by_name) ? ' by '.$task->reassign_requested_by_name : '' }}</strong>
                <p class="muted v61-opt-hint">
                    Suggested visitor: <strong>{{ $task->reassign_requested_to_name ?? 'Any available team member' }}</strong>
                    @if(! empty($task->reassign_request_reason)) · Reason: “{{ $task->reassign_request_reason }}” @endif
                </p>
            </div>
            @if($canAssign)
                <form method="post" action="{{ route('workspace.site-visits.reassign.review', [$task->lead_public_id, $task->public_id]) }}" class="stack" data-submit-once>
                    @csrf
                    <input type="hidden" name="return_to" value="{{ $returnTarget }}">
                    <div class="form-grid">
                        <x-lead-select :id="$editor.'-approve-assignee'" name="assignee" label="Assign substitute visitor">
                            @foreach($memberOptions as $member)
                                <option value="{{ $member->public_id }}" @selected(($task->reassign_requested_to_public_id ?? $task->assignee_public_id ?? '') === $member->public_id)>{{ $member->name }}</option>
                            @endforeach
                        </x-lead-select>
                        <div class="row sv-req-actions">
                            <button type="submit" name="decision" value="approve" class="button button-primary">Approve &amp; assign</button>
                            <button type="submit" name="decision" value="decline" class="button">Decline</button>
                        </div>
                    </div>
                </form>
            @else
                <small class="muted">Waiting for workspace admin approval.</small>
            @endif
        </section>
    @endif

    <form id="{{ $editor }}-form" method="post" action="{{ route('workspace.site-visits.update', [$task->lead_public_id, $task->public_id]) }}" class="visit-editor-form" data-submit-once data-visit-schedule-form>
        @csrf @method('PATCH')
        <input type="hidden" name="visit_editor" value="{{ $editor }}">
        <input type="hidden" name="return_to" value="{{ $returnTarget }}">
        {{-- A refusal that belongs to no field below (visitor not allowed, visit already started...) is printed here. --}}
        @if($reopen && $errors->any() && ! $errors->hasAny(['starts_at', 'location', 'notes', 'state']))<p role="alert" class="field-error">{{ $errors->first() }}</p>@endif

        <div class="field">
            <label for="{{ $editor }}-time">Visit date &amp; time (IST) <span aria-hidden="true">*</span></label>
            @if($editable)
                <div class="sv-preset-row" aria-label="Quick reschedule presets">
                    <button type="button" class="sv-preset-chip" data-visit-preset="tomorrow">Tomorrow 11 AM</button>
                    <button type="button" class="sv-preset-chip" data-visit-preset="plus2">+2 Days</button>
                    <button type="button" class="sv-preset-chip" data-visit-preset="saturday">This Saturday</button>
                    <button type="button" class="sv-preset-chip" data-visit-preset="nextweek">Next Week</button>
                </div>
            @endif
            <input id="{{ $editor }}-time" name="starts_at" type="datetime-local" value="{{ $reopen ? old('starts_at', $visitDate) : $visitDate }}" data-visit-datetime data-dtp-earliest="today" required @disabled(! $editable)>
            @if($reopen && $errors->has('starts_at'))<p role="alert" class="field-error">{{ $errors->first('starts_at') }}</p>@endif
        </div>

        <div class="form-grid">
            <div class="field">
                <label for="{{ $editor }}-title">Visit label / purpose</label>
                <input id="{{ $editor }}-title" name="title" value="{{ $reopen ? old('title', $task->title ?? '') : ($task->title ?? '') }}" maxlength="150" placeholder="e.g. Site visit #1 · Measurement" @disabled(! $editable)>
            </div>
            @if($canAssign)
                @if($memberOptions->isNotEmpty())
                    <x-lead-select :id="$editor.'-assignee'" name="assignee" label="Assigned Site Visitor" :disabled="! $editable">
                        <option value="">-- Select Site Visitor --</option>
                        @foreach($memberOptions as $member)
                            <option value="{{ $member->public_id }}" @selected(($reopen ? old('assignee', $task->assignee_public_id ?? '') : ($task->assignee_public_id ?? '')) === $member->public_id)>{{ $member->name }}</option>
                        @endforeach
                    </x-lead-select>
                @else
                    <div class="field">
                        <label>Assigned Site Visitor</label>
                        <input type="text" value="No active Site Visitor members — add in Team & Roles" disabled>
                    </div>
                @endif
            @else
                <div class="field">
                    <label>Assigned Site Visitor (Site Visitor Lead managed)</label>
                    <input type="text" value="{{ $task->assignee ?? 'Unassigned' }}" disabled>
                </div>
            @endif
        </div>

        @if(false && $editable && $canAssign && $memberOptions->count() > 1)
            <x-lead-select :id="$editor.'-behalf'" name="on_behalf_of" label="Visiting on behalf of (when lead owner / primary visitor is unavailable)">
                <option value="">— Auto (Lead owner if substitute assigned, otherwise direct) —</option>
                @foreach($memberOptions as $member)
                    <option value="{{ $member->public_id }}" @selected(($task->on_behalf_public_id ?? '') === $member->public_id)>On behalf of {{ $member->name }}</option>
                @endforeach
            </x-lead-select>
        @endif

        <div class="field">
            <label for="{{ $editor }}-location">Site address</label>
            <input id="{{ $editor }}-location" name="location" type="text" value="{{ $reopen ? old('location', $task->location) : $task->location }}" maxlength="255" placeholder="Enter site address, apartment, or locality…" @disabled(! $editable)>
            @if($editable)@include('workspace.leads.site-pin-hint')@endif
            @if($reopen && $errors->has('location'))<p role="alert" class="field-error">{{ $errors->first('location') }}</p>@endif
        </div>

        @if($editable)
            <div class="field">
                <label for="{{ $editor }}-reason">Reschedule note / reason (optional)</label>
                <input id="{{ $editor }}-reason" name="reschedule_reason" value="{{ $reopen ? old('reschedule_reason', $task->reschedule_reason ?? '') : '' }}" maxlength="255" placeholder="e.g. Client shifted appointment to weekend afternoon">
            </div>
        @endif

        <div class="field">
            <label for="{{ $editor }}-notes">Visit notes &amp; brief</label>
            <textarea id="{{ $editor }}-notes" name="notes" maxlength="4000" rows="2" placeholder="Floor plan notes, room dimensions to verify, client preferences…" @disabled(! $editable)>{{ $reopen ? old('notes', $task->notes) : $task->notes }}</textarea>
            @if($reopen && $errors->has('notes'))<p role="alert" class="field-error">{{ $errors->first('notes') }}</p>@endif
        </div>

        <x-lead-select :id="$editor.'-status'" name="state" label="Visit status" :disabled="! $editable" required :error="$reopen ? $errors->first('state') : null">
            @foreach(\App\Domain\Crm\SiteVisitStatuses::STATES as $value => $label)
                @continue($value === 'complete' && $editable)
                <option value="{{ $value }}" @selected($chosenVisitStatus === $value)>{{ $label }}</option>
            @endforeach
            @if(collect($customVisitStatuses ?? [])->isNotEmpty())
                <optgroup label="Your statuses">
                    @foreach($customVisitStatuses as $customStatus)
                        @continue($customStatus->counts_as === 'complete' && $editable)
                        <option value="{{ $customStatus->public_id }}" @selected($chosenVisitStatus === $customStatus->public_id)>{{ $customStatus->name }} ({{ \App\Domain\Crm\SiteVisitStatuses::STATES[$customStatus->counts_as] ?? $customStatus->counts_as }})</option>
                    @endforeach
                </optgroup>
            @endif
        </x-lead-select>
    </form>

    @if($editable && ! $canAssign)
        @include('workspace.leads.visit-reassign-request', ['returnTarget' => $returnTarget, 'memberOptions' => $memberOptions])
    @endif

    @if(empty($hideInlineFooter))
        <div class="row drawer-inline-footer">
            <x-button type="button" data-dialog-close>{{ $editable ? 'Cancel' : 'Close' }}</x-button>
            @if($editable)<x-button :form="$editor.'-form'" primary>Save &amp; update visit</x-button>@endif
        </div>
    @endif
</div>
