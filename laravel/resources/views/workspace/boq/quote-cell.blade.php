@use('App\Domain\Entitlements\PlanPrice')
{{-- The quotation that speaks for the lead: its value, number and version. Takes a "lead" from DeskList::fill(). --}}
@if($lead->quote)
    <div class="ld-worked-cell">
        <strong class="ld-worked-ago">{{ $lead->quote->total === null ? 'No total' : '₹'.PlanPrice::formatIndian($lead->quote->total) }}</strong>
        <small><a href="{{ route('workspace.quotations.show', $lead->quote->ref) }}">{{ $lead->quote->number }}</a> · V{{ $lead->quote->edition }}</small>
    </div>
@else
    <span class="muted">—</span>
@endif
