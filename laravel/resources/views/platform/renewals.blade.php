@use('App\Domain\Entitlements\PlanPrice')
@use('App\Support\FriendlyUrl')
@use('App\Support\ReadableId')
@use('Carbon\CarbonImmutable')
@use('Illuminate\Support\Carbon')

@php
    $todayDisplay = CarbonImmutable::parse($todayLocal)->format('D, d M Y');
    $categoryLabels = [
        'renewal' => 'Renewal',
        'payment' => 'Payment',
        'onboarding' => 'Onboarding',
        'support' => 'Support',
        'general' => 'General',
    ];
    $taskTabs = [
        'today' => 'Today',
        'overdue' => 'Overdue',
        'upcoming' => 'Upcoming',
        'completed' => 'Completed',
        'all' => 'All',
    ];
    $queueFilterBase = array_filter(['task_view' => $taskView !== 'today' ? $taskView : null]);
    $queuePills = [
        ['label' => 'All open', 'active' => $filters['state'] === 'open' && empty($filters['kind']), 'href' => route('platform.renewals.index', $queueFilterBase)],
        ['label' => 'Renewals', 'active' => $filters['state'] === 'open' && ($filters['kind'] ?? null) === 'renewal', 'href' => route('platform.renewals.index', $queueFilterBase + ['state' => 'open', 'kind' => 'renewal'])],
        ['label' => 'Trials ending', 'active' => $filters['state'] === 'open' && ($filters['kind'] ?? null) === 'trial-end', 'href' => route('platform.renewals.index', $queueFilterBase + ['state' => 'open', 'kind' => 'trial-end'])],
        ['label' => 'Resolved', 'active' => $filters['state'] === 'resolved', 'href' => route('platform.renewals.index', $queueFilterBase + ['state' => 'resolved'])],
    ];
    $hasDateFilters = ! empty($filters['from']) || ! empty($filters['to']);
@endphp

@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Renewals & work', 'description' => 'Today’s platform work queue, upcoming subscription renewals, trials ending, and payment follow-ups.', 'heroScreen' => 'work'])
    @slot('pageActions')
        <div class="row">
            @if($openTickets !== null)
                <a class="button" href="{{ route('platform.tickets.index', ['state' => 'open']) }}">
                    <x-icon name="headset" />Support inbox
                    @if($openTickets > 0)<span class="pill">{{ $openTickets }}</span>@endif
                </a>
            @endif
            <form method="post" action="{{ route('platform.renewals.sync') }}" data-submit-once>
                @csrf
                <x-button><x-icon name="refresh" />Sync queue</x-button>
            </form>
            <x-button type="button" primary data-dialog-open="new-platform-task"><x-icon name="add" />Add today’s work</x-button>
        </div>
    @endslot

    <x-kpi-cards aria-label="Renewals and operations summary" :items="[
        ['label' => 'Renewals due', 'value' => $summary->renewals === null ? '—' : number_format((int) $summary->renewals), 'note' => 'Within 7 days or overdue', 'icon' => 'calendar'],
        ['label' => 'Trials ending', 'value' => $summary->trials === null ? '—' : number_format((int) $summary->trials), 'note' => 'Within 7 days', 'icon' => 'clock'],
        ['label' => 'Payment follow-ups', 'value' => $followUps === null ? '—' : number_format($followUps->total()), 'note' => $followUps !== null ? 'Outstanding items in the last 30 days' : 'Finance access required', 'icon' => 'card'],
        ['label' => 'Open tickets', 'value' => $openTickets === null ? '—' : number_format((int) $openTickets), 'note' => $openTickets === null ? 'Support access required' : 'Customer requests', 'icon' => 'headset', 'tone' => ($openTickets ?? 0) > 0 ? 'warning' : null],
    ]" />

    <div class="rw-work-grid">
        <section class="card">
            <header class="table-toolbar">
                <div>
                    <h2>Today’s work</h2>
                    <p class="muted">{{ $todayDisplay }} · {{ $displayTz }}</p>
                </div>
                <x-button type="button" data-dialog-open="new-platform-task"><x-icon name="add" />New task</x-button>
            </header>

            <div class="rw-tab-bar" role="navigation" aria-label="Today’s work schedule filter">
                <div class="fr-presets">
                    @foreach($taskTabs as $tabKey => $tabLabel)
                        @php
                            $tabParams = array_filter([
                                'task_view' => $tabKey,
                                'state' => $filters['state'] !== 'open' ? $filters['state'] : null,
                                'kind' => $filters['kind'] ?? null,
                                'from' => $filters['from'] ?? null,
                                'to' => $filters['to'] ?? null,
                            ]);
                        @endphp
                        <a href="{{ route('platform.renewals.index', $tabParams) }}" @class(['fr-preset-pill', 'is-active' => $taskView === $tabKey])>
                            {{ $tabLabel }} ({{ $taskCounts[$tabKey] ?? 0 }})
                        </a>
                    @endforeach
                </div>
            </div>

            <div class="rw-panel-body">
                @if($todayTasks->isEmpty())
                    <x-empty-state title="No tasks in this schedule">
                        Add a renewal call, onboarding check, or payment follow-up to track today’s work.
                    </x-empty-state>
                @else
                    <ul class="rw-task-list">
                        @foreach($todayTasks as $task)
                            @php
                                $isDone = $task->status === 'completed';
                                $isOverdue = ! $isDone && $task->due_date < $todayLocal;
                                $isToday = ! $isDone && $task->due_date === $todayLocal;
                                $priorityClass = match ($task->priority) {
                                    'high' => 'company-status-suspended',
                                    'low' => 'company-status-neutral',
                                    default => 'company-status-pending',
                                };
                                $dueLabel = $isToday
                                    ? 'Today'
                                    : ($isOverdue
                                        ? 'Overdue · '.CarbonImmutable::parse($task->due_date)->format('d M')
                                        : CarbonImmutable::parse($task->due_date)->format('d M Y'));
                                $companyLink = $task->company_public_id && $task->company_name
                                    ? route('platform.companies.show', FriendlyUrl::ref($task->company_url_reference ?? null, $task->company_public_id, $task->company_name))
                                    : null;
                                $canMutateTask = $account->role === 'owner'
                                    || (int) ($task->created_by ?? 0) === (int) $account->id
                                    || (int) ($task->assigned_to ?? 0) === (int) $account->id;
                            @endphp
                            <li @class(['rw-task-item', 'is-done' => $isDone])>
                                @if($canMutateTask)
                                    <form method="post" action="{{ route('platform.renewals.tasks.toggle', $task->public_id) }}">
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="task_view" value="{{ $taskView }}">
                                        <button type="submit" @class(['rw-check-btn', 'is-checked' => $isDone]) title="{{ $isDone ? 'Reopen task' : 'Mark completed' }}" aria-label="{{ $isDone ? 'Reopen '.$task->title : 'Complete '.$task->title }}">
                                            <x-icon name="check" />
                                        </button>
                                    </form>
                                @else
                                    <span @class(['rw-check-btn', 'is-checked' => $isDone]) aria-hidden="true"><x-icon name="check" /></span>
                                @endif

                                <div class="rw-task-content">
                                    <div class="rw-task-head">
                                        <strong @class(['rw-task-title', 'is-done' => $isDone])>{{ $task->title }}</strong>
                                        <span class="company-status-pill {{ $priorityClass }}">{{ ucfirst($task->priority) }}</span>
                                        <x-badge tone="neutral">{{ $categoryLabels[$task->category] ?? 'General' }}</x-badge>
                                    </div>
                                    <div class="rw-task-meta muted">
                                        <span @class(['rw-due-overdue' => $isOverdue])>{{ $dueLabel }}@if($task->due_time) · {{ $task->due_time }}@endif</span>
                                        @if($companyLink)
                                            <span>·</span>
                                            <a class="table-link-clean" href="{{ $companyLink }}">{{ $task->company_name }}</a>
                                        @endif
                                        @if($task->assignee_name)
                                            <span>· {{ $task->assignee_name }}</span>
                                        @endif
                                    </div>
                                    @if($task->notes)
                                        <p class="rw-task-notes muted">{{ $task->notes }}</p>
                                    @endif
                                </div>

                                @if($canMutateTask)
                                    <div class="rw-task-actions">
                                        <form method="post" action="{{ route('platform.renewals.tasks.destroy', $task->public_id) }}" data-submit-once data-confirm="Delete this task? This cannot be undone.">
                                            @csrf
                                            @method('DELETE')
                                            <input type="hidden" name="task_view" value="{{ $taskView }}">
                                            <button type="submit" class="button plan-delete-btn" title="Delete task" aria-label="Delete {{ $task->title }}"><x-icon name="trash" /></button>
                                        </form>
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </section>

        <section class="card">
            <header class="table-toolbar">
                <div>
                    <h2>Needs attention today</h2>
                    <p class="muted">Live open tickets, pending payment reviews, and onboarding gaps.</p>
                </div>
                <x-badge :tone="count($liveAttention) > 0 ? 'warning' : 'success'">{{ count($liveAttention) }} {{ count($liveAttention) === 1 ? 'item' : 'items' }}</x-badge>
            </header>
            <div class="rw-panel-body">
                @if($liveAttention === [])
                    <x-empty-state title="All clear for today">
                        No open tickets, pending manual payments, or onboarding blockers right now.
                    </x-empty-state>
                @else
                    <ul class="rw-attention-list">
                        @foreach($liveAttention as $alert)
                            <li class="rw-attention-item">
                                <div class="rw-attention-copy">
                                    <span class="company-status-pill {{ $alert['status_class'] }}">{{ $alert['badge'] }}</span>
                                    <strong class="rw-attention-title">{{ $alert['title'] }}</strong>
                                    <span class="muted rw-attention-meta">{{ $alert['meta'] }}</span>
                                </div>
                                <a class="button" href="{{ $alert['href'] }}">{{ $alert['cta'] }}</a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </section>
    </div>

    <section class="card">
        <header class="table-toolbar">
            <div>
                <h2>Renewal queue</h2>
                <p class="muted">Review upcoming and past-due subscription periods within the renewal window.</p>
            </div>
            <div class="row">
                @if($hasDateFilters)
                    <a class="button" href="{{ route('platform.renewals.index', $queueFilterBase) }}">Clear dates</a>
                @endif
                <x-button type="button" data-dialog-open="renewal-filters"><x-icon name="filter" />Filters</x-button>
            </div>
        </header>

        <div class="rw-tab-bar" role="navigation" aria-label="Renewal queue views">
            <div class="fr-presets">
                @foreach($queuePills as $pill)
                    <a href="{{ $pill['href'] }}" @class(['fr-preset-pill', 'is-active' => $pill['active']])>{{ $pill['label'] }}</a>
                @endforeach
            </div>
        </div>

        <div class="table-scroll" role="region" aria-label="Renewal work" tabindex="0">
            <table class="directory-table">
                <thead>
                    <tr>
                        <th scope="col">Company</th>
                        <th scope="col">Plan</th>
                        <th scope="col">Status</th>
                        <th scope="col">Due date</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($rows as $row)
                        @php
                            $dueCarbon = \App\Support\DisplayTime::parse($row->due_at) ?? Carbon::parse($row->due_at, 'UTC');
                            $daysLeft = (int) \App\Support\DisplayTime::now()->startOfDay()->diffInDays($dueCarbon->startOfDay(), false);
                            $ended = ! $row->resolved_at && $row->subscription_status === 'expired';
                            $dueHint = match (true) {
                                (bool) $row->resolved_at => 'Completed',
                                $ended => $daysLeft === 0 ? 'Ended today' : 'Ended '.abs($daysLeft).'d ago',
                                $daysLeft < 0 => 'Overdue by '.abs($daysLeft).'d',
                                $daysLeft === 0 => 'Due today',
                                default => 'In '.$daysLeft.'d',
                            };
                            $friendlyCompany = FriendlyUrl::ref($row->company_url_reference ?? null, $row->company, $row->name);
                            $statusClass = $row->resolved_at
                                ? 'company-status-neutral'
                                : ($row->kind === 'trial-end' ? 'company-status-pending' : 'company-status-active');
                        @endphp
                        <tr>
                            <th scope="row">
                                <a class="table-link-clean" href="{{ route('platform.companies.show', [$friendlyCompany, 'tab' => 'subscription']) }}">
                                    <strong>{{ $row->name }}</strong>
                                </a>
                                <span class="company-identifier muted">{{ ReadableId::company($row->company) }}</span>
                            </th>
                            <td>
                                <strong>{{ $row->plan }}</strong>
                                @if(! empty($row->cycle))
                                    <small class="muted sub-plan-meta">{{ \App\Domain\Entitlements\BillingCycle::label((string) $row->cycle) }}</small>
                                @endif
                            </td>
                            <td>
                                <span class="company-status-pill {{ $statusClass }}">
                                    {{ $row->resolved_at ? 'Resolved' : ($row->kind === 'trial-end' ? 'Trial end' : 'Renewal') }}
                                </span>
                            </td>
                            <td>
                                <strong>{{ $dueCarbon->format('d M Y') }}</strong>
                                <small @class(['muted', 'sub-plan-meta', 'rw-due-overdue' => ! $row->resolved_at && $daysLeft < 0])>{{ $dueHint }}</small>
                            </td>
                            <td>
                                <a class="button" href="{{ route('platform.companies.show', [$friendlyCompany, 'tab' => 'subscription']) }}">Review / renew</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5">
                                <x-empty-state title="No matching work">
                                    The scheduler creates work from eligible subscription periods within 14 days, or click Sync queue above to refresh now.
                                </x-empty-state>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($rows->total() > 0)
            <footer class="table-footer">{{ $rows->links('components.directory-pagination') }}</footer>
        @endif
    </section>

    @if($followUps !== null)
        <section class="card">
            <header class="table-toolbar">
                <div>
                    <h2>Payment follow-ups</h2>
                    <p class="muted">Outstanding upgrades and unpaid renewals in the last 30 days.</p>
                </div>
                <a class="button" href="{{ route('platform.saas-reports.index', $reportFilters) }}"><x-icon name="chart" />View finance report</a>
            </header>
            <div class="table-scroll" role="region" aria-label="Payment follow-ups" tabindex="0">
                <table class="directory-table">
                    <thead>
                        <tr>
                            <th scope="col">Company</th>
                            <th scope="col">Plan</th>
                            <th scope="col">Reference</th>
                            <th scope="col">Balance</th>
                            <th scope="col">Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($followUps as $payment)
                            @php
                                $currencyPrefix = $payment->currency === 'INR' ? '₹' : $payment->currency.' ';
                                $readableRef = str_starts_with((string) $payment->event_key, 'checkout-')
                                    ? ReadableId::order((string) $payment->reference)
                                    : ReadableId::subscription((string) $payment->reference);
                            @endphp
                            <tr>
                                <th scope="row"><strong>{{ $payment->company_name }}</strong></th>
                                <td>{{ $payment->plan_name }}</td>
                                <td><code class="plan-code-pill" title="{{ $payment->reference }}">{{ $readableRef }}</code></td>
                                <td><strong>{{ $currencyPrefix }}{{ PlanPrice::format((int) $payment->amount_minor) }}</strong></td>
                                <td>{{ \App\Support\DisplayTime::format($payment->occurred_at, 'd M Y') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5">
                                    <x-empty-state title="No outstanding payments">
                                        Open upgrades and unpaid renewals will appear here.
                                    </x-empty-state>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($followUps->total() > 0)
                <footer class="table-footer">{{ $followUps->links('components.directory-pagination') }}</footer>
            @endif
        </section>
    @endif

    <x-drawer id="new-platform-task" title="Add today’s work" description="Schedule a platform task for today or an upcoming date." :initial-open="old('_task_form') === '1' && $errors->any()">
        <form id="new-platform-task-form" method="post" action="{{ route('platform.renewals.tasks.store') }}" class="stack" data-submit-once>
            @csrf
            <input type="hidden" name="_task_form" value="1">
            <input type="hidden" name="task_view" value="{{ $taskView }}">

            <x-input id="pt-title" name="title" label="Task title" maxlength="160" :value="old('title', '')" required placeholder="e.g. Call Studio Nova about annual plan renewal" />

            <div class="form-grid">
                <label class="field">
                    <span>Category</span>
                    <select name="category" required>
                        @foreach($categoryLabels as $catVal => $catName)
                            <option value="{{ $catVal }}" @selected(old('category', 'renewal') === $catVal)>{{ $catName }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="field">
                    <span>Priority</span>
                    <select name="priority" required>
                        <option value="high" @selected(old('priority') === 'high')>High</option>
                        <option value="normal" @selected(old('priority', 'normal') === 'normal')>Normal</option>
                        <option value="low" @selected(old('priority') === 'low')>Low</option>
                    </select>
                </label>
                <x-input id="pt-date" name="due_date" type="date" label="Due date" :value="old('due_date', $todayLocal)" required />
                <x-input id="pt-time" name="due_time" type="time" label="Time (optional)" :value="old('due_time', '')" />
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="pt-company-select">Related company (optional)</label>
                    <input type="search" aria-label="Search related company" placeholder="Search company name…" data-company-picker-input data-picker-url="{{ route('platform.api.companies.picker', ['scope' => 'all']) }}" data-picker-target="pt-company-select" autocomplete="off">
                    <select id="pt-company-select" name="company">
                        <option value="">No specific company</option>
                        @foreach($activeCompanies as $comp)
                            <option value="{{ $comp->public_id }}" @selected(old('company') === $comp->public_id)>{{ $comp->name }}</option>
                        @endforeach
                    </select>
                </div>
                <label class="field">
                    <span>Assign to</span>
                    <select name="assignee">
                        @foreach($staffMembers as $member)
                            <option value="{{ $member->public_id }}" @selected(old('assignee', $account->public_id) === $member->public_id)>{{ $member->name }} ({{ ucfirst($member->role) }})</option>
                        @endforeach
                    </select>
                </label>
            </div>

            <label class="field">
                <span>Notes (optional)</span>
                <textarea name="notes" rows="3" maxlength="2000" placeholder="Add call notes, renewal context, or follow-up steps…">{{ old('notes', '') }}</textarea>
                @error('notes')<span class="field-error">{{ $message }}</span>@enderror
            </label>
        </form>
        <x-slot:footer>
            <x-button type="button" data-dialog-close>Cancel</x-button>
            <x-button primary form="new-platform-task-form"><x-icon name="check" />Save task</x-button>
        </x-slot:footer>
    </x-drawer>

    <x-drawer id="renewal-filters" title="Renewal date filters" description="Filter the renewal queue by state, work type, and due date window." icon-close>
        <form id="renewal-filters-form" class="stack" method="get" action="{{ route('platform.renewals.index') }}">
            @if($taskView !== 'today')<input type="hidden" name="task_view" value="{{ $taskView }}">@endif
            <div class="form-grid">
                <label class="field">
                    <span>State</span>
                    <select name="state">
                        <option value="open" @selected($filters['state'] === 'open')>Open</option>
                        <option value="resolved" @selected($filters['state'] === 'resolved')>Resolved</option>
                    </select>
                </label>
                <label class="field">
                    <span>Work type</span>
                    <select name="kind">
                        <option value="">All types</option>
                        <option value="trial-end" @selected(($filters['kind'] ?? null) === 'trial-end')>Trial end</option>
                        <option value="renewal" @selected(($filters['kind'] ?? null) === 'renewal')>Renewal</option>
                    </select>
                </label>
                <x-input name="from" type="date" label="From (UTC)" :value="$filters['from'] ?? ''" />
                <x-input name="to" type="date" label="To (UTC)" :value="$filters['to'] ?? ''" />
            </div>
        </form>
        <x-slot:footer>
            <x-button type="button" data-dialog-close>Cancel</x-button>
            <x-button primary form="renewal-filters-form">Apply filters</x-button>
        </x-slot:footer>
    </x-drawer>
@endcomponent
