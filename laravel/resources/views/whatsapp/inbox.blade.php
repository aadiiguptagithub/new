{{-- The team inbox. With $solo it shows the chat of one lead, without the list: workspace/leads/whatsapp-tab.blade.php --}}
@php
    $solo ??= null;
    // The client whose icon was pressed in a list, and the BOQ team or a site visitor, who only chat here and decide nothing about the lead.
    $client ??= null;
    $limited ??= false;
    $starts = $client !== null && $client['chat'] === null;
    $setup = ['channels' => $channels, 'staff' => $staff, 'stages' => $stages, 'templates' => $templates, 'plans' => $plans, 'manages' => Gate::allows(App\Domain\Identity\Permission::ManageCompany->value), 'leads' => route('workspace.leads.index', absolute: false), 'solo' => $solo, 'client' => $client, 'limited' => $limited];
@endphp
<script type="application/json" data-wa-chat-data>@json($setup)</script>
<div class="wa-inbox" data-wa-inbox data-view="{{ $solo || $client ? 'thread' : 'list' }}" data-info="closed" @if($solo) data-solo @endif>
    <aside class="wa-inbox-list" aria-label="Chat list" @if($solo) hidden @endif>
        <header>
            <div class="wa-inbox-title"><{{ $solo ? 'h2' : 'h1' }}>Chats</{{ $solo ? 'h2' : 'h1' }}><span class="wa-live" data-wa-live data-state="live"><i></i><span role="status">Live</span></span></div>
            <label class="sr-only" for="wa-chat-channel">Number</label>
            <select id="wa-chat-channel" data-wa-channel @if(count($channels) === 1) hidden @endif><option value="">All numbers</option>@foreach($channels as $channel)<option value="{{ $channel['public_id'] }}">{{ $channel['name'] }}</option>@endforeach</select>
            <div class="wa-search"><x-icon name="search" /><input type="search" aria-label="Search by name, phone or message" placeholder="Search name, phone or message" autocomplete="off" maxlength="80" data-wa-chat-search></div>
            <div class="wa-filter-row" role="group" aria-label="Filter chats" data-wa-chat-filters @if($limited) hidden @endif>@foreach(['all' => 'All', 'unread' => 'Unread', 'mine' => 'Mine', 'unassigned' => 'Unassigned', 'lead' => 'Leads', 'undecided' => 'Undecided'] as $key => $label)<button type="button" data-filter="{{ $key }}" aria-pressed="{{ $key === 'all' ? 'true' : 'false' }}">{{ $label }}<span></span></button>@endforeach</div>
        </header>
        <ul data-wa-chat-list aria-label="Chats" aria-busy="true"><li><x-wa.skeleton shape="form" :rows="5" /><span class="sr-only" role="status">Loading chats</span></li></ul>
    </aside>

    <section class="wa-thread" aria-label="Conversation">
        <div class="wa-no-chat">@if($solo && ! $inPlan)
            <x-wa.empty-state icon="whatsapp" title="No WhatsApp chat with this lead yet" text="A chat can be started from here once your plan includes WhatsApp." />
        @elseif($solo)
            <x-wa.empty-state icon="whatsapp" title="No WhatsApp chat with this lead yet" text="Start the chat here. Messages the client sends to your number appear on this page by themselves.">
                <x-wa.button variant="primary" icon="send" data-wa-start>Start WhatsApp chat</x-wa.button>
            </x-wa.empty-state>
        @elseif($starts)
            <x-wa.empty-state icon="whatsapp" :title="'No WhatsApp chat with '.$client['name'].' yet'" :text="$inPlan ? 'Start the chat here. Messages the client sends to your number appear on this page by themselves.' : 'A chat can be started from here once your plan includes WhatsApp.'">
                @if($inPlan)<x-wa.button variant="primary" icon="send" data-wa-start>Start WhatsApp chat</x-wa.button>@endif
                <x-wa.button :href="route('workspace.whatsapp.chats')">All chats</x-wa.button>
            </x-wa.empty-state>
        @else
            <x-wa.empty-state icon="message" title="Choose a chat" text="Pick a contact from the list to read and reply." />
        @endif</div>
        <header class="wa-thread-head">
            <x-wa.button variant="ghost" size="icon" icon="forward" class="wa-thread-back" data-wa-to-list aria-label="Back to chats" />
            <div class="wa-thread-who" data-wa-who></div>
            <div class="wa-inline">
                <x-wa.button size="sm" icon="template" data-dialog-open="wa-chat-templates" data-wa-template-button>Send template</x-wa.button>
                <x-wa.button variant="ghost" size="icon" icon="user" data-wa-info-toggle aria-expanded="false" aria-controls="wa-chat-info" aria-label="Contact details" :hidden="$limited" />
            </div>
        </header>
        <div class="wa-decide" data-wa-decide hidden><p><strong>Is this a lead?</strong> Decide once, you can change it later.</p><div class="wa-inline"><x-wa.button size="sm" data-wa-not-lead>Not a lead</x-wa.button><x-wa.button variant="primary" size="sm" icon="add" data-dialog-open="wa-add-lead">Add as lead</x-wa.button></div></div>
        <div class="wa-messages" data-wa-messages tabindex="0" role="log" aria-label="Messages" aria-live="polite"></div>
        <button type="button" class="wa-jump" data-wa-jump hidden><x-icon name="chevron" /><span>Latest messages</span></button>
        <div class="wa-composer" data-wa-composer data-mode="reply">
            <p class="wa-window" data-wa-window></p>
            <div class="wa-closed" data-wa-closed hidden><div><strong data-wa-closed-title></strong><p data-wa-closed-text></p></div><x-wa.button variant="primary" size="sm" data-dialog-open="wa-chat-templates" data-wa-closed-template>Send template</x-wa.button></div>
            <div class="wa-compose-box" data-wa-compose-box>
                <div class="wa-attachment" data-wa-attachment hidden></div>
                <label class="sr-only" for="wa-message">Message</label>
                <textarea id="wa-message" rows="1" maxlength="4096" placeholder="Type a message" data-wa-input></textarea>
                <div class="wa-compose-bar">
                    <div class="wa-segments wa-segments-sm" role="group" aria-label="Message type"><button type="button" data-wa-mode="reply" aria-pressed="true">Reply</button><button type="button" data-wa-mode="note" aria-pressed="false">Note</button></div>
                    <x-wa.button variant="ghost" size="icon" icon="smile" popovertarget="wa-emoji" aria-label="Add emoji" />
                    <div class="wa-menu wa-emoji" id="wa-emoji" popover data-wa-menu data-wa-emoji>@foreach(['🙂', '😊', '👍', '🙏', '👏', '🎉', '✅', '❤️', '🏠', '🛋️', '📐', '🎨', '📅', '📍', '📞', '🙌'] as $emoji)<button type="button" aria-label="Add {{ $emoji }}">{{ $emoji }}</button>@endforeach</div>
                    <x-wa.button variant="ghost" size="icon" icon="attach" data-wa-attach aria-label="Attach a file" />
                    <input type="file" class="sr-only" tabindex="-1" aria-label="File to attach" accept="image/jpeg,image/png,application/pdf,.xlsx,.docx" data-wa-file>
                    <x-wa.button variant="ghost" size="icon" icon="bolt" popovertarget="wa-quick" aria-label="Quick replies" />
                    <div class="wa-menu wa-quick" id="wa-quick" popover data-wa-menu data-wa-quick>@foreach(['Thank you for writing to us. A designer will reply shortly.', 'Could you share your floor plan and the city?', 'We are free for a site visit this Saturday. Does 11 am suit you?'] as $reply)<button type="button">{{ $reply }}</button>@endforeach</div>
                    <x-wa.button variant="primary" size="icon" icon="send" class="wa-send" data-wa-send aria-label="Send message" disabled />
                </div>
            </div>
        </div>
    </section>

    <aside class="wa-info" id="wa-chat-info" aria-label="Contact details" data-wa-info></aside>
</div>

<x-wa.dialog id="wa-chat-templates" title="Send a template" description="Only templates approved by Meta are listed.">
    <div class="wa-choices" data-wa-template-list role="group" aria-label="Approved templates"></div>
    <div class="wa-stack" data-wa-template-fill hidden>
        <div class="wa-stack" data-wa-template-values></div>
        <div data-wa-template-media hidden><x-wa.dropzone id="wa-chat-header" field="file" label="Choose the header file or drop it here" hint="JPG or PNG, up to 5 MB" accept="image/jpeg,image/png" /></div>
        <x-wa.phone-preview label="Template preview" />
        <div class="wa-wizard-foot"><x-wa.button data-wa-template-back>Back</x-wa.button><x-wa.button variant="primary" icon="send" data-wa-template-send>Send template</x-wa.button></div>
    </div>
</x-wa.dialog>
@unless($limited)
<x-wa.dialog id="wa-add-lead" title="Add as lead" description="Check the details from the chat.">
    <x-wa.field id="wa-lead-name" name="name" label="Name" rule="required" maxlength="116" />
    <x-wa.field id="wa-lead-phone" name="phone" label="Phone" optional rule="phone?" type="tel" hint="Leave blank if the contact shared a username only." />
    <x-wa.field id="wa-lead-need" name="requirement" label="Requirement" optional maxlength="2000" placeholder="3 BHK, full interior" />
    <x-wa.field id="wa-lead-owner" name="assignee" label="Assign to" as="select"><option value="">Unassigned</option>@foreach($staff as $person)<option value="{{ $person['public_id'] }}">{{ $person['name'] }}</option>@endforeach</x-wa.field>
    <p class="wa-hint">Source is set to WhatsApp.</p>
    <x-slot:footer><x-wa.button data-dialog-close>Cancel</x-wa.button><x-wa.button variant="primary" data-wa-save-lead>Add lead</x-wa.button></x-slot>
</x-wa.dialog>
@endunless
<x-wa.dialog id="wa-photo" title="Photo" class="wa-photo"><img alt="" data-wa-photo></x-wa.dialog>
