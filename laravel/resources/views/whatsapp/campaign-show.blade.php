@use('App\Support\DisplayTime')
@use('App\Domain\WhatsApp\WhatsAppModule')
@php
    $share = fn (int $value, int $of): string => ($of ? (string) round(100 * $value / $of) : '0').'%';
    $address = route('workspace.whatsapp.campaigns.show', $campaign['public_id']);
    $filters = [['key' => 'all', 'label' => 'All', 'count' => array_sum($statuses), 'href' => $address]];
    foreach (['queued' => 'Waiting', 'sent' => 'Sent', 'delivered' => 'Delivered', 'read' => 'Read', 'replied' => 'Replied', 'failed' => 'Failed'] as $key => $label) {
        $filters[] = ['key' => $key, 'label' => $label, 'count' => $statuses[$key] ?? 0, 'href' => $address.'?status='.$key];
    }
@endphp
<x-wa.page :panel="$panel" :account="$account" :in-plan="$inPlan" :title="$campaign['name']" :help="number_format($campaign['recipients']).' '.Str::plural('recipient', $campaign['recipients']).', template '.$campaign['template']" :back-href="route('workspace.whatsapp.campaigns')" back-label="Campaigns">
    <x-slot:actions><x-wa.button icon="copy" :href="route('workspace.whatsapp.campaigns.create', ['from' => $campaign['public_id']])">Duplicate</x-wa.button>
        @if(in_array($campaign['status'], ['running', 'scheduled'], true))<x-wa.button icon="pause" data-wa-action="POST campaigns/{{ $campaign['public_id'] }}/pause" data-wa-done="Campaign paused">Pause</x-wa.button>
        @elseif($campaign['status'] === 'paused')<x-wa.button variant="primary" icon="play" data-wa-action="POST campaigns/{{ $campaign['public_id'] }}/resume" data-wa-done="Campaign resumed">Resume</x-wa.button>@endif</x-slot>

    <div class="wa-inline"><x-wa.status-pill :status="$campaign['status']" /><x-wa.channel-badge :channel="$campaign['channel']" show-status /><span class="wa-hint">Send time {{ DisplayTime::format($campaign['send_at'], 'd M Y, g:i a', true) }}</span></div>
    @if($campaign['note'])<div class="wa-warning"><x-icon name="warning" /><p>{{ $campaign['note'] }}</p></div>@endif
    <x-wa.stats label="Campaign results" :items="[
        ['label' => 'Sent', 'value' => number_format($campaign['sent']), 'context' => $share($campaign['sent'], $campaign['recipients']).' of recipients', 'icon' => 'send'],
        ['label' => 'Delivered', 'value' => number_format($campaign['delivered']), 'context' => $share($campaign['delivered'], $campaign['sent']).' of sent', 'icon' => 'ticks', 'tone' => 'success'],
        ['label' => 'Replied', 'value' => number_format($campaign['replied']), 'context' => $share($campaign['replied'], $campaign['delivered']).' of delivered', 'icon' => 'message'],
        ['label' => 'Failed', 'value' => number_format($campaign['failed']), 'context' => $share($campaign['failed'], $campaign['recipients']).' of recipients', 'icon' => 'warning', 'tone' => $campaign['failed'] ? 'danger' : 'neutral'],
    ]" />
    <x-wa.card title="Delivery" description="How far the messages have reached. People who switched off read receipts are not counted as read.">
        <ul class="wa-funnel" @if($campaign['status'] === 'running') data-wa-follow="campaigns/{{ $campaign['public_id'] }}" @endif>@foreach(['Recipients' => 'recipients', 'Sent' => 'sent', 'Delivered' => 'delivered', 'Read' => 'read', 'Replied' => 'replied'] as $label => $key)<li><span>{{ $label }}</span><progress max="{{ max(1, $campaign['recipients']) }}" value="{{ $campaign[$key] }}" aria-label="{{ $label }}"></progress><strong>{{ number_format($campaign[$key]) }}</strong><em>{{ $share($campaign[$key], $campaign['recipients']) }}</em></li>@endforeach</ul>
    </x-wa.card>
    <x-wa.data-table id="wa-recipients" caption="Recipients" :columns="['Contact', 'Status', 'Reason', 'Updated', 'Actions']" search-label="Search recipients" :pages="$recipients" :search="$filter['search'] ?? ''" :current="$filter['status'] ?? 'all'" :filters="$filters">
        @foreach($recipients as $row)
            @php($phone = WhatsAppModule::display($row->phone))
            @php($name = $row->name ?? $phone)
            <tr role="row" @if($loop->last) data-last @endif>
                <x-wa.cell head label="Contact"><span class="wa-person"><x-wa.avatar :name="$name" /><span>{{ $name }}@if($row->name)<small>{{ $phone }}</small>@endif</span></span></x-wa.cell>
                <x-wa.cell label="Status"><x-wa.status-pill :status="$row->status === 'sending' ? 'queued' : $row->status" /></x-wa.cell>
                <x-wa.cell label="Reason">{{ $row->status === 'failed' ? ($row->reason ?? 'Meta gave no reason') : 'None' }}</x-wa.cell>
                <x-wa.cell label="Updated">{{ DisplayTime::format($row->updated_at, 'd M, g:i a') }}</x-wa.cell>
                <x-wa.cell label="Actions" class="wa-cell-actions">@if($row->conversation)<x-wa.button size="sm" :href="route('workspace.whatsapp.chats', ['chat' => $row->conversation])">Open chat<span class="sr-only"> with {{ $name }}</span></x-wa.button>@endif</x-wa.cell>
            </tr>
        @endforeach
    </x-wa.data-table>
</x-wa.page>
