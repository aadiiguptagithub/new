@php
    // Only the people the save will accept: see App\Support\TaskAssignees.
    $scheduleAssignees = \App\Support\TaskAssignees::options($assignees, $kind, $currentMemberPublicId ?? null, $assignedMember->public_id ?? null);
@endphp
<x-drawer :id="$drawer" :title="$title" :description="$lead->name" :initial-open="$initialOpen ?? false" class="lead-form-drawer">
    <form id="{{ $drawer }}-form" action="{{ route('workspace.leads.tasks.store', $lead->public_id) }}" method="post" class="stack" data-submit-once>
        @csrf
        <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
        <input type="hidden" name="kind" value="{{ $kind }}">
        <input type="hidden" name="tz" value="Asia/Kolkata">
        <x-input :id="$drawer.'-date'" name="starts_at" label="Date & time (IST)" type="datetime-local" :value="old('starts_at', $defaultStartsAt ?? '')" data-dtp-earliest="today" required />
        @if($kind === 'site_visit')
            <x-input :id="$drawer.'-title'" name="title" label="Visit purpose (optional)" :value="old('title', '')" maxlength="150" placeholder="e.g. Initial site measurement & brief" />
            <x-input :id="$drawer.'-location'" name="location" label="Property location" :value="old('location', $defaultLocation ?? '')" maxlength="255" placeholder="Flat / House no, society, area, city" required />
            @include('workspace.leads.site-pin-hint')
            <p class="muted sv-unassigned-note">Visit will be scheduled as <strong>Unassigned</strong>. Site Visitor Lead assigns a Site Visitor from the Site Visits table.</p>
        @else
            <x-lead-select :id="$drawer.'-assignee'" name="assignee" label="Assignee" required>
                @if($scheduleAssignees->count() !== 1)<option value="">Select teammate</option>@endif
                @foreach($scheduleAssignees as $member)<option value="{{ $member->public_id }}">{{ $member->name }}</option>@endforeach
            </x-lead-select>
        @endif
        <div class="field">
            <label for="{{ $drawer }}-notes">Notes</label>
            <textarea id="{{ $drawer }}-notes" name="notes" maxlength="4000" rows="3">{{ $defaultNotes ?? '' }}</textarea>
        </div>
    </form>
    <x-slot:footer>
        @if($kind === 'follow_up')
            <a class="button" href="{{ route('workspace.follow-ups.index', ['new_task' => 1, 'schedule_for' => $lead->url_reference ?? $lead->public_id]) }}">More scheduling options</a>
        @endif
        <x-button type="button" data-dialog-close>Cancel</x-button>
        <x-button :form="$drawer.'-form'" primary>{{ $kind === 'site_visit' ? 'Save visit' : 'Schedule' }}</x-button>
    </x-slot:footer>
</x-drawer>