@use('App\Domain\Crm\LeadHandlers')
@use('App\Support\DisplayTime')
@use('App\Support\FriendlyUrl')
@use('App\Support\LeadRowIcons')
@use('Carbon\CarbonImmutable')
@php
    $link = fn (array $changes = []) => route('workspace.worked-leads.index', array_filter(array_replace($filters, $changes), fn ($value) => filled($value)));
    $percent = fn ($numerator, $denominator) => ($denominator ? number_format(100 * $numerator / $denominator, 1) : '0').'%';
    $outcomes = ['all' => 'All outcomes', 'connected' => 'Connected', 'interested' => 'Interested', 'missed' => 'No answer / busy'];
    $hasFilters = ($filters['window'] ?? 'all') !== 'all' || ($filters['outcome'] ?? 'all') !== 'all' || filled($filters['search'] ?? null) || filled($filters['rep'] ?? null);
    $windows = ['all' => 'All dates', 'today' => 'Today', '7d' => 'Last 7 days', '30d' => 'Last 30 days', 'custom' => 'Custom dates'];
    $icons = LeadRowIcons::draw();
    $assigneeLabels = $rows->pluck('assignee_name', 'assignee_public_id')->map(fn ($name, $id) => $name.($id === $currentMemberPublicId ? ' (Me)' : ''))->all();
@endphp

@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Worked Leads', 'description' => 'Audit ledger for logged calls and conversation notes.'])
    @slot('pageActions')
        <div class="analytics-controls">
            @if($canExport)
                @include('workspace.analytics.export-menu', ['exportLabel' => 'Export audit', 'exportFormats' => ['csv' => 'CSV']])
            @endif
            <a class="button button-primary" href="{{ route('workspace.leads.index') }}">Active leads</a>
        </div>
    @endslot

    <x-kpi-cards aria-label="Worked lead summary" :items="[
        ['label' => 'Worked leads', 'value' => number_format((int) $summary->worked), 'note' => 'Unique leads with recorded activity', 'icon' => 'users'],
        ['label' => 'Connected rate', 'value' => $percent($summary->connected, $summary->dials), 'note' => 'Connected calls / logged dials', 'icon' => 'phone'],
        ['label' => 'Avg dials per lead', 'value' => number_format($summary->worked ? $summary->dials / $summary->worked : 0, 1), 'note' => 'Across matching worked leads', 'icon' => 'clock'],
        ['label' => 'Recovery rate', 'value' => $percent($summary->recovered, $summary->missed_leads), 'note' => 'Missed leads later connected', 'icon' => 'chart'],
    ]" />

    <section class="card worked-leads-filter-card" aria-label="Worked lead filters">
        <div class="worked-leads-toolbar">
            <nav class="analytics-controls" aria-label="Latest call outcome">
                @foreach($outcomes as $key => $label)
                    <a class="analytics-chip" @if($filters['outcome'] === $key) aria-current="true" @endif href="{{ $link(['outcome' => $key]) }}">{{ $label }}</a>
                @endforeach
            </nav>
            <div class="worked-leads-tools">
            <form action="{{ route('workspace.worked-leads.index') }}" method="get" data-panel-fresh class="worked-leads-search">
                @foreach(\Illuminate\Support\Arr::except($filters, ['search', 'export', 'export_scope']) as $key => $value)
                    @if(filled($value))<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif
                @endforeach
                <input type="search" name="search" aria-label="Search worked leads" placeholder="Search worked leads" value="{{ $filters['search'] ?? '' }}" maxlength="120">
                <button class="worked-leads-search-submit" type="submit" title="Search" aria-label="Search"><x-icon name="search" /></button>
            </form>
            <x-button type="button" data-dialog-open="worked-lead-filters"><x-icon name="filter" />Filters</x-button>
            </div>
        </div>
        @if($hasFilters)
        <div class="analytics-controls worked-leads-applied">
            @if($filters['window'] !== 'all')
                <span class="analytics-chip">{{ $filters['window'] === 'custom' ? $filters['from'].' to '.$filters['to'] : $windows[$filters['window']] }}</span>
            @endif
            @if(! empty($filters['rep']))
                <span class="analytics-chip">{{ $staff->firstWhere('public_id', $filters['rep'])?->name ?? 'Selected rep' }}</span>
            @endif
            <a href="{{ route('workspace.worked-leads.index') }}">Clear filters</a>
        </div>
        @endif
    </section>

    <x-card title="Worked Leads Audit Ledger" :description="number_format($rows->total()).' matching leads. Latest activity first.'" class="client-directory client-lead-directory">
        <div class="table-scroll" role="region" aria-label="Worked leads audit table" tabindex="0" data-drag-scroll data-owner-picks="{{ json_encode(LeadHandlers::picks($ownerChoices, $currentMemberPublicId)) }}" data-assign-csrf="{{ csrf_token() }}">
            <table class="client-table ld-pro-table worked-leads-table">
                <thead><tr><th scope="col" data-lead-col="lead">Lead &amp; contact</th><th scope="col" data-lead-col="owner">Owner</th><th scope="col" data-lead-col="stage">Last disposition</th><th scope="col">Activity</th><th scope="col" data-lead-col="worked">Last worked (IST)</th><th scope="col" data-lead-col="remark">Latest remark</th><th scope="col" data-lead-col="actions">Actions</th></tr></thead>
                <tbody>
                    @forelse($rows as $entry)
                        @php
                            $journey = $journeys->get($entry->id);
                            $intake = json_decode($entry->intake ?? '{}', true) ?: [];
                            $leadRef = $entry->url_reference ?? FriendlyUrl::id($entry->public_id, $entry->name);
                            $leadUrl = route('workspace.leads.show', $leadRef);
                            $conversationUrl = route('workspace.leads.show', [$leadRef, 'tab' => 'conversation']);
                            // The remark of the chosen dates and rep; the card on it holds the newest ones of the lead.
                            $lastRemark = $entry->last_remark;
                            $recentRemarks = $journey->recent_remarks ?? [];
                            $remarksCount = (int) ($journey->remarks_count ?? count($recentRemarks));
                            $wholeRemark = collect($recentRemarks)->contains('text', $lastRemark) ? null : $lastRemark;
                        @endphp
                        <tr class="ld-row">
                            @include('workspace.leads.lead-cell', ['from' => 'worked'])
                            @include('workspace.leads.owner-cell')
                            <td data-lead-col="stage"><span class="ld-stage-select-wrap ld-tone-{{ $entry->disposition_tone }}"><span class="ld-stage-dot" aria-hidden="true"></span><span>{{ $entry->disposition }}</span></span></td>
                            <td>{{ $entry->nature }}</td>
                            <td data-lead-col="worked"><div class="ld-worked-cell"><strong class="ld-worked-ago">{{ CarbonImmutable::parse($entry->last_worked, 'UTC')->diffForHumans() }}</strong><small>{{ DisplayTime::format($entry->last_worked, 'd M Y, g:i a') }}</small><small>by {{ $entry->worker_name ?? 'unknown' }}</small></div></td>
                            @include('workspace.leads.remark-cell')
                            @include('workspace.leads.row-actions', ['from' => 'worked', 'returnTo' => 'worked'])
                        </tr>
                    @empty
                        <tr><td colspan="7"><x-empty-state title="No worked leads match these filters">Leads appear here after a call or conversation is recorded.</x-empty-state></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <footer class="table-footer">{{ $rows->links('components.directory-pagination') }}</footer>
    </x-card>

    <x-drawer id="worked-lead-filters" title="Worked lead filters" :initial-open="$errors->any()">
        <form id="worked-lead-filter-form" method="get" action="{{ route('workspace.worked-leads.index') }}" data-panel-fresh class="stack">
            <input type="hidden" name="outcome" value="{{ $filters['outcome'] }}">
            @if($team)
                <label class="field">Worked by
                    <select name="rep"><option value="">All reps</option>
                        @foreach($staff as $member)
                            <option value="{{ $member->public_id }}" @selected(($filters['rep'] ?? '') === $member->public_id)>{{ $member->name }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <label class="field">Date range<select name="window">
                @foreach($windows as $key => $label)<option value="{{ $key }}" @selected(old('window', $filters['window']) === $key)>{{ $label }}</option>@endforeach
            </select></label>
            <div class="analytics-filter-grid">
                <x-input type="date" name="from" label="From (custom range)" :value="$filters['from'] ?? ''" />
                <x-input type="date" name="to" label="To (custom range)" :value="$filters['to'] ?? ''" />
            </div>
            <x-input type="search" name="search" label="Search worked leads" :value="$filters['search'] ?? ''" maxlength="120" />
        </form>
        <x-slot:footer>
            <a class="button" href="{{ route('workspace.worked-leads.index') }}">Clear filters</a>
            <x-button primary form="worked-lead-filter-form">Apply filters</x-button>
        </x-slot:footer>
    </x-drawer>

    @include('workspace.leads.quick-remark-drawer')

    <x-drawer id="log-call-drawer" title="Log call outcome" class="call-outcome-drawer lead-form-drawer">
        <div class="stack" data-drawer-fragment><p class="muted" role="status">Loading call workspace.</p></div>
    </x-drawer>
@endcomponent
