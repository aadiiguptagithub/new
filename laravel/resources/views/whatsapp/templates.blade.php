@use('App\Support\DisplayTime')
@php($countOf = fn (string $key): int => count(array_filter($templates, fn ($row) => $row['status'] === $key)))
<x-wa.page :panel="$panel" :account="$account" :in-plan="$inPlan" :state="$templates === [] ? 'empty' : 'ready'" title="Templates" help="Messages approved by Meta for starting a chat or sending a campaign.">
    @if($channels !== [])<x-slot:actions><x-wa.button icon="refresh" data-wa-action="POST templates/sync" data-wa-busy="Syncing…" data-wa-done="Templates are up to date with Meta">Sync with Meta</x-wa.button><x-wa.button variant="primary" icon="add" :href="route('workspace.whatsapp.templates.create')">New template</x-wa.button></x-slot> @endif
    <x-slot:empty>
        @if($channels === [])<x-wa.empty-state icon="template" title="Connect a number first" text="Templates belong to the WhatsApp account behind an official number."><x-wa.button variant="primary" :href="route('workspace.whatsapp.connections')">Go to Connections</x-wa.button></x-wa.empty-state>
        @else<x-wa.empty-state icon="template" title="Create your first template" text="Meta reviews each template before you can send it. Already have some in Meta? Use Sync with Meta."><x-wa.button variant="primary" :href="route('workspace.whatsapp.templates.create')">New template</x-wa.button></x-wa.empty-state>@endif
    </x-slot>
    <x-slot:extras><x-wa.confirm /></x-slot>

    <x-wa.stats label="Template summary" :items="[
        ['label' => 'Approved', 'value' => $countOf('approved'), 'context' => 'Ready to send', 'icon' => 'check', 'tone' => 'success'],
        ['label' => 'In review', 'value' => $countOf('pending'), 'context' => 'Meta usually replies within a day', 'icon' => 'clock', 'tone' => 'warning'],
        ['label' => 'Rejected', 'value' => $countOf('rejected'), 'context' => 'Edit and submit again', 'icon' => 'ban', 'tone' => 'danger'],
        ['label' => 'Paused', 'value' => $countOf('paused') + $countOf('disabled'), 'context' => 'Low quality or switched off', 'icon' => 'pause'],
    ]" />
    <x-wa.data-table id="wa-templates" caption="Templates" :columns="['Template', 'Category', 'Language', 'Number', 'Status', 'Updated', 'Actions']" search-label="Search templates" :filters="[
        ['key' => 'all', 'label' => 'All', 'count' => count($templates)],
        ['key' => 'approved', 'label' => 'Approved', 'count' => $countOf('approved')],
        ['key' => 'pending', 'label' => 'In review', 'count' => $countOf('pending')],
        ['key' => 'draft', 'label' => 'Drafts', 'count' => $countOf('draft')],
        ['key' => 'rejected', 'label' => 'Rejected', 'count' => $countOf('rejected')],
        ['key' => 'paused', 'label' => 'Paused', 'count' => $countOf('paused') + $countOf('disabled')],
    ]">
        @foreach($templates as $row)
            <tr role="row" data-wa-row data-filter="{{ $row['status'] === 'disabled' ? 'paused' : $row['status'] }}" data-search="{{ $row['name'] }} {{ $row['body'] }}">
                <x-wa.cell head label="Template"><button type="button" class="wa-row-link" data-dialog-open="wa-template-{{ $loop->index }}">{{ $row['name'] }}</button><small class="wa-clip">{{ $row['body'] === '' ? 'No message yet' : $row['body'] }}</small></x-wa.cell>
                <x-wa.cell label="Category"><span class="wa-tag">{{ ucfirst($row['category']) }}</span></x-wa.cell>
                <x-wa.cell label="Language">{{ $row['language_label'] }}</x-wa.cell>
                <x-wa.cell label="Number"><x-wa.channel-badge :channel="$row['channel']" /></x-wa.cell>
                <x-wa.cell label="Status"><x-wa.status-pill :status="$row['status']" /></x-wa.cell>
                <x-wa.cell label="Updated">{{ DisplayTime::format($row['updated_at'], 'd M, g:i a') }}</x-wa.cell>
                <x-wa.cell label="Actions" class="wa-cell-actions"><x-wa.row-menu :id="'wa-template-menu-'.$loop->index" :label="'Actions for '.$row['name']">
                    <button type="button" data-dialog-open="wa-template-{{ $loop->index }}"><x-icon name="eye" />Preview</button>
                    @if($row['editable'])<a href="{{ route('workspace.whatsapp.templates.edit', $row['public_id']) }}"><x-icon name="edit" />Edit</a>@endif
                    @if($row['unsupported'] === null)<button type="button" data-wa-action="POST templates/{{ $row['public_id'] }}/duplicate" data-wa-done="Copy created" data-wa-goto="templates/:id/edit"><x-icon name="copy" />Duplicate</button>@endif
                    <button type="button" class="wa-menu-danger" data-dialog-open="wa-confirm" data-wa-ask-title="Delete {{ $row['name'] }}?" data-wa-ask-text="{{ $row['in_meta'] ? 'This template is deleted here and in Meta. Meta does not allow the same name again for 30 days.' : 'This draft is deleted. Meta never got it.' }}" data-wa-ask-no="Keep template" data-wa-ask-yes="Delete" data-wa-ask-action="DELETE templates/{{ $row['public_id'] }}" data-wa-ask-done="Template deleted"><x-icon name="trash" />Delete</button>
                </x-wa.row-menu></x-wa.cell>
            </tr>
        @endforeach
    </x-wa.data-table>
    @foreach($templates as $row)
        <x-wa.sheet id="wa-template-{{ $loop->index }}" :title="$row['name']" :description="ucfirst($row['category']).', '.$row['language_label']">
            <div class="wa-inline"><x-wa.status-pill :status="$row['status']" /><x-wa.channel-badge :channel="$row['channel']" /></div>
            @if(in_array($row['status'], ['rejected', 'paused', 'disabled'], true))<div class="wa-warning"><x-icon name="warning" /><div><strong>{{ ['rejected' => 'Why Meta rejected it', 'paused' => 'Why Meta paused it', 'disabled' => 'Why it is switched off'][$row['status']] }}</strong><p>{{ $row['rejected_reason'] ?? 'Meta gave no reason. Open this template in WhatsApp Manager to see more.' }}</p></div></div>@endif
            @if($row['unsupported'])<div class="wa-note"><x-icon name="help" /><p>{{ $row['unsupported'] }}</p></div>@endif
            <x-wa.phone-preview :header="$row['header']" :header-text="$row['header_text']" :body="$row['body']" :footer="$row['footer']" :buttons="$row['buttons']" :samples="$row['samples']" :label="'Preview of '.$row['name']" />
            <x-slot:footer><x-wa.button data-dialog-close>Close</x-wa.button>@if($row['editable'])<x-wa.button variant="primary" :href="route('workspace.whatsapp.templates.edit', $row['public_id'])">Edit template</x-wa.button>@elseif($row['status'] === 'approved' && $row['unsupported'] === null)<x-wa.button variant="primary" :href="route('workspace.whatsapp.campaigns.create')">Use in a campaign</x-wa.button>@endif</x-slot>
        </x-wa.sheet>
    @endforeach
</x-wa.page>
