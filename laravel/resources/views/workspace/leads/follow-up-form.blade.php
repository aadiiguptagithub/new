@php
    $editingFollowUp = old('work_form') === 'lead-follow-up';
    // A follow-up is a reminder only; a site visit is scheduled from the Site visits card.
    $types = ['lead_follow_up' => 'Follow-up', 'call' => 'Call', 'whatsapp' => 'WhatsApp', 'other' => 'Task'];
    // Only the people the save will accept: see App\Support\TaskAssignees.
    $followUpAssignees = \App\Support\TaskAssignees::options($assignees, 'follow_up', $currentMemberPublicId ?? null, $assignedMember->public_id ?? null);
    $defaultAssignee = $followUpAssignees->firstWhere('id', $lead->assignee_id)?->public_id ?? ($currentMemberPublicId ?? '');
@endphp
<form id="lead-follow-up-form" class="ld-inline-follow-up stack" method="post" action="{{ route('workspace.follow-ups.store') }}" data-panel-mutation data-work-schedule-form data-submit-once>
    @csrf
    <input type="hidden" name="work_form" value="lead-follow-up">
    <input type="hidden" name="lead" value="{{ $lead->public_id }}">
    <input type="hidden" name="tz" value="Asia/Kolkata">
    @isset($returnTo)<input type="hidden" name="return_to" value="{{ $returnTo }}">@endisset
    <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
    <div class="ld-inline-follow-up-grid">
        <x-lead-select id="lead-follow-up-type" name="task_type" label="Type" required>
            @foreach($types as $key => $label)
                <option value="{{ $key }}" @selected($editingFollowUp && old('task_type') === $key)>{{ $label }}</option>
            @endforeach
        </x-lead-select>
        <div class="field">
            <label for="lead-follow-up-title">What to do <span class="muted">(optional)</span></label>
            <input id="lead-follow-up-title" name="title" maxlength="150" value="{{ $editingFollowUp ? old('title') : '' }}" placeholder="e.g. Share the revised estimate">
        </div>
    </div>
    @include('workspace.live.follow-up-presets')
    <div class="ld-inline-follow-up-grid">
        <div class="field">
            <label for="lead-follow-up-due">Due (IST)</label>
            <input id="lead-follow-up-due" type="datetime-local" name="starts_at" value="{{ $editingFollowUp ? old('starts_at') : '' }}" data-dtp-earliest="today" required>
        </div>
        <x-lead-select id="lead-follow-up-assignee" name="assignee" label="Assignee" required>
            <option value="">Choose staff</option>
            @foreach($followUpAssignees as $member)
                <option value="{{ $member->public_id }}" @selected(($editingFollowUp ? old('assignee') : $defaultAssignee) === $member->public_id)>{{ $member->name }}</option>
            @endforeach
        </x-lead-select>
    </div>
    @if($editingFollowUp && $errors->any())
        <ul class="field-error" role="alert">
            @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    @endif
    <div class="row ld-inline-follow-up-actions">
        <x-button type="reset">Clear</x-button>
        <x-button primary>Save follow-up</x-button>
    </div>
</form>
