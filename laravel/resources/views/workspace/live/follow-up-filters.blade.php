
@php
    $query = request()->only(['due', 'search', 'scope', 'task_type', 'priority', 'assignee', 'from', 'to', 'view']);
    $filterCount = count(array_filter(\Illuminate\Support\Arr::only($query, ['search', 'task_type', 'priority', 'assignee', 'from', 'to']))) + (($query['scope'] ?? '') === 'mine' ? 1 : 0);
    $buckets = ['open' => 'All open', 'overdue' => 'Overdue', 'today' => 'Due today', 'tomorrow' => 'Tomorrow', 'upcoming' => 'Upcoming', 'snoozed' => 'Snoozed', 'completed_today' => 'Completed today', 'completed' => 'All completed'];
@endphp

<x-card class="follow-up-queue" title="Follow-up queue" description="Filter open tasks and review your schedule in IST.">
    <x-slot:actions>
        <div class="follow-up-toolbar">
            <nav class="follow-up-view" aria-label="Schedule view">
                <a @if(! $agenda) aria-current="page" @endif href="{{ route('workspace.follow-ups.index', array_replace($query, ['view' => 'list'])) }}"><x-icon name="list" />List</a>
                <a @if($agenda) aria-current="page" @endif href="{{ route('workspace.follow-ups.index', array_replace($query, ['view' => 'agenda'])) }}"><x-icon name="calendar" />Agenda</a>
            </nav>
            <x-button type="button" data-dialog-open="follow-up-filter-drawer"><x-icon name="filter" />Filters @if($filterCount)<span class="follow-up-chip-count">{{ $filterCount }}</span>@endif</x-button>
        </div>
    </x-slot:actions>
    <nav class="follow-up-buckets" aria-label="Follow-up status">
        @foreach($buckets as $key => $text)
            <a class="follow-up-chip" @if($filters['due'] === $key) aria-current="page" @endif href="{{ route('workspace.follow-ups.index', array_replace($query, ['due' => $key])) }}">
                {{ $text }} @if(array_key_exists($key, $bucketCounts))<span class="follow-up-chip-count">{{ (int) $bucketCounts[$key] }}</span>@endif
            </a>
        @endforeach
    </nav>
</x-card>

<x-drawer id="follow-up-filter-drawer" title="Filter follow-ups" :initial-open="$errors->hasAny(['from', 'to', 'search', 'scope', 'task_type', 'priority', 'assignee'])">
    <form method="get" id="follow-up-filter-form" data-panel-fresh action="{{ $hubRoute }}" class="follow-up-filters">
        <input type="hidden" name="due" value="{{ $filters['due'] }}">
        <input type="hidden" name="view" value="{{ $agenda ? 'agenda' : 'list' }}">
        <x-input label="Search" name="search" type="search" :value="$filters['search'] ?? ''" placeholder="Task, lead, phone or notes" maxlength="120" />
        <label class="field">Queue
            <select name="scope">
                @if($canViewAllLeads)<option value="all">Team queue</option>@endif
                <option value="mine" @selected(($filters['scope'] ?? '') === 'mine')>Assigned to me</option>
            </select>
        </label>
        <label class="field">Type
            <select name="task_type">
                <option value="">All types</option>
                @foreach(\App\Domain\Crm\LeadWork::TASK_TYPES as $value => $label)<option value="{{ $value }}" @selected(($filters['task_type'] ?? '') === $value)>{{ $hubTypes[$value] ?? $label }}</option>@endforeach
            </select>
        </label>
        <label class="field">Priority
            <select name="priority"><option value="">All priorities</option>
                @foreach(\App\Domain\Crm\LeadWork::PRIORITIES as $value => $label)<option value="{{ $value }}" @selected(($filters['priority'] ?? '') === $value)>{{ $label }}</option>@endforeach
            </select>
        </label>
        @if($canViewAllLeads)
            <label class="field">Staff
                <select name="assignee"><option value="">All staff</option>
                    @foreach($assignees as $member)<option value="{{ $member->public_id }}" @selected(($filters['assignee'] ?? '') === $member->public_id)>{{ $member->name }}</option>@endforeach
                </select>
            </label>
        @endif
        <x-input label="From" id="follow-up-from" name="from" type="date" :value="$filters['from'] ?? ''" />
        <x-input label="To" id="follow-up-to" name="to" type="date" :value="$filters['to'] ?? ''" />
    </form>
    <x-slot:footer>
        <a class="button" href="{{ route('workspace.follow-ups.index', \Illuminate\Support\Arr::only($query, ['due', 'view'])) }}">Clear filters</a>
        <x-button primary form="follow-up-filter-form">Apply filters</x-button>
    </x-slot:footer>
</x-drawer>
