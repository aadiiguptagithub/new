@php
    $manages = Gate::allows(App\Domain\Identity\Permission::ManageCompany->value);
@endphp
<x-wa.page :panel="$panel" :account="$account" :in-plan="$inPlan" :state="$channels === [] ? 'empty' : 'ready'" script="chat" inbox title="Chats" help="Reply to customers and decide which messages are leads.">
    <x-slot:empty>
        @if($anyChannel)
            <x-wa.empty-state icon="message" title="No number is shared with you" :text="$manages ? 'Open the number in Connections, then switch yourself on under Staff access.' : 'Ask the person who manages your workspace to give you access to a WhatsApp number.'">
                @if($manages)<x-wa.button variant="primary" :href="route('workspace.whatsapp.connections')">Go to Connections</x-wa.button>@endif
            </x-wa.empty-state>
        @else
            <x-wa.empty-state icon="message" title="No number is connected" :text="$manages ? 'Connect a WhatsApp number. New messages to it then appear here.' : 'Messages appear here after your workspace connects a WhatsApp number.'">
                @if($manages)<x-wa.button variant="primary" :href="route('workspace.whatsapp.connections')">Go to Connections</x-wa.button>@endif
            </x-wa.empty-state>
        @endif
    </x-slot>

    @include('whatsapp.inbox')
</x-wa.page>
