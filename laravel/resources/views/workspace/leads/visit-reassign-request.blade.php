{{-- The assigned visitor asks whoever assigns visits for a substitute, before the visit is started. --}}
@php
    $requestEditor = 'visit-'.$task->public_id;
    $requestError = \App\Support\VisitFormErrors::for('reassign', $errors);
    $requestPending = ($showRequestState ?? false) && ($task->reassign_request_state ?? null) === 'pending';
    $requestDeclined = ($showRequestState ?? false) && ($task->reassign_request_state ?? null) === 'declined';
@endphp
<section class="v61-clean-card v61-optional-card stack" id="{{ $requestEditor }}-reassign-request" aria-label="Request admin to reassign visitor">
    <strong class="v61-step-label">Unavailable for this visit? Request Admin to reassign</strong>
    @if($requestPending)
        <small class="muted" role="status" data-visit-reassign-state="pending">Request sent{{ ! empty($task->reassign_requested_to_name) ? ' · suggested: '.$task->reassign_requested_to_name : '' }}. Waiting for approval; this visit stays with you until then. Send again to change the request.</small>
    @elseif($requestDeclined)
        <small class="muted" role="status" data-visit-reassign-state="declined">Your last request was declined. This visit stays with you.</small>
    @endif
    @if($requestError)<p class="field-error" role="alert" data-visit-form-error="reassign">{{ $requestError }}</p>@endif
    <form method="post" action="{{ route('workspace.site-visits.reassign.request', [$task->lead_public_id, $task->public_id]) }}" class="stack" data-submit-once>
        @csrf
        <input type="hidden" name="visit_form" value="reassign">
        <input type="hidden" name="return_to" value="{{ $returnTarget ?? 'visits' }}">
        <div class="form-grid">
            <x-lead-select :id="$requestEditor.'-req-to'" name="requested_assignee" label="Suggested substitute (optional)">
                <option value="">Any available team member</option>
                @foreach(($memberOptions ?? collect()) as $member)
                    @if(($task->assignee_public_id ?? '') !== $member->public_id)
                        <option value="{{ $member->public_id }}" @selected(($task->reassign_requested_to_public_id ?? '') === $member->public_id)>{{ $member->name }}</option>
                    @endif
                @endforeach
            </x-lead-select>
            <div class="field">
                <label for="{{ $requestEditor }}-req-reason">Reason for Admin <span aria-hidden="true">*</span></label>
                <input id="{{ $requestEditor }}-req-reason" name="reason" value="{{ $requestError ? old('reason') : ($task->reassign_request_reason ?? '') }}" minlength="3" maxlength="255" placeholder="e.g. Unavailable on visit day — assign someone on my behalf" required>
            </div>
        </div>
        <div class="row">
            <x-button type="submit">Send request to Admin</x-button>
        </div>
    </form>
</section>
