@php
    // What every BOQ Maker has on the table now. Leads nobody builds yet come last.
    $makers = $board->groupBy('maker_id')->map(fn ($leads) => (object) ['ref' => $leads->first()->maker_ref, 'name' => $leads->first()->maker, 'total' => $leads->count(), 'stages' => $leads->countBy('stage')])
        ->sortBy('name')->sortByDesc('total')->sortBy(fn ($line) => $line->name === null);
@endphp
<section class="wd-card">
    <header class="wd-card-head">
        <div><h2>BOQ Team</h2><p>Every BOQ that is not a project yet, by the person who builds it.</p></div>
        <span class="wd-pill">Right now</span>
    </header>
    @if($makers->isEmpty())
        <p class="wd-none">No BOQ is open now.</p>
    @else
        <div class="table-scroll wd-tall" role="region" aria-label="BOQ team" tabindex="0">
            <table class="wd-table">
                <thead><tr><th scope="col">BOQ Maker</th><th scope="col">Given</th><th scope="col">To Build</th><th scope="col">In Review</th><th scope="col">Sent Back</th><th scope="col">Ready / Sent</th><th scope="col">Final</th></tr></thead>
                <tbody>
                    @foreach($makers as $line)
                        <tr>
                            <th scope="row"><x-dashboard.member :member="$line->ref" :$query>{{ $line->name ?? 'Not assigned yet' }}</x-dashboard.member></th><td>{{ $line->total }}</td>
                            <td>{{ collect(['requested', 'assigned', 'building'])->sum(fn ($stage) => $line->stages[$stage] ?? 0) }}</td><td>{{ $line->stages['review'] ?? 0 }}</td><td>{{ $line->stages['returned'] ?? 0 }}</td>
                            <td>{{ collect(['approved', 'sent', 'rejected'])->sum(fn ($stage) => $line->stages[$stage] ?? 0) }}</td><td>{{ $line->stages['final'] ?? 0 }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
