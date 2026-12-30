@use('App\Domain\Dashboard\DashboardPeriod')
@php
    $intro = match (true) {
        $view === null => 'Your studio has not given you a section to work in yet.',
        $picked !== null => 'Showing only '.$picked->name.' · '.$picked->role,
        $view === 'admin' => 'Live overview of your leads, team performance, and field site visits.',
        $view === 'calling' => $access->team ? 'Leads, calls and follow-ups of your calling team.' : 'Your leads, calls and follow-ups.',
        $access->visits && $access->boq => 'Site visits and BOQ work of your studio.',
        $access->assignsVisits => 'Site visits of your team, from schedule to approved report.',
        $access->visits => 'Your site visits and reports.',
        $access->maker => 'The BOQs given to you, from request to final quotation.',
        default => 'BOQ work of your studio, from request to final quotation.',
    };
@endphp
@component('layouts.panel', [
    'panel' => $panel, 'account' => $account, 'title' => 'Dashboard', 'description' => $intro,
    'heroScreen' => 'dashboard', 'hidePageHeading' => true,
])
    <div class="wd">
        <section class="wd-head {{ count($views) > 1 ? 'has-views' : '' }}" aria-label="Dashboard">
            <div class="wd-head-copy">
                <h1>{{ $greeting }}</h1>
                <p title="{{ $intro }}">{{ $intro }}</p>
            </div>
            <div class="wd-controls">
                @if(count($views) > 1)
                    <nav class="wd-segments" aria-label="Dashboard view">
                        @foreach($views as $key => $name)
                            <a href="{{ route('workspace.home', array_filter(['view' => $key, 'period' => $query['period'] ?? null])) }}" @if($key === $view) aria-current="page" @endif>{{ $name }}</a>
                        @endforeach
                    </nav>
                @endif
                @if($view !== null)
                    <form method="get" action="{{ route('workspace.home') }}" class="wd-filters">
                        <input type="hidden" name="view" value="{{ $view }}">
                        <select name="period" aria-label="Period" data-auto-submit-select class="wd-select-main">
                            @foreach(DashboardPeriod::OPTIONS as $key => $name)
                                <option value="{{ $key }}" @selected($period->key === $key)>{{ $name }}</option>
                            @endforeach
                        </select>
                        @if($choices->isNotEmpty())
                            <select name="member" aria-label="Team member" data-auto-submit-select>
                                <option value="">All Team</option>
                                @foreach($choices as $member)
                                    <option value="{{ $member->public_id }}" @selected($picked?->id === $member->id)>{{ $member->name }}</option>
                                @endforeach
                            </select>
                        @endif
                    </form>
                @endif
            </div>
            <div class="wd-actions">
                @if($access->leads && $view !== 'site')
                    <a class="button" href="{{ route('workspace.leads.index') }}">Open leads</a>
                    <a class="button button-primary" href="{{ route('workspace.leads.index', ['create' => 1]) }}"><x-icon name="add" />New lead</a>
                @else
                    @if($access->visits)<a class="button" href="{{ route('workspace.site-visits.index') }}">Open site visits</a>@endif
                    @if($access->boq)<a class="button button-primary" href="{{ route('workspace.boq.index') }}">Open BOQs</a>@endif
                @endif
            </div>
        </section>

        @if($view === null)
            <section class="wd-card"><x-empty-state title="Nothing to show yet">Ask the owner of your studio to give your role leads, site visits or BOQs. Announcements and the help center are open to you already.</x-empty-state></section>
        @else
            @include('workspace.dashboard.'.$view)
        @endif
    </div>
    @includeWhen($view !== null, 'workspace.dashboard.popups')
@endcomponent
