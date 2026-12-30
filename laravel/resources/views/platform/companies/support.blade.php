<x-card class="company-support" title="Support & activity" description="Recent tickets for this company, sorted by last update.">
    @can('support.manage')
        <x-slot:actions>
            <a class="button" href="{{ route('platform.tickets.index') }}"><x-icon name="headset" />Support inbox</a>
        </x-slot:actions>
        @if($support->isNotEmpty())
            <ul class="company-tickets" aria-label="Recent support tickets">
                @foreach($support as $ticket)
                    <li>
                        <a class="company-ticket" href="{{ route('platform.tickets.show', $ticket->url_reference ?? $ticket->public_id) }}">
                            <span class="company-ticket-icon"><x-icon name="headset" /></span>
                            <span class="company-ticket-copy">
                                <strong>{{ $ticket->subject }}</strong>
                                <small class="muted">Updated {{ \App\Support\DisplayTime::format($ticket->updated_at, 'd M Y, g:i a', true) }}</small>
                            </span>
                            <x-badge :tone="$ticket->state === 'open' ? 'success' : 'neutral'">{{ ucfirst(str_replace('_', ' ', $ticket->state)) }}</x-badge>
                            <x-icon name="forward" class="company-ticket-arrow" />
                        </a>
                    </li>
                @endforeach
            </ul>
        @else
            <div class="company-ticket-empty">
                <span class="company-ticket-icon"><x-icon name="headset" /></span>
                <p>No support tickets for this company.</p>
            </div>
        @endif
    @else
        <p class="muted">Support conversations are available to authorized support staff.</p>
    @endcan
</x-card>