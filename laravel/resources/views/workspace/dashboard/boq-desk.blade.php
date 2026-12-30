@use('App\Domain\Boq\BoqDesk')
@use('App\Support\DisplayTime')
<section class="wd-card">
    <header class="wd-card-head">
        <div><h2>{{ $access->maker ? 'My BOQ Leads' : 'BOQ Requests' }}</h2><p>The latest leads handed over for a BOQ and how far they are.</p></div>
        <a class="wd-link" href="{{ route('workspace.boq.index') }}">View all <x-icon name="forward" class="icon-inline" /></a>
    </header>
    @if($deskLeads->isEmpty())
        <p class="wd-none">{{ $access->maker ? 'No BOQ has been given to you yet.' : 'No lead has been handed over for a BOQ yet.' }}</p>
    @else
        <div class="table-scroll" role="region" aria-label="BOQ requests" tabindex="0">
            <table class="wd-table wd-table-loose">
                <thead><tr><th scope="col">Client</th>@if(! $access->maker)<th scope="col">BOQ Maker</th>@endif<th scope="col">Since</th><th scope="col">Stage</th><th scope="col">Next Step</th></tr></thead>
                <tbody>
                    @foreach($deskLeads as $lead)
                        @php($stage = BoqDesk::stage($lead))
                        @php($leadUrl = route('workspace.boq.lead', $lead->url_reference ?? $lead->public_id))
                        <tr>
                            <th scope="row"><a href="{{ $leadUrl }}">{{ $lead->name }}</a></th>
                            @if(! $access->maker)<td>{{ $lead->maker_name ?? 'Not assigned' }}</td>@endif
                            <td>{{ DisplayTime::format($lead->boq_transferred_at, 'd M Y') }}</td>
                            <td><x-badge :tone="$stage['tone']">{{ $stage['label'] }}</x-badge></td>
                            <td><a class="button button-small" href="{{ $leadUrl }}" aria-label="Open {{ $lead->name }}">Open</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
