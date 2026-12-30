@use('App\Domain\Dashboard\DashboardTeam')
<section class="wd-card">
    <header class="wd-card-head">
        <div><h2>Lead Source Conversion</h2><p>Leads, visits &amp; conversion rate.</p></div>
        <div class="wd-card-tools">
            <x-dashboard.period :period="$period" :query="$query" label="Lead source period" />
            <a class="wd-link" href="{{ route('workspace.analytics.index') }}">Report <x-icon name="forward" class="icon-inline" /></a>
        </div>
    </header>
    <div class="table-scroll" role="region" aria-label="Lead source conversion" tabindex="0">
        <table class="wd-table">
            <thead><tr><th scope="col">Source</th><th scope="col">Leads</th><th scope="col" abbr="Site visits">Visits</th><th scope="col" abbr="Converted">Conv</th><th scope="col" abbr="Conversion rate">%</th></tr></thead>
            <tbody>
                @foreach($sources as $line)
                    <tr>
                        <th scope="row"><span class="wd-source"><i class="wd-dot wd-source-{{ $line->source }}"></i>{{ $line->label }}</span></th>
                        <td>{{ number_format($line->leads) }}</td><td>{{ $line->booked }}</td><td>{{ $line->converted }}</td><td>{{ DashboardTeam::percent($line->converted, $line->leads) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>
