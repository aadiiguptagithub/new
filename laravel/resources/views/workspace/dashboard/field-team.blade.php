@use('App\Domain\Dashboard\DashboardTeam')
@php
    // Whoever has no access to leads is not told which of them became clients; their result is the approved report.
    $result = $access->leads ? 'converted' : 'approved';
    $sent = $visitors->whereNotNull('name');
@endphp
<section class="wd-card">
    <header class="wd-card-head">
        <div><h2>Site Visit Team</h2><p>{{ $period->label() }} · Assigned → Done → {{ $access->leads ? 'Conv' : 'Approved' }}</p></div>
        <span class="wd-pill">Field</span>
    </header>
    @if($sent->isEmpty())
        <p class="wd-none">Nobody was sent on a site visit in this period.</p>
    @else
        <div class="table-scroll wd-tall" role="region" aria-label="Site visit team performance" tabindex="0">
            <table class="wd-table">
                <thead><tr><th scope="col">Executive</th><th scope="col" abbr="Assigned">Asgn</th><th scope="col">Done</th><th scope="col" abbr="{{ ucfirst($result) }}">{{ $access->leads ? 'Conv' : 'Appr' }}</th><th scope="col" abbr="{{ ucfirst($result) }} rate">%</th></tr></thead>
                <tbody>
                    @foreach($sent as $line)
                        <tr><th scope="row"><x-dashboard.member :member="$line->public_id" :$query>{{ $line->name }}</x-dashboard.member></th><td>{{ $line->scheduled }}</td><td>{{ $line->done }}</td><td>{{ $line->{$result} }}</td><td>{{ DashboardTeam::percent($line->{$result}, $line->scheduled) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
