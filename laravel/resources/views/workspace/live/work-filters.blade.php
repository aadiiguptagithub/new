@use('App\Domain\Crm\LeadWork')
{{-- Today's Work: the filters above the table. A tab or a choice shows its tasks at once, the search runs on Enter. --}}
@php
    $tabs = ['today' => 'Today', 'overdue' => 'Overdue', 'upcoming' => 'Upcoming', 'completed' => 'Completed', 'all' => 'All'];
@endphp
<div class="work-filter-bar">
    <nav class="work-filter-tabs" aria-label="Schedule">
        @foreach($tabs as $tab => $label)
            <a @class(['sv-filter-pill', 'is-active' => $filters['due'] === $tab, 'is-late' => $tab === 'overdue' && $counts->overdue > 0]) @if($filters['due'] === $tab) aria-current="page" @endif
                href="{{ route('workspace.work.friendly', ['due' => $tab] + $chosen) }}">{{ $label }} <b>{{ number_format((int) $counts->{$tab}) }}</b></a>
        @endforeach
    </nav>
    <form method="get" action="{{ route('workspace.work.friendly') }}" class="work-filter-form" role="search" aria-label="Filter work schedule">
        <input type="hidden" name="due" value="{{ $filters['due'] }}">
        <div class="field work-filter-search">
            <x-icon name="search" />
            <input type="search" name="search" id="work-search" value="{{ $filters['search'] ?? '' }}" maxlength="120" placeholder="Client, task, project…" aria-label="Search work" enterkeyhint="search" data-submit-when-cleared>
        </div>
        <div class="field">
            <select name="task_type" id="work-type" aria-label="Task type" data-auto-submit-select>
                <option value="">All task types</option>
                @foreach(LeadWork::TASK_TYPES as $type => $label)<option value="{{ $type }}" @selected(($filters['task_type'] ?? '') === $type)>{{ $label }}</option>@endforeach
            </select>
        </div>
        @if($canViewAllLeads)
            <div class="field">
                <select name="scope" id="work-scope" aria-label="Assignee" data-auto-submit-select>
                    <option value="all">All assignees</option>
                    <option value="mine" @selected(($filters['scope'] ?? '') === 'mine')>Assigned to me</option>
                </select>
            </div>
        @endif
    </form>
</div>
