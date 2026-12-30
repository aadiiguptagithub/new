@props(['name', 'phone' => null, 'whatsapp' => null, 'lead' => null, 'from' => 'leads', 'chat' => null, 'log' => null])
@use('App\Domain\WhatsApp\WhatsAppModule')
{{-- Call, WhatsApp, WhatsApp inside the CRM and copy, the same for a line of every list. "lead" is the lead whose page this
     member may open: the call icon opens the full "Log call". For a client of the BOQ or site visit team "log" is the address of their
     own short one; without either the icon only dials. "chat" is where the chat in the CRM opens, by default the lead's own page. --}}
@php($chat ??= $lead !== null && WhatsAppModule::enabled() ? route('workspace.leads.whatsapp', $lead) : null)
@if($phone || $whatsapp)
    <div {{ $attributes->merge(['role' => 'group', 'aria-label' => 'Quick actions for '.$name]) }}>
        @if($phone && $lead !== null)
            <button type="button" class="ld-quick-icon is-call" data-dialog-open="log-call-drawer" data-drawer-url="{{ route('workspace.leads.call.drawer', ['lead' => $lead, 'from' => $from]) }}"
                data-drawer-title="Log call" data-dial-phone="{{ $phone }}" title="Call {{ $phone }}" aria-label="Call {{ $name }}"><x-icon name="phone" /></button>
        @elseif($phone)
            <x-team-call-link class="ld-quick-icon is-call" :phone="$phone" :log="$log" title="Call {{ $phone }}" aria-label="Call {{ $name }}"><x-icon name="phone" /></x-team-call-link>
        @endif
        @if($whatsapp)
            <a class="ld-quick-icon is-whatsapp" href="https://wa.me/{{ $whatsapp }}" target="_blank" rel="noopener noreferrer" title="Open WhatsApp app (+{{ $whatsapp }})" aria-label="Open WhatsApp app for {{ $name }}"><x-icon name="whatsapp" /></a>
        @endif
        @if($whatsapp && $chat !== null)
            <a class="ld-quick-icon is-crm-chat" href="{{ $chat }}" title="CRM WhatsApp inbox" aria-label="CRM WhatsApp inbox for {{ $name }}"><x-icon name="message" /></a>
        @endif
        @if($phone)
            <button type="button" class="ld-quick-icon is-copy" data-copy-text="{{ $phone }}" data-copy-icon="1" title="Copy phone number" aria-label="Copy phone number {{ $phone }}"><x-icon name="copy" /></button>
        @endif
    </div>
@endif
