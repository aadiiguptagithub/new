@use('App\Domain\Dashboard\DashboardDetails')
@php
    $panel = fn (array $choice = []): string => route('workspace.dashboard.site-visits', $choice + $query);
    $states = ['scheduled' => 'all'];
    $totals = ['scheduled' => 'Scheduled', 'confirmed' => 'Confirmed', 'done' => 'Done', 'reported' => 'Reports'];
@endphp
<section class="wd-card">
    <header class="wd-card-head">
        <div>
            <h2><x-icon name="pin" />Site Visit Status</h2>
            <p>Executive-wise Scheduled, Confirmed, Done &amp; Report Done</p>
        </div>
        <button type="button" class="wd-pill" data-dialog-open="dashboard-visits" data-drawer-url="{{ $panel() }}">Full Panel <x-icon name="external" class="icon-inline" /></button>
    </header>
    <ul class="wd-boxes">
        @foreach($totals as $key => $label)
            <li class="wd-box-{{ $key }}"><button type="button" data-dialog-open="dashboard-visits" data-drawer-url="{{ $panel(['state' => $states[$key] ?? $key]) }}"><strong>{{ $visitors->sum($key) }}</strong><span>{{ $label }}</span></button></li>
        @endforeach
    </ul>
    @if($visitors->isEmpty())
        <p class="wd-none">No site visit in this period.</p>
    @else
        <div class="table-scroll wd-tall" role="region" aria-label="Site visit status by executive" tabindex="0">
            <table class="wd-table wd-visitors">
                <thead><tr><th scope="col">Executive</th><th scope="col">Sched</th><th scope="col">Conf</th><th scope="col">Done</th><th scope="col">Report</th></tr></thead>
                <tbody>
                    @foreach($visitors as $line)
                        <tr>
                            <th scope="row">
                                <div class="wd-person">
                                    <span class="wd-face" aria-hidden="true">{{ $line->name === null ? '?' : Str::of($line->name)->before('(')->trim()->explode(' ')->filter()->take(2)->map(fn ($word) => Str::upper(Str::substr($word, 0, 1)))->implode('') }}</span>
                                    <span class="wd-person-copy">
                                        <button type="button" class="wd-open wd-person-name" title="{{ $line->name }}" data-dialog-open="dashboard-visits" data-drawer-url="{{ $panel(['visitor' => $line->public_id ?? DashboardDetails::NOBODY]) }}">{{ $line->name ?? 'Not assigned yet' }}</button>
                                        <progress max="{{ $line->scheduled }}" value="{{ $line->done }}" aria-label="{{ $line->done }} of {{ $line->scheduled }} visits done"></progress>
                                    </span>
                                </div>
                            </th>
                            @foreach(array_keys($totals) as $key)
                                <td><span @class(['wd-count', 'wd-count-'.$key => $line->{$key} > 0])>{{ $line->{$key} }}</span></td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
