@use('App\Support\DisplayTime')
@php
    $countOf = fn (string $key): int => count(array_filter($campaigns, fn ($row) => $row['status'] === $key));
    [$sent, $delivered, $replied, $failed] = array_map(fn (string $key): int => array_sum(array_column($campaigns, $key)), ['sent', 'delivered', 'replied', 'failed']);
@endphp
<x-wa.page :panel="$panel" :account="$account" :in-plan="$inPlan" :state="$campaigns === [] ? 'empty' : 'ready'" title="Campaigns" help="Send an approved template to many contacts from an official number.">
    <x-slot:actions><x-wa.button variant="primary" icon="add" :href="route('workspace.whatsapp.campaigns.create')">New campaign</x-wa.button></x-slot>
    <x-slot:empty>
        <x-wa.empty-state icon="megaphone" title="Create your first campaign" text="Choose contacts, pick an approved template, then send now or schedule it."><x-wa.button variant="primary" :href="route('workspace.whatsapp.campaigns.create')">New campaign</x-wa.button></x-wa.empty-state>
    </x-slot>

    <x-wa.stats label="Campaign summary" :items="[
        ['label' => 'Messages sent', 'value' => number_format($sent), 'context' => 'Across '.count($campaigns).' '.Str::plural('campaign', count($campaigns)), 'icon' => 'send'],
        ['label' => 'Delivered', 'value' => ($sent ? round(100 * $delivered / $sent) : 0).'%', 'context' => number_format($delivered).' '.Str::plural('message', $delivered), 'icon' => 'ticks', 'tone' => 'success'],
        ['label' => 'Replies', 'value' => number_format($replied), 'context' => 'Open them in Chats', 'icon' => 'message'],
        ['label' => 'Failed', 'value' => number_format($failed), 'context' => $failed ? 'See the reason in each report' : 'Every message went out', 'icon' => 'warning', 'tone' => $failed ? 'danger' : 'neutral'],
    ]" />
    <x-wa.data-table id="wa-campaigns" :data-wa-follow="$countOf('running') ? 'campaigns' : null" caption="Campaigns" :columns="['Campaign', 'Number', 'Status', 'Progress', 'Delivered', 'Send time', 'Actions']" search-label="Search campaigns" :filters="[
        ['key' => 'all', 'label' => 'All', 'count' => count($campaigns)],
        ['key' => 'scheduled', 'label' => 'Scheduled', 'count' => $countOf('scheduled')],
        ['key' => 'running', 'label' => 'Running', 'count' => $countOf('running')],
        ['key' => 'paused', 'label' => 'Paused', 'count' => $countOf('paused')],
        ['key' => 'completed', 'label' => 'Completed', 'count' => $countOf('completed')],
        ['key' => 'failed', 'label' => 'Failed', 'count' => $countOf('failed')],
    ]">
        @foreach($campaigns as $row)
            <tr role="row" data-wa-row data-filter="{{ $row['status'] }}" data-search="{{ $row['name'] }} {{ $row['template'] }}">
                <x-wa.cell head label="Campaign"><a class="wa-row-link" href="{{ route('workspace.whatsapp.campaigns.show', $row['public_id']) }}">{{ $row['name'] }}</a><small>{{ $row['note'] ?? $row['template'] }}</small></x-wa.cell>
                <x-wa.cell label="Number"><x-wa.channel-badge :channel="$row['channel']" /></x-wa.cell>
                <x-wa.cell label="Status"><x-wa.status-pill :status="$row['status']" /></x-wa.cell>
                <x-wa.cell label="Progress"><span class="wa-progress"><span>{{ number_format($row['sent']) }} of {{ number_format($row['recipients']) }}</span><progress max="{{ max(1, $row['recipients']) }}" value="{{ $row['sent'] }}" aria-label="Messages sent"></progress></span></x-wa.cell>
                <x-wa.cell label="Delivered">{{ number_format($row['delivered']) }}</x-wa.cell>
                <x-wa.cell label="Send time">{{ DisplayTime::format($row['send_at'], 'd M, g:i a') }}</x-wa.cell>
                <x-wa.cell label="Actions" class="wa-cell-actions"><x-wa.row-menu :id="'wa-campaign-menu-'.$loop->index" :label="'Actions for '.$row['name']">
                    <a href="{{ route('workspace.whatsapp.campaigns.show', $row['public_id']) }}"><x-icon name="chart" />View report</a>
                    <a href="{{ route('workspace.whatsapp.campaigns.create', ['from' => $row['public_id']]) }}"><x-icon name="copy" />Duplicate</a>
                    @if(in_array($row['status'], ['running', 'scheduled'], true))<button type="button" data-wa-action="POST campaigns/{{ $row['public_id'] }}/pause" data-wa-done="Campaign paused"><x-icon name="pause" />Pause</button>
                    @elseif($row['status'] === 'paused')<button type="button" data-wa-action="POST campaigns/{{ $row['public_id'] }}/resume" data-wa-done="Campaign resumed"><x-icon name="play" />Resume</button>@endif
                </x-wa.row-menu></x-wa.cell>
            </tr>
        @endforeach
    </x-wa.data-table>
</x-wa.page>
