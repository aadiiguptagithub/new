@use('App\Domain\Crm\LeadSource')
@use('App\Support\DisplayTime')
<section class="wd-card">
    <header class="wd-card-head">
        <div><h2>Recent Enquiries &amp; Projects</h2><p>{{ $access->boq ? 'Your latest studio enquiries, BOQ estimates and project statuses.' : 'Your latest enquiries and where they stand.' }}</p></div>
        <a class="button button-small" href="{{ route('workspace.leads.index', array_filter(['assignee' => $picked?->public_id])) }}">View all <x-icon name="forward" /></a>
    </header>
    @if($recent->isEmpty())
        <x-empty-state title="No enquiries yet">Add a new lead or put a form on your website, and it will show up here.</x-empty-state>
    @else
        <div class="table-scroll" role="region" aria-label="Recent enquiries" tabindex="0">
            <table class="wd-table wd-table-loose">
                <thead><tr><th scope="col">Project / Enquiry</th><th scope="col">Source / Client</th><th scope="col">Type</th>@if($access->boq)<th scope="col">Value</th>@endif<th scope="col">Status</th><th scope="col">Next Step</th></tr></thead>
                <tbody>
                    @foreach($recent as $lead)
                        @php($leadUrl = route('workspace.leads.show', $lead->url_reference ?? $lead->public_id))
                        <tr>
                            <th scope="row"><a href="{{ $leadUrl }}">{{ $lead->name }}</a><small>{{ $lead->quote?->boq ?? 'Interior enquiry' }}</small></th>
                            <td>{{ $lead->source === 'manual' ? 'Direct Studio' : (LeadSource::tryFrom($lead->source)?->label() ?? ucfirst($lead->source)) }}</td>
                            <td><span class="wd-tag">{{ Str::limit($lead->type, 18) }}</span></td>
                            @if($access->boq)<td>{{ (int) ($lead->quote->amount ?? 0) > 0 ? '₹'.DisplayTime::formatInr($lead->quote->amount / 100) : '—' }}</td>@endif
                            <td><span class="wd-tag wd-tag-dot">{{ $lead->quote?->status ? 'Quotation V'.$lead->quote->edition.' · '.ucfirst(str_replace('_', ' ', $lead->quote->status)) : $lead->status }}</span></td>
                            <td><a class="button button-small" href="{{ $leadUrl }}" aria-label="Open {{ $lead->name }}">Open</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
