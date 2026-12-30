@use('App\Domain\WhatsApp\WhatsAppModule')
{{-- The lead and how to reach the client, as in the leads table. Takes the "lead" of a DeskList, its address "url", the "chip" beside the
     name (green when "chipped"), "opensLead", "chatLeads", "callLeads", "from" (the module the icons belong to) and the row icons. --}}
<th scope="row" class="ld-lead-cell">
    <div class="client-person ld-person-wrap">
        <div class="ld-person-body">
            <div class="ld-identity-line">
                <a class="ld-name-link" href="{{ $url }}"><strong>{{ $lead->name }}</strong></a>
                <span @class(['ld-count-chip', 'is-repeat' => $chipped])>{{ $chip }}</span>
            </div>
            <div class="ld-contact-line">
                @if($lead->phone){!! $icons['line-phone'] !!}<span class="ld-phone-text">{{ $lead->phone }}</span>@endif
                @if($lead->phone && $lead->email)<span class="ld-dot-sep" aria-hidden="true">·</span>@endif
                @if($lead->email)<span class="ld-email-text" title="{{ $lead->email }}">{{ $lead->email }}</span>@endif
                @if(! $lead->phone && ! $lead->email)<span class="muted">No contact saved</span>@endif
            </div>
            @if($lead->boq)<div class="ld-meta-line"><span class="ld-submit-line">{{ $lead->boq->name }} · Rev {{ $lead->boq->revision }}</span></div>@endif
        </div>
        <x-lead-quick-actions class="ld-hover-actions" :name="$lead->name" :phone="$lead->phone" :whatsapp="WhatsAppModule::ofLead($lead->phone, $lead->whatsapp)"
            :lead="$opensLead ? $lead->ref : null" :from="$from" :log="in_array((int) $lead->id, $callLeads, true) ? route('workspace.team-calls.show', $lead->ref) : null"
            :chat="in_array((int) $lead->id, $chatLeads, true) ? route('workspace.whatsapp.chats', ['lead' => $lead->ref]) : null" />
    </div>
</th>
