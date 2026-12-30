{{-- Leads table · the follow-ups of one lead: what is planned now, a new time for it, done or cancelled, and one more.
     Needs $lead, $openFollowUps, $assignees, $currentMemberPublicId and $assignedMember. --}}
@use('App\Domain\Crm\LeadWork')
@use('App\Support\DisplayTime')
@use('App\Support\WorkScheduleClock')
@php
    $returnTo = 'leads';
    $today = WorkScheduleClock::current()->today;
@endphp
<p class="follow-up-lead"><strong>{{ $lead->name }}</strong>@if($lead->phone)<span class="muted">{{ $lead->phone }}</span>@endif</p>

@foreach($openFollowUps as $task)
    @php $overdue = \Carbon\CarbonImmutable::parse((string) $task->starts_at, 'UTC')->lt($today); @endphp
    <section class="follow-up-planned" data-follow-up="{{ $task->public_id }}">
        <div class="follow-up-planned-head">
            <span class="follow-up-planned-icon" aria-hidden="true"><x-icon name="clock" /></span>
            <div>
                <strong>{{ DisplayTime::format($task->starts_at, 'D, d M Y · g:i a', true) }}</strong>
                <small class="muted">{{ $task->title ?: (LeadWork::FOLLOW_UP_TYPES[$task->task_type] ?? 'Follow-up') }} · {{ $task->assignee ?? 'Unassigned' }}</small>
            </div>
            <x-badge :tone="$overdue ? 'danger' : 'success'">{{ $overdue ? 'Overdue' : 'Planned' }}</x-badge>
        </div>
        @if($task->notes)<p class="muted follow-up-planned-note">{{ $task->notes }}</p>@endif
        <form method="post" action="{{ route('workspace.leads.tasks.update', [$task->lead_public_id, $task->public_id]) }}" class="follow-up-planned-actions">
            @csrf @method('PATCH')
            <input type="hidden" name="return_to" value="{{ $returnTo }}">
            <button type="submit" class="button" name="state" value="complete"><x-icon name="check" />Mark done</button>
            <button type="submit" class="button" name="state" value="cancelled"><x-icon name="close" />Cancel follow-up</button>
        </form>
        <details class="follow-up-change" @if($loop->first) open @endif>
            <summary><x-icon name="edit" />Change date or person</summary>
            @include('workspace.leads.task-reschedule')
        </details>
    </section>
@endforeach

@if($openFollowUps->isEmpty())
    @if($lead->callback_at)
        <p class="muted">Callback noted on this lead: {{ DisplayTime::format($lead->callback_at, 'd M Y, g:i a', true) }}. Add a follow-up below to replace it.</p>
    @endif
    @include('workspace.leads.follow-up-form')
@else
    <details class="follow-up-change follow-up-another">
        <summary><x-icon name="add" />Add another follow-up</summary>
        @include('workspace.leads.follow-up-form')
    </details>
@endif
