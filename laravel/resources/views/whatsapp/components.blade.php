{{-- For reviewing the design outside production. Every value on this page is invented. --}}
@php
    $channels = [
        ['name' => 'Studio main', 'phone' => '+91 00000 00001', 'type' => 'official', 'status' => 'connected'],
        ['name' => 'Site team', 'phone' => '+91 00000 00002', 'type' => 'official', 'status' => 'attention'],
        ['name' => 'New showroom', 'phone' => '+91 00000 00003', 'type' => 'official', 'status' => 'connecting'],
    ];
    $longName = ['name' => 'Showroom and site coordination team', 'type' => 'official', 'status' => 'paused'];
    $template = ['body' => 'Hello {'.'{1}'.'}, your site visit is on *{'.'{2}'.'}*.', 'samples' => [1 => 'Asha', 2 => 'Saturday, 11 am'], 'buttons' => [['type' => 'quick_reply', 'label' => 'Confirm'], ['type' => 'url', 'label' => 'See location']]];
@endphp
@php($markup = 'Hello {'.'{1}'.'}, please review it by _Friday_. The ~old rate~ no longer applies.')
<x-wa.page :panel="$panel" :account="$account" title="Component sheet" help="Every shared WhatsApp component in each of its states, for review." :back-href="route('workspace.whatsapp.connections')" back-label="Connections">
    <x-wa.card title="Channel badge" description="Shown wherever a message, chat, template or campaign appears.">
        <div class="wa-inline">@foreach($channels as $channel)<x-wa.channel-badge :channel="$channel" show-status />@endforeach<x-wa.channel-badge :channel="$longName" show-status /></div>
        <div class="wa-inline">@foreach($channels as $channel)<x-wa.channel-badge :channel="$channel" />@endforeach</div>
    </x-wa.card>
    <x-wa.card title="Status pill">
        <div class="wa-inline">@foreach(['connected', 'connecting', 'attention', 'disconnected', 'draft', 'pending', 'approved', 'rejected', 'paused', 'disabled', 'failed', 'queued', 'sent', 'delivered', 'read', 'replied', 'scheduled', 'running', 'completed'] as $status)<x-wa.status-pill :status="$status" />@endforeach</div>
    </x-wa.card>
    <x-wa.stats label="Stat" :items="[
        ['label' => 'Connected', 'value' => '1', 'context' => 'of 3 numbers', 'icon' => 'check'],
        ['label' => 'Messages today', 'value' => '1,28,450', 'context' => 'Sent and received', 'icon' => 'message'],
        ['label' => 'Campaigns', 'value' => '0', 'context' => 'None running', 'icon' => 'megaphone'],
    ]" />
    <x-wa.skeleton shape="stats" />
    <x-wa.data-table id="wa-sheet-table" caption="Data table" :columns="['Number', 'Type', 'Status', 'Actions']" search-label="Search numbers" :page-size="2" :filters="[['key' => 'all', 'label' => 'All', 'count' => 3], ['key' => 'connected', 'label' => 'Connected', 'count' => 1], ['key' => 'attention', 'label' => 'Needs attention', 'count' => 1]]">
        @foreach($channels as $channel)
            <tr role="row" data-wa-row data-filter="{{ $channel['status'] }}" data-search="{{ $channel['name'] }} {{ $channel['phone'] }}">
                <x-wa.cell head label="Number">{{ $channel['phone'] }}</x-wa.cell>
                <x-wa.cell label="Type"><x-wa.channel-badge :channel="$channel" /></x-wa.cell>
                <x-wa.cell label="Status"><x-wa.status-pill :status="$channel['status']" /></x-wa.cell>
                <x-wa.cell label="Actions" class="wa-cell-actions"><x-wa.row-menu :id="'wa-sheet-menu-'.$loop->index" :label="'Actions for '.$channel['name']"><button type="button">Pause</button><button type="button" disabled>Set as default</button></x-wa.row-menu></x-wa.cell>
            </tr>
        @endforeach
    </x-wa.data-table>
    <x-wa.card title="Drawer, dialog and toast">
        <div class="wa-inline">
            <x-wa.button data-dialog-open="wa-sheet-drawer">Open drawer</x-wa.button>
            <x-wa.button data-dialog-open="wa-sheet-dialog">Open dialog</x-wa.button>
            <x-wa.button data-wa-toast="Template saved" data-wa-toast-text="You can submit it for review now.">Show success toast</x-wa.button>
            <x-wa.button data-wa-toast="Message not sent" data-wa-toast-text="Reconnect Site team, then send it again." data-wa-toast-tone="error">Show error toast</x-wa.button>
        </div>
    </x-wa.card>
    <x-wa.card title="Stepper">
        <x-wa.stepper label="First step" :steps="['Basics', 'Audience', 'Message', 'Schedule', 'Review']" :current="1" />
        <x-wa.stepper label="Third step" :steps="['Basics', 'Audience', 'Message', 'Schedule', 'Review']" :current="3" />
        <x-wa.stepper label="Step with a problem" :steps="['Basics', 'Audience', 'Message', 'Schedule', 'Review']" :current="4" :error="2" />
    </x-wa.card>
    <x-wa.card title="Fields">
        <div class="wa-grid-2">
            <x-wa.copy-field id="wa-sheet-copy" label="Callback URL" value="https://example.test/whatsapp/webhook/sample" hint="Paste this into your Meta app." />
            <x-wa.copy-field id="wa-sheet-copy-none" label="Verify token" value="" hint="Created after you save the number." />
            <x-wa.secret-field id="wa-sheet-secret" label="App secret" hint="Same page as the App ID" />
            <x-wa.secret-field id="wa-sheet-secret-error" label="Permanent token" error="Enter the permanent token from your Meta app." />
            <x-wa.secret-field id="wa-sheet-secret-off" label="Two-step PIN" disabled placeholder="Saved" hint="Choose Replace to change it." />
        </div>
    </x-wa.card>
    <x-wa.card title="Dropzone">
        <div class="wa-grid-2">
            <x-wa.dropzone id="wa-sheet-drop" label="Choose an image or drop it here" hint="JPG or PNG, up to 5 MB" accept="image/jpeg,image/png" />
            <x-wa.dropzone id="wa-sheet-drop-error" label="Choose a contact list or drop it here" hint="Excel or CSV, up to 5 MB" accept=".xlsx,.csv" error="contacts.pdf is not an Excel or CSV file. Choose another file." />
            <x-wa.dropzone id="wa-sheet-drop-off" label="Choose a document or drop it here" hint="Connect an official number first" accept=".pdf" disabled />
        </div>
    </x-wa.card>
    <x-wa.card title="Phone preview">
        <div class="wa-phones">
            <x-wa.phone-preview header="image" :body="$template['body']" footer="Sent by your studio" :buttons="$template['buttons']" :samples="$template['samples']" />
            <x-wa.phone-preview header="text" header-text="Your quotation is ready" :body="$markup" :buttons="[['type' => 'url', 'label' => 'View quotation'], ['type' => 'phone', 'label' => 'Call the studio']]" />
            <x-wa.phone-preview />
        </div>
    </x-wa.card>
    <x-wa.card title="Empty and error states">
        <x-wa.empty-state icon="message" title="No chats yet" text="New messages to your connected numbers appear here."><x-wa.button href="{{ route('workspace.whatsapp.connections') }}">View connections</x-wa.button></x-wa.empty-state>
        <x-wa.empty-state tone="error" title="Could not load chats" text="The server did not answer. Check your internet connection, then try again."><x-wa.button>Try again</x-wa.button></x-wa.empty-state>
    </x-wa.card>
    <x-wa.skeleton :rows="3" />
    <x-wa.skeleton shape="chat" :rows="4" />
    <x-wa.skeleton shape="form" :rows="3" />

    <x-wa.sheet id="wa-sheet-drawer" title="Studio main" description="Focus stays in this drawer until you close it.">
        <x-wa.secret-field id="wa-drawer-secret" label="App secret" />
        <x-slot:footer><x-wa.button data-dialog-close>Cancel</x-wa.button><x-wa.button variant="primary" data-dialog-close>Close drawer</x-wa.button></x-slot>
    </x-wa.sheet>
    <x-wa.dialog id="wa-sheet-dialog" title="Disconnect Site team?">
        <p>Site team stops receiving messages here. Past chats stay in the CRM.</p>
        <x-slot:footer><x-wa.button data-dialog-close>Keep connected</x-wa.button><x-wa.button variant="danger" data-dialog-close>Disconnect Site team</x-wa.button></x-slot>
    </x-wa.dialog>
</x-wa.page>
