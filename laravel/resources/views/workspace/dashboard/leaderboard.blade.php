@use('App\Domain\Dashboard\DashboardTeam')
@use('App\Support\DisplayTime')
<section class="wd-card" data-leaderboard>
    <header class="wd-card-head">
        <div>
            <h2>Team Performance Leaderboard</h2>
            <p>Filter by Calling Only, Survey Only, or Both (Hybrid) — click a member for full activity.</p>
        </div>
        <div class="wd-card-tools">
            <div class="wd-segments wd-segments-small" role="group" aria-label="Kind of work">
                @foreach(['' => 'All', 'calling' => 'Calling Only', 'survey' => 'Survey Only', 'both' => 'Both'] as $kind => $name)
                    <button type="button" data-leaderboard-kind="{{ $kind }}" aria-pressed="{{ $kind === '' ? 'true' : 'false' }}">{{ $name }}</button>
                @endforeach
            </div>
            @if($picked)
                <a class="wd-pill" href="{{ route('workspace.home', array_diff_key($query, ['member' => 1])) }}">All Team</a>
            @else
                <span class="wd-pill">All Team</span>
            @endif
        </div>
    </header>
    <div class="table-scroll wd-tall" role="region" aria-label="Team performance" tabindex="0">
        <table class="wd-table">
            <thead><tr><th scope="col">Team Member</th><th scope="col">Calls Made</th><th scope="col">Site Visits (Done / Total)</th>@if($access->boq)<th scope="col">BOQs</th><th scope="col">Approved Value</th>@endif</tr></thead>
            <tbody>
                @foreach($leaderboard as $line)
                    <tr data-kind="{{ $line->member->kind }}" @class(['is-picked' => $picked?->id === $line->member->id])>
                        <th scope="row">
                            <x-dashboard.member :member="$line->member->public_id" :$query>{{ $line->member->name }}</x-dashboard.member>
                            <small>{{ $line->member->role }} ({{ DashboardTeam::KINDS[$line->member->kind] }})</small>
                        </th>
                        <td>{{ number_format($line->calls) }}</td>
                        <td>{{ $line->visits_done }} / {{ $line->visits }}</td>
                        @if($access->boq)<td>{{ $line->boqs }}</td><td>₹{{ DisplayTime::formatInr($line->approved / 100) }}</td>@endif
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p class="wd-none" data-leaderboard-none hidden>Nobody in your team has this kind of role.</p>
    </div>
    @if($picked && in_array($picked->kind, ['calling', 'both'], true))
        <footer class="wd-card-foot"><a href="{{ route('workspace.worked-leads.index', ['rep' => $picked->public_id]) }}">See every lead {{ $picked->name }} worked on <x-icon name="forward" class="icon-inline" /></a></footer>
    @endif
</section>
