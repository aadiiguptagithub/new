@use('App\Support\FriendlyUrl')
@use('Carbon\CarbonImmutable')
@php
    $link = fn (array $changes = []) => route('workspace.activity.index', array_filter(array_replace($filters, $changes), fn ($value) => filled($value)));
    $categories = ['all' => 'All activities', 'calls' => 'Calls', 'lead' => 'Lead events', 'followups' => 'Follow-ups', 'messaging' => 'Messaging', 'other' => 'Other'];
    $windows = ['all' => 'All dates', 'today' => 'Today', '7d' => 'Last 7 days', '30d' => 'Last 30 days', 'custom' => 'Custom'];
    $timeline = $filters['view'] === 'timeline';
    $active = collect(['action', 'entity', 'user', 'role', 'search'])->filter(fn ($key) => filled($filters[$key] ?? null))->count() + ($filters['window'] !== 'all' ? 1 : 0);
    $groups = $timeline ? $rows->getCollection()->groupBy('day') : collect(['list' => $rows->getCollection()]);
@endphp

@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Activity Log', 'description' => 'CRM activity recorded for leads, conversations, follow-ups and linked projects. Times are in IST.'])
    @slot('pageActions')
        <div class="analytics-controls">
            @if($teamAllowed)
                <nav class="follow-up-view" aria-label="Activity scope">
                    <a @if($team) aria-current="page" @endif href="{{ $link(['scope' => 'team', 'user' => null, 'role' => null]) }}">All activity</a>
                    <a @if(! $team) aria-current="page" @endif href="{{ $link(['scope' => 'mine', 'user' => null, 'role' => null]) }}">My activity</a>
                </nav>
            @else
                <span class="muted">My activity</span>
            @endif
            <nav class="follow-up-view" aria-label="Activity view">
                @foreach(['list' => 'List', 'timeline' => 'Timeline'] as $key => $label)
                    <a @if($filters['view'] === $key) aria-current="page" @endif href="{{ $link(['view' => $key]) }}">{{ $label }}</a>
                @endforeach
            </nav>
            @if($canExport)
                @include('workspace.analytics.export-menu', ['exportLabel' => 'Export activity', 'exportFormats' => ['csv' => 'CSV']])
            @endif
            <a class="button" data-panel-refresh href="{{ $link() }}"><x-icon name="refresh" />Refresh</a>
        </div>
    @endslot

    <section class="card worked-leads-filter-card crm-activity-filters" aria-label="Activity filters">
        <div class="worked-leads-toolbar">
            <nav class="analytics-controls" aria-label="Activity categories">
                @foreach($categories as $key => $label)
                    <a class="follow-up-chip" @if($filters['category'] === $key) aria-current="page" @endif href="{{ $link(['category' => $key]) }}">
                        {{ $label }} <span class="follow-up-chip-count">{{ number_format($counts[$key] ?? 0) }}</span>
                    </a>
                @endforeach
            </nav>
            <div class="worked-leads-tools">
                <form action="{{ route('workspace.activity.index') }}" method="get" data-panel-fresh class="worked-leads-search">
                    @foreach(\Illuminate\Support\Arr::except($filters, ['search', 'export', 'export_scope']) as $key => $value)
                        @if(filled($value))<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif
                    @endforeach
                    <input type="search" name="search" aria-label="Search activity" placeholder="Search activity" value="{{ $filters['search'] ?? '' }}" maxlength="120">
                    <button class="worked-leads-search-submit" type="submit" title="Search" aria-label="Search"><x-icon name="search" /></button>
                </form>
                <x-button type="button" data-dialog-open="activity-filters"><x-icon name="filter" />Filters @if($active)<span class="follow-up-chip-count">{{ $active }}</span>@endif</x-button>
            </div>
        </div>
        @if($active)
            <div class="analytics-controls worked-leads-applied">
                @if(isset($filters['action']))<span class="analytics-chip">{{ $actions[$filters['action']] }}</span>@endif
                @if(isset($filters['entity']))<span class="analytics-chip">{{ ucfirst($filters['entity']) }}</span>@endif
                @if(isset($filters['user']))<span class="analytics-chip">{{ $filters['user'] === 'system' ? 'System' : ($staff->firstWhere('public_id', $filters['user'])?->name ?? 'Selected user') }}</span>@endif
                @if(isset($filters['role']))<span class="analytics-chip">{{ $filters['role'] === 'custom' ? 'Custom role' : \App\Domain\Tenancy\WorkspaceRoles::label($filters['role']) }}</span>@endif
                @if($filters['window'] !== 'all')<span class="analytics-chip">{{ $filters['window'] === 'custom' ? $filters['from'].' to '.$filters['to'] : $windows[$filters['window']] }}</span>@endif
                <a href="{{ route('workspace.activity.index', ['scope' => $filters['scope'], 'view' => $filters['view'], 'category' => $filters['category']]) }}">Clear filters</a>
            </div>
        @endif
    </section>

    <x-card title="Recorded activities" :description="$rows->total() ? 'Showing '.$rows->firstItem().' to '.$rows->lastItem().' of '.number_format($rows->total()).' activities' : 'No activities match these filters.'">
        <x-slot:actions>
            <form method="get" action="{{ route('workspace.activity.index') }}" data-panel-fresh class="analytics-controls crm-activity-page-size">
                @foreach(\Illuminate\Support\Arr::except($filters, ['per_page', 'export', 'export_scope']) as $key => $value)
                    @if(filled($value))<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif
                @endforeach
                <select name="per_page" aria-label="Activities per page" data-per-page-select>
                    @foreach([10, 20, 25, 50, 100] as $size)
                        <option value="{{ $size }}" data-url="{{ $link(['per_page' => $size]) }}" @selected($rows->perPage() === $size)>{{ $size }} / page</option>
                    @endforeach
                </select>
                <noscript><x-button>Apply</x-button></noscript>
            </form>
        </x-slot:actions>
        @if($rows->isEmpty())
            <x-empty-state title="No matching activity">Change the date range or clear a filter.</x-empty-state>
        @else
            <div @class(['crm-activity-log', 'is-timeline' => $timeline])>
                @foreach($groups as $date => $entries)
                    <section class="crm-activity-group">
                        @if($timeline)
                            <h3 class="crm-activity-day">{{ CarbonImmutable::parse($date, 'Asia/Kolkata')->format('l, d M Y') }} <span class="muted">{{ $entries->count() }} on this page</span></h3>
                        @endif
                        <ol class="crm-activity-items">
                            @foreach($entries as $row)
                                <li>
                                    <span class="crm-activity-symbol" aria-hidden="true"><x-icon :name="match ($row->entity) {'Task' => 'calendar', 'Questionnaire' => 'file', 'Visit' => 'pin', default => match ($row->kind) {'lead.call', 'lead.boq_call', 'lead.visit_call' => 'phone', 'lead.boq_transfer', 'lead.boq_requested', 'lead.boq_cancelled' => 'layers', default => 'history'}}" /></span>
                                    <div class="crm-activity-copy">
                                        <div class="crm-activity-title">
                                            <strong>{{ $row->action }}</strong>
                                            <x-badge>{{ $row->entity }}</x-badge>
                                        </div>
                                        <div class="crm-activity-subtitle">
                                            <a class="crm-activity-lead" href="{{ route('workspace.leads.show', $row->url_reference ?? FriendlyUrl::id($row->lead_public_id, $row->lead_name)) }}">
                                                {{ $row->lead_name }} <x-icon name="forward" />
                                            </a>
                                            <span class="crm-activity-actor">{{ $row->actor_name ?? 'System' }}</span>
                                        </div>
                                        @if(filled($row->summary))<p>{{ $row->summary }}</p>@endif
                                    </div>
                                    <time class="muted" datetime="{{ CarbonImmutable::parse($row->created_at, 'UTC')->toIso8601String() }}">{{ CarbonImmutable::parse($row->created_at, 'UTC')->setTimezone('Asia/Kolkata')->format($timeline ? 'g:i a' : 'd M Y, g:i a') }}</time>
                                </li>
                            @endforeach
                        </ol>
                    </section>
                @endforeach
            </div>
        @endif
        <footer class="table-footer">{{ $rows->links('components.directory-pagination') }}</footer>
    </x-card>

    <x-drawer id="activity-filters" title="Activity filters" :initial-open="$errors->any()">
        <form id="activity-filter-form" class="stack" method="get" action="{{ route('workspace.activity.index') }}" data-panel-fresh>
            <input type="hidden" name="view" value="{{ $filters['view'] }}">
            <input type="hidden" name="scope" value="{{ $filters['scope'] }}">
            <input type="hidden" name="category" value="{{ $filters['category'] }}">
            <input type="hidden" name="per_page" value="{{ $rows->perPage() }}">
            <x-input name="search" label="Search" type="search" :value="$filters['search'] ?? ''" maxlength="120" />
            <div class="analytics-filter-grid">
                <label class="field">Action<select name="action">
                    <option value="">All actions</option>
                    @foreach($actions as $key => $label)<option value="{{ $key }}" @selected(($filters['action'] ?? '') === $key)>{{ $label }}</option>@endforeach
                </select></label>
                <label class="field">Entity type<select name="entity">
                    <option value="">All entities</option>
                    @foreach(['lead', 'task', 'visit', 'questionnaire', 'project'] as $entity)<option value="{{ $entity }}" @selected(($filters['entity'] ?? '') === $entity)>{{ ucfirst($entity) }}</option>@endforeach
                </select></label>
                @if($team)
                    <label class="field">User<select name="user">
                        <option value="">All users</option>
                        <option value="system" @selected(($filters['user'] ?? '') === 'system')>System</option>
                        @foreach($staff as $person)<option value="{{ $person->public_id }}" @selected(($filters['user'] ?? '') === $person->public_id)>{{ $person->name }}</option>@endforeach
                    </select></label>
                    <label class="field">Staff role<select name="role">
                        <option value="">All roles</option>
                        @foreach([...array_keys(\App\Domain\Tenancy\WorkspaceRoles::BUILTIN_ROLES), 'custom'] as $role)<option value="{{ $role }}" @selected(($filters['role'] ?? '') === $role)>{{ $role === 'custom' ? 'Custom role' : \App\Domain\Tenancy\WorkspaceRoles::label($role) }}</option>@endforeach
                    </select></label>
                @endif
            </div>
            <label class="field">Date range<select name="window">
                @foreach($windows as $key => $label)<option value="{{ $key }}" @selected(old('window', $filters['window']) === $key)>{{ $label }}</option>@endforeach
            </select></label>
            <div class="analytics-filter-grid">
                <x-input label="From (custom range)" name="from" type="date" :value="$filters['from'] ?? ''" />
                <x-input label="To (custom range)" name="to" type="date" :value="$filters['to'] ?? ''" />
            </div>
        </form>
        <x-slot:footer>
            <a class="button" href="{{ route('workspace.activity.index', ['scope' => $filters['scope'], 'view' => $filters['view'], 'category' => $filters['category']]) }}">Clear filters</a>
            <x-button primary form="activity-filter-form">Apply filters</x-button>
        </x-slot:footer>
    </x-drawer>
@endcomponent
