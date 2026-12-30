{{-- BOQ module · a lead's "Sales remarks" section: what the salesperson wrote after each call and conversation,
     newest first, for reading only, and the calls of the BOQ team. Needs $remarks (App\Domain\Boq\BoqLeadBrief) and $teamCalls. --}}
@use('App\Support\DisplayTime')
@use('Illuminate\Support\Str')
<x-card title="Sales remarks" description="Written by the salesperson after calls and conversations with the client." class="boq-handover" data-boq-brief-remarks>
    @if($remarks->count())
        <ol class="quotation-remark-list">
            @foreach($remarks as $remark)
                @php
                    $details = json_decode($remark->details ?? '{}', true) ?: [];
                    $isCall = $remark->kind === 'lead.call';
                    $heading = $isCall
                        ? 'Call · '.($details['disposition'] ?? Str::headline((string) ($details['outcome'] ?? 'recorded')))
                        : Str::headline((string) ($details['channel'] ?? 'Conversation'));
                @endphp
                <li class="quotation-remark-item">
                    <strong class="boq-brief-remark-kind">{{ $heading }}</strong>
                    <p class="quotation-remark-body">{{ $remark->body ?: 'No remark written.' }}</p>
                    @foreach($details['internal_feedback']['answers'] ?? [] as $answer)
                        <p class="quotation-remark-body boq-brief-remark-answer"><span class="muted">{{ $answer['label'] ?? '' }}:</span> {{ ($answer['value'] ?? '') !== '' ? $answer['value'] : '—' }}</p>
                    @endforeach
                    <small class="quotation-remark-meta">{{ $remark->author_name ?: 'A former team member' }} &middot; {{ DisplayTime::format($remark->created_at, 'd M Y, g:i a', true) }}</small>
                </li>
            @endforeach
        </ol>
        <footer class="table-footer">{{ $remarks->links() }}</footer>
    @else
        <p class="muted">The salesperson has not written any remark on this lead yet.</p>
    @endif
</x-card>
<x-card title="BOQ team calls" description="Calls of the BOQ Lead and the BOQ Maker with the client, newest first." class="boq-handover" data-boq-team-calls>
    @if($teamCalls->isNotEmpty())
        <ol class="quotation-remark-list">
            @foreach($teamCalls as $call)
                <li class="quotation-remark-item">
                    <strong class="boq-brief-remark-kind">{{ $call->picked ? 'Picked' : 'Not picked' }} · {{ $call->status }}</strong>
                    <p class="quotation-remark-body">{{ $call->body ?: 'No remark written.' }}</p>
                    <small class="quotation-remark-meta">{{ $call->author_name ?: 'A former team member' }} &middot; {{ DisplayTime::format($call->created_at, 'd M Y, g:i a', true) }}</small>
                </li>
            @endforeach
        </ol>
    @else
        <p class="muted">No call logged yet. Press "Call client" to log one.</p>
    @endif
</x-card>
