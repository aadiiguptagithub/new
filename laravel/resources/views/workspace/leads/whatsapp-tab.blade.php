{{-- The WhatsApp chat of this lead: the same inbox as WhatsApp > Chats, for one person (whatsapp/inbox.blade.php). --}}
@php $manages = Gate::allows(App\Domain\Identity\Permission::ManageCompany->value); @endphp
<div class="wa-page wa-page-lead" data-wa-page="{{ $channels === [] ? '' : 'chat' }}" data-wa-csrf="{{ csrf_token() }}"
    data-wa-api="{{ Str::beforeLast(route('workspace.api.whatsapp.connections.index', absolute: false), '/connections') }}" data-wa-pages="{{ Str::beforeLast(route('workspace.whatsapp.chats', absolute: false), '/chats') }}">
    @unless($inPlan)
        <x-wa.plan-notice />
    @endunless
    @if($channels === [] && ! $inPlan)
        <x-wa.empty-state icon="whatsapp" title="WhatsApp chat comes with a paid plan" text="After the upgrade you connect your number once, and the chat with every lead shows here." />
    @elseif($channels === [])
        <x-wa.empty-state icon="whatsapp" title="No WhatsApp number is connected" :text="$manages ? 'Connect your WhatsApp API number once. The chat with every lead then shows here.' : 'The chat shows here after your studio shares a WhatsApp number with you.'">
            @if($manages)<x-wa.button variant="primary" icon="link" :href="route('workspace.whatsapp.connections')">Connect WhatsApp</x-wa.button>@endif
        </x-wa.empty-state>
    @else
        @include('whatsapp.inbox')
    @endif
</div>
