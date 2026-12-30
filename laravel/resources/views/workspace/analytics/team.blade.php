<x-card id="analytics-users" :title="$team ? 'By assigned user' : 'My lead summary'" description="Lead totals use current assignment. Calls are credited to the person who logged them.">
            <x-slot:actions>
                <div class="analytics-user-actions">
                    @unless($demo)
                        <form class="analytics-user-search" action="{{ route('workspace.analytics.index') }}" method="get">
                            @foreach(\Illuminate\Support\Arr::except($filters, ['person_search', 'export', 'export_scope', 'section']) as $key => $value)
                                @if(filled($value))<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif
                            @endforeach
                            <x-icon name="search" />
                            <input type="search" name="person_search" value="{{ $filters['person_search'] ?? '' }}" aria-label="Filter report by user or role" placeholder="Filter user or role" maxlength="120">
                            <button class="button" type="submit">Apply</button>
                            @if(filled($filters['person_search'] ?? null))<a class="button" href="{{ $link(['person_search' => null]) }}">Clear</a>@endif
                        </form>
                    @endunless
                    @include('workspace.analytics.export-menu', ['exportSection' => 'users', 'exportLabel' => 'Export users'])
                </div>
            </x-slot:actions>
            <div class="table-scroll" tabindex="0"><table class="directory-table">
                <thead><tr><th>User</th><th>Role</th><th>Leads</th><th>New stage</th><th>Booked</th><th>Closed without booking</th><th>Open</th><th>Win rate</th><th>Calls</th><th>Connected</th><th>Connection rate</th><th>Pipeline value</th></tr></thead>
                <tbody>@forelse($users as $row)
                    <tr><th scope="row">{{ $row->name ?? 'Unassigned' }}</th><td>{{ ucfirst($row->role ?? 'Unassigned') }}</td><td>{{ $countNumber($row->total) }}</td><td>{{ $countNumber($row->new_count) }}</td><td>{{ $countNumber($row->won) }}</td><td>{{ $countNumber($row->closed) }}</td><td>{{ $countNumber($row->total - $row->won - $row->closed - ($row->archived ?? 0)) }}</td><td>{{ $share($row->won, $row->total) }}</td><td>{{ $countNumber($row->calls) }}</td><td>{{ $countNumber($row->connected) }}</td><td>{{ $share($row->connected, $row->calls) }}</td><td>{{ $money($row->pipeline_minor) }}</td></tr>
                @empty<tr><td colspan="12">No matching leads.</td></tr>@endforelse</tbody>
                <tfoot><tr><th scope="row" colspan="2">{{ filled($filters['person_search'] ?? null) ? 'Matched users total' : 'Report total' }}</th><td>{{ $countNumber($users->sum('total')) }}</td><td>{{ $countNumber($users->sum('new_count')) }}</td><td>{{ $countNumber($users->sum('won')) }}</td><td>{{ $countNumber($users->sum('closed')) }}</td><td>{{ $countNumber($users->sum('total') - $users->sum('won') - $users->sum('closed') - $users->sum('archived')) }}</td><td>{{ $share($users->sum('won'), $users->sum('total')) }}</td><td>{{ $countNumber($users->sum('calls')) }}</td><td>{{ $countNumber($users->sum('connected')) }}</td><td>{{ $share($users->sum('connected'), $users->sum('calls')) }}</td><td>{{ $money($users->sum('pipeline_minor')) }}</td></tr></tfoot>
            </table></div>
        </x-card>
        <x-card id="analytics-live" title="Live follow-up queue" description="Open tasks as of now. This queue ignores report dates. All open excludes active snoozes.">
            <x-slot:actions>
                @unless($demo)
                    <a class="button" href="{{ route('workspace.follow-ups.index', $team ? [] : ['scope' => 'mine']) }}">Open full queue</a>
                @endunless
            </x-slot:actions>
            <div class="table-scroll" tabindex="0"><table class="directory-table">
                <thead><tr><th>Assignee</th><th>Role</th><th>Overdue</th><th>Due today</th><th>Tomorrow</th><th>Upcoming</th><th>Snoozed</th><th>All open</th></tr></thead>
                <tbody>@forelse($live as $row)
                    <tr><th scope="row">{{ $row->name ?? 'Unassigned' }}</th><td>{{ $row->role === null ? '—' : ucfirst($row->role) }}</td><td>{{ $countNumber($row->overdue) }}</td><td>{{ $countNumber($row->today) }}</td><td>{{ $countNumber($row->tomorrow ?? 0) }}</td><td>{{ $countNumber($row->upcoming) }}</td><td>{{ $countNumber($row->snoozed) }}</td><td>{{ $countNumber($row->total) }}</td></tr>
                @empty<tr><td colspan="8">No open follow-ups.</td></tr>@endforelse</tbody>
                <tfoot><tr><th scope="row" colspan="2">Live queue total</th>@foreach(['overdue', 'today', 'tomorrow', 'upcoming', 'snoozed', 'total'] as $key)<td>{{ $countNumber($live->sum($key)) }}</td>@endforeach</tr></tfoot>
            </table></div>
        </x-card>
