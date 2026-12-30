@use('App\Domain\Crm\LeadWork')
@use('App\Domain\WhatsApp\WhatsAppModule')
@php
    $workPageTitle = 'Today’s Work';
    $hubRoute = route('workspace.follow-ups.index');
    $agenda = $hub && ($filters['view'] ?? 'list') === 'agenda';
    $agendaDate = null;
    // What can be scheduled here: reminders only. Site visits are listed on this page but made in the Site Visit module.
    $hubTypes = ['lead_follow_up' => 'Follow-up', 'call' => 'Call', 'whatsapp' => 'WhatsApp', 'other' => 'Task'];
    // What narrows the tabs. A member who only has their own tasks did not choose that, so it is not theirs to clear.
    $chosen = array_filter(['search' => $filters['search'] ?? null, 'task_type' => $filters['task_type'] ?? null, 'kind' => $filters['kind'] ?? null, 'scope' => $canViewAllLeads && ($filters['scope'] ?? '') === 'mine' ? 'mine' : null], filled(...));
@endphp
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => $hub ? 'Follow-ups & Tasks' : $workPageTitle, 'description' => 'Scheduled follow-ups and site visits across your workspace.'])
    @slot('pageActions')<x-button type="button" primary data-dialog-open="new-work-task"><x-icon name="add" />{{ $hub ? 'Schedule follow-up' : 'New task' }}</x-button>@endslot
    @if($hub)
        @include('workspace.live.follow-up-filters')
    @else
    <x-kpi-cards :items="[
        ['label' => 'Due today', 'value' => (int) $counts->today, 'note' => 'Scheduled for today', 'icon' => 'clock', 'href' => route('workspace.work.friendly', ['due' => 'today'])],
        ['label' => 'Overdue', 'value' => (int) $counts->overdue, 'note' => 'Needs follow-up attention', 'icon' => 'bell', 'tone' => ((int) $counts->overdue) > 0 ? 'danger' : null, 'href' => route('workspace.work.friendly', ['due' => 'overdue'])],
        ['label' => 'Upcoming', 'value' => (int) $counts->upcoming, 'note' => 'Future scheduled tasks', 'icon' => 'calendar', 'href' => route('workspace.work.friendly', ['due' => 'upcoming'])],
        ['label' => 'Completed', 'value' => (int) $counts->completed, 'note' => 'Finished tasks', 'icon' => 'check', 'href' => route('workspace.work.friendly', ['due' => 'completed'])],
    ]" />
    @endif
    <x-card :title="'Work schedule · '.$tasks->total()" :description="$today->format('d M Y').' · All clients & projects'" class="client-directory client-lead-directory work-schedule">
        @unless($hub)
            @if($chosen)
                <x-slot:actions><a class="button work-filter-clear" href="{{ route('workspace.work.friendly', ['due' => $filters['due']]) }}"><x-icon name="close" />Clear filters</a></x-slot:actions>
            @endif
            @include('workspace.live.work-filters')
        @endunless
        <div class="table-scroll" role="region" aria-label="Work schedule" tabindex="0" data-drag-scroll>
            <table class="client-table ld-pro-table work-table"><thead><tr><th scope="col" data-lead-col="lead">Lead &amp; contact</th><th scope="col">Scheduled for (IST)</th><th scope="col">Assigned to</th><th scope="col">Task</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead><tbody>
                @forelse($tasks as $task)
                    @php
                        $scheduled = \Carbon\CarbonImmutable::parse($task->starts_at, 'UTC')->setTimezone('Asia/Kolkata');
                        [$state, $tone] = match (true) {
                            $task->state === 'complete' => ['Completed', 'green'], $task->state === 'cancelled' => ['Cancelled', 'grey'],
                            $hub && $task->snoozed_until && $task->snoozed_until > $nowUtc->toDateTimeString() => ['Snoozed', 'grey'],
                            $scheduled->lt($today) => ['Overdue', 'red'], $scheduled->lt($endOfToday) => ['Today', 'green'], default => ['Upcoming', 'amber'],
                        };
                        $taskType = LeadWork::TASK_TYPES[$task->task_type] ?? ($task->kind === 'site_visit' ? 'Site visit' : 'Follow-up');
                        $taskLeadRef = $task->lead_url_reference ?? \App\Support\FriendlyUrl::id($task->lead_public_id, $task->lead_name);
                        $opensLead = $leadAccess->opens($task->lead_assignee_id);
                        $contactName = $task->client_name ?? $task->lead_name;
                    @endphp
                    @if($agenda && $agendaDate !== $scheduled->toDateString())
                        @php $agendaDate = $scheduled->toDateString(); @endphp
                        <tr class="follow-up-agenda-date"><th colspan="6" scope="row">{{ $scheduled->format('l, d M Y') }}</th></tr>
                    @endif
                    <tr class="ld-row">
                        <th scope="row" class="ld-lead-cell">
                            <div class="ld-person-wrap">
                                <div class="ld-person-body">
                                    <div class="ld-identity-line">
                                        <a class="ld-name-link" href="{{ route('workspace.leads.show', $taskLeadRef) }}"><strong>{{ $contactName }}</strong></a>
                                        <span class="ld-count-chip">{{ $taskType }}</span>
                                    </div>
                                    <div class="ld-contact-line">
                                        @if($task->lead_phone)<x-icon name="phone" class="ld-line-icon" /><span class="ld-phone-text">{{ $task->lead_phone }}</span>@endif
                                        @if($task->lead_phone && $task->lead_email)<span class="ld-dot-sep" aria-hidden="true">·</span>@endif
                                        @if($task->lead_email)<span class="ld-email-text" title="{{ $task->lead_email }}">{{ $task->lead_email }}</span>@endif
                                        @if(! $task->lead_phone && ! $task->lead_email)<span class="muted">No contact saved</span>@endif
                                    </div>
                                    @if($task->project_name)<small>{{ $task->project_name }}</small>@endif
                                </div>
                                <x-lead-quick-actions class="ld-hover-actions" :name="$contactName" :phone="$task->lead_phone" :whatsapp="WhatsAppModule::ofLead($task->lead_phone, $task->lead_whatsapp)"
                                    :lead="$opensLead ? $taskLeadRef : null" :from="$hub ? 'followups' : 'work'" />
                            </div>
                        </th>
                        <td>
                            <div class="sv-date-cell">
                                <span class="sv-date-tile" aria-hidden="true"><span>{{ strtoupper($scheduled->format('M')) }}</span><strong>{{ $scheduled->format('d') }}</strong></span>
                                <div class="ld-worked-cell"><strong class="ld-worked-ago">{{ $scheduled->format('D, d M Y') }}</strong><small>{{ $scheduled->format('g:i a') }} IST</small></div>
                            </div>
                        </td>
                        <td><span class="sv-visitor-pill {{ $task->assignee ? '' : 'sv-visitor-pill-unassigned' }}">{{ $task->assignee ?? 'Unassigned' }}</span></td>
                        <td>
                            <strong class="sv-visit-purpose">{{ $task->title ?: $taskType }}</strong>
                            @if($task->location)<span class="sv-location-line"><x-icon name="pin" /><span>{{ $task->location }}</span></span>@endif
                            @if($task->notes)<small class="work-note" title="{{ $task->notes }}">{{ $task->notes }}</small>@endif
                        </td>
                        <td>
                            <span class="ld-stage-select-wrap ld-tone-{{ $tone }}"><span class="ld-stage-dot" aria-hidden="true"></span><span>{{ $state }}</span></span>
                            @if($hub)<small class="work-priority">{{ LeadWork::PRIORITIES[$task->priority] ?? 'Normal' }} priority</small>@endif
                        </td>
                        <td><div class="row work-actions">
                            @if($task->lead_phone && $opensLead)
                                <button
                                    type="button"
                                    class="button"
                                    data-dialog-open="log-call-drawer"
                                    data-drawer-url="{{ route('workspace.leads.call.drawer', ['lead' => $taskLeadRef, 'from' => $hub ? 'followups' : 'work']) }}"
                                    data-drawer-title="Log call outcome"
                                    data-dial-phone="{{ $task->lead_phone }}"
                                ><x-icon name="phone" />Call</button>
                            @elseif($task->lead_phone)
                                <a class="button" href="tel:{{ preg_replace('/[^0-9+]/', '', $task->lead_phone) }}"><x-icon name="phone" />Call</a>
                            @endif
                            <a class="button" href="{{ route('workspace.leads.show', $taskLeadRef) }}">Open</a>
                            @if($task->state === 'open')
                                <x-button
                                    type="button"
                                    data-dialog-open="shared-work-reschedule"
                                    :data-reschedule-title="'Reschedule '.$task->lead_name"
                                    :data-reschedule-action="route('workspace.leads.tasks.reschedule', [$task->lead_public_id, $task->public_id])"
                                    :data-reschedule-starts="$scheduled->format('Y-m-d\TH:i')"
                                    :data-reschedule-assignee="$task->assignee_public_id"
                                    :data-reschedule-kind="$task->kind"
                                    :data-reschedule-location="$task->location ?? ''"
                                    :data-reschedule-notes="$task->notes ?? ''"
                                >Reschedule</x-button>
                                @if($hub)
                                    <form data-panel-mutation method="post" action="{{ route('workspace.follow-ups.snooze', [$task->lead_public_id, $task->public_id]) }}">
                                        @csrf @method('PATCH')
                                        @if($state === 'Snoozed')<input type="hidden" name="resume" value="1">@endif
                                        <x-button>{{ $state === 'Snoozed' ? 'Resume' : 'Snooze 2h' }}</x-button>
                                    </form>
                                @endif
                                @if($task->kind === 'site_visit' && ! $opensVisits)
                                    {{-- A role without the Site Visits module follows the visit on the lead page. --}}
                                    <a class="button" href="{{ route('workspace.leads.site-visit', $task->lead_public_id) }}">See visit</a>
                                @elseif($task->kind === 'site_visit')
                                    <a class="button" href="{{ route('workspace.site-visits.index', ['open_visit' => $task->public_id]) }}">Start / Final Submit</a>
                                @else
                                <form data-panel-mutation method="post" action="{{ route('workspace.leads.tasks.update', [$task->lead_public_id, $task->public_id]) }}">
                                    @csrf @method('PATCH')<input type="hidden" name="{{ $hub ? 'from_follow_ups' : 'from_work' }}" value="1">
                                    <x-button name="state" value="complete">Done</x-button>
                                </form>
                                @endif
                            @endif
                        </div></td>
                    </tr>
                @empty<tr><td colspan="6"><x-empty-state title="No tasks in this view">Schedule a follow-up or adjust the filters.</x-empty-state></td></tr>@endforelse
            </tbody></table>
        </div>
        <footer class="table-footer"><span>Dates and times are IST.</span>{{ $tasks->links() }}</footer>
    </x-card>
    <x-drawer id="new-work-task" :title="$hub ? 'Schedule follow-up' : 'New work task'" description="Schedule an action for today or a future date." class="sales-form-drawer" :initial-open="$openTask || (old('work_form') === 'new' && $errors->any())">
        <form method="get" action="{{ route($hub ? 'workspace.follow-ups.index' : 'workspace.work.friendly') }}" class="stack">
            <input type="hidden" name="new_task" value="1">
            @foreach(\Illuminate\Support\Arr::except($filters, ['page']) as $name => $value)
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endforeach
            <x-input name="lead_search" id="work-lead-search" type="search" label="Search older leads" :value="$leadSearch" maxlength="120" placeholder="Name, phone or email" />
            <div><button type="submit" class="button">Find leads</button></div>
        </form>
        <form id="new-work-form" method="post" data-panel-mutation action="{{ route($hub ? 'workspace.follow-ups.store' : 'workspace.work.store') }}" class="stack">
            <input type="hidden" name="tz" value="Asia/Kolkata">
            @csrf<input type="hidden" name="work_form" value="new"><input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
            @unless($hub)
            <x-ai-autofill
                context="work_task"
                placeholder="e.g. Tomorrow 11:30am call Sandstone Villa about the revised estimate…"
            />
            @endunless
            <x-input id="work-task-title" name="title" :label="$hub ? 'What to do (optional)' : 'Task title'" maxlength="150" :value="$schedulePurpose === 'quotation' ? 'Send quotation' : ''" :required="! $hub" placeholder="e.g. Send revised quotation" />
            <div class="form-grid">
                <x-lead-select id="work-task-kind" name="task_type" label="Task type" required>
                    @foreach(($hub ? $hubTypes : LeadWork::FOLLOW_UP_TYPES) as $value => $label)
                        <option value="{{ $value }}" @selected(old('task_type', $schedulePurpose ?? 'lead_follow_up') === $value)>{{ $label }}</option>
                    @endforeach
                </x-lead-select>
                <x-lead-select id="work-task-record" name="lead" label="Related record" required>
                    <option value="">{{ $leadSearch === '' ? 'Choose a recent lead' : 'Choose a matching lead' }}</option>
                    @if($scheduleLead && !$leads->contains('public_id', $scheduleLead->public_id))
                        <option value="{{ $scheduleLead->public_id }}" @selected(old('lead', $scheduleLead->public_id) === $scheduleLead->public_id)>{{ $scheduleLead->name }}</option>
                    @endif
                    @foreach($leads as $lead)
                        <option value="{{ $lead->public_id }}" @selected(old('lead', $scheduleLead?->public_id) === $lead->public_id)>Lead · {{ $lead->name }}</option>
                    @endforeach
                </x-lead-select>
                @if($hub)
                    <x-lead-select id="follow-up-priority" name="priority" label="Priority">
                        @foreach(LeadWork::PRIORITIES as $value => $label)<option value="{{ $value }}" @selected(old('priority', 'normal') === $value)>{{ $label }}</option>@endforeach
                    </x-lead-select>
                @endif
                <x-input name="work_date" id="work-task-date" type="date" label="Date (IST) *" :min="$today->format('Y-m-d')" required />
                <x-input name="work_time" id="work-task-time" type="time" label="Time (optional, IST)" placeholder="09:00" />
                <x-lead-select id="work-task-assignee" name="assignee" label="Assignee" required>
                    @foreach($assignees as $member)
                        <option value="{{ $member->public_id }}" @selected(old('assignee') === $member->public_id)>{{ $member->name }}</option>
                    @endforeach
                </x-lead-select>
            </div>
            @if($hub)@include('workspace.live.follow-up-presets')@endif
            <small class="muted">Tasks with no time are scheduled for 09:00 IST.</small>
            <div class="field"><label for="work-task-notes">Notes</label><textarea id="work-task-notes" name="notes" maxlength="4000" rows="2">{{ old('notes', $schedulePurpose === 'quotation' ? 'Quotation follow-up' : '') }}</textarea></div>
        </form>
        <x-slot:footer><x-button type="button" data-dialog-close>Cancel</x-button><x-button primary form="new-work-form">Save task</x-button></x-slot:footer>
    </x-drawer>
    <x-drawer id="shared-work-reschedule" title="Reschedule task">
        <form id="shared-work-reschedule-form" method="post" data-panel-mutation action="#" class="stack" data-submit-once>
            <input type="hidden" name="tz" value="Asia/Kolkata">
            @csrf @method('PATCH')
            <input type="hidden" name="{{ $hub ? 'from_follow_ups' : 'from_work' }}" value="1">
            <x-input name="starts_at" id="shared-reschedule-starts" type="datetime-local" label="New time (IST)" data-dtp-earliest="today" required />
            <label class="field">Assignee
                <select name="assignee" id="shared-reschedule-assignee" required>
                    @foreach($assignees as $member)
                        <option value="{{ $member->public_id }}">{{ $member->name }}</option>
                    @endforeach
                </select>
            </label>
            <div data-shared-reschedule-location-wrap hidden>
                <x-input name="location" id="shared-reschedule-location" label="Site location" maxlength="255" />
            </div>
            <x-input name="notes" id="shared-reschedule-notes" label="Notes" maxlength="4000" />
        </form>
        <x-slot:footer>
            <x-button type="button" data-dialog-close>Cancel</x-button>
            <x-button primary form="shared-work-reschedule-form">Save schedule</x-button>
        </x-slot:footer>
    </x-drawer>
    <x-drawer id="log-call-drawer" title="Log call outcome" description="WORKSPACE EDITOR · Dial lead and record call disposition" class="call-outcome-drawer lead-form-drawer">
        <div class="stack" data-drawer-fragment>
            <p class="muted" role="status">Loading call workspace…</p>
        </div>
    </x-drawer>
@endcomponent
