@use('App\Domain\Dashboard\DashboardTeam')
<section class="wd-card">
    <header class="wd-card-head">
        <div><h2>Telecaller Performance</h2><p>{{ $period->label() }} · Leads → Visits → Conv</p></div>
        <span class="wd-pill wd-pill-blue">Calling</span>
    </header>
    @if($callers->isEmpty())
        <p class="wd-none">No lead was given to anyone in this period.</p>
    @else
        <div class="table-scroll wd-tall" role="region" aria-label="Telecaller performance" tabindex="0">
            <table class="wd-table">
                <thead><tr><th scope="col">Caller</th><th scope="col">Leads</th><th scope="col" abbr="Site visits booked">Visits</th><th scope="col" abbr="Converted">Conv</th><th scope="col" abbr="Conversion rate">%</th></tr></thead>
                <tbody>
                    @foreach($callers as $line)
                        <tr><th scope="row"><x-dashboard.member :member="$line->public_id" :$query>{{ $line->name ?? 'Former member' }}</x-dashboard.member></th><td>{{ number_format($line->leads) }}</td><td>{{ $line->booked }}</td><td>{{ $line->converted }}</td><td>{{ DashboardTeam::percent($line->converted, $line->leads) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
