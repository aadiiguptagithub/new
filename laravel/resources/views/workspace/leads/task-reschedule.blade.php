@php
    $fieldPrefix = 'reschedule-'.$task->public_id;
    $taskIstValue = \Carbon\CarbonImmutable::parse((string) $task->starts_at, 'UTC')->setTimezone('Asia/Kolkata')->format('Y-m-d\TH:i');
@endphp
<form method="post" action="{{ route('workspace.leads.tasks.reschedule', [$task->lead_public_id, $task->public_id]) }}" class="stack">
    @csrf @method('PATCH')
    <input type="hidden" name="tz" value="Asia/Kolkata">
    @isset($returnTo)<input type="hidden" name="return_to" value="{{ $returnTo }}">@endisset
    <x-input :id="$fieldPrefix.'-date'" name="starts_at" type="datetime-local" label="Date & time (IST)" :value="$taskIstValue" data-dtp-earliest="today" required />
    @if(isset($assignees))
        <x-lead-select :id="$fieldPrefix.'-assignee'" name="assignee" label="Assignee" required>
            {{-- Only the people the save will accept: see App\Support\TaskAssignees. --}}
            @foreach(\App\Support\TaskAssignees::options($assignees, $task->kind, $currentMemberPublicId ?? null, $assignedMember->public_id ?? null, $task->assignee_public_id ?? null) as $member)
                <option value="{{ $member->public_id }}" @selected(($task->assignee_public_id ?? null) === $member->public_id)>{{ $member->name }}</option>
            @endforeach
        </x-lead-select>
    @endif
    @if($task->kind === 'site_visit')
        <x-input :id="$fieldPrefix.'-location'" name="location" label="Property location" :value="$task->location ?? ''" maxlength="255" required />
    @endif
    <div class="field">
        <label for="{{ $fieldPrefix }}-notes">Notes</label>
        <textarea id="{{ $fieldPrefix }}-notes" name="notes" maxlength="4000" rows="2">{{ $task->notes ?? '' }}</textarea>
    </div>
    <x-button primary>Save schedule</x-button>
</form>