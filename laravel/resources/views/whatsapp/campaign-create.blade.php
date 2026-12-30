@php
    $numbers = array_column($channels, 'public_id');
    $chosen = in_array($copy['channel'] ?? null, $numbers, true) ? $copy['channel'] : $numbers[0] ?? null;
    $about = fn (array $channel): string => ($channel['phone'] ?? 'Official number').($channel['is_default'] ? ', default number' : '');
    $setup = ['templates' => $templates, 'copy' => $copy, 'limit' => $limit];
    $ready = $channels !== [] && $templates !== [];
@endphp
<x-wa.page :panel="$panel" :account="$account" :in-plan="$inPlan" :state="$ready ? 'ready' : 'empty'" script="campaign" title="New campaign" help="Set up the campaign in five steps." :back-href="route('workspace.whatsapp.campaigns')" back-label="Campaigns">
    <x-slot:empty>
        @if($channels === [])<x-wa.empty-state icon="phone" title="Connect a number first" text="Campaigns are sent from a connected official number."><x-wa.button variant="primary" :href="route('workspace.whatsapp.connections')">Go to Connections</x-wa.button></x-wa.empty-state>
        @else<x-wa.empty-state icon="template" title="No approved template yet" text="Meta has to approve a template before you can send it to many contacts."><x-wa.button variant="primary" :href="route('workspace.whatsapp.templates')">Go to Templates</x-wa.button></x-wa.empty-state>@endif
    </x-slot>

    <script type="application/json" data-wa-campaign-data>@json($setup)</script>
    <div class="wa-stack" data-wa-wizard data-wa-campaign>
        <x-wa.stepper class="wa-card wa-stepper-card" label="Campaign steps" :steps="['Basics', 'Audience', 'Message', 'Schedule', 'Review']" />

        <x-wa.card data-wa-step-panel title="Basics" description="Name the campaign and choose the number that sends it.">
            <x-wa.field id="wa-m-name" name="name" label="Campaign name" rule="required" maxlength="80" placeholder="January site visits" :value="$copy['name'] ?? ''" />
            <fieldset class="wa-choices"><legend>Send from</legend>
                @foreach($channels as $channel)
                    <label class="wa-choice"><input type="radio" name="channel" value="{{ $channel['public_id'] }}" data-name="{{ $channel['name'] }}" data-waba="{{ $channel['waba_id'] }}" @checked($channel['public_id'] === $chosen)><span><strong>{{ $channel['name'] }}</strong><span>{{ $about($channel) }}</span></span></label>
                @endforeach
            </fieldset>
        </x-wa.card>

        <x-wa.card data-wa-step-panel data-busy="Checking contacts…" title="Audience" description="Choose who gets the message." hidden>
            <div data-wa-tabs data-wa-audience>
                <div class="wa-segments" role="tablist" aria-label="Audience source">@foreach(['file' => 'Excel or CSV', 'crm' => 'Leads and clients', 'paste' => 'Paste numbers'] as $source => $tab)<button type="button" role="tab" data-source="{{ $source }}" id="wa-aud-tab-{{ $loop->index }}" aria-controls="wa-aud-{{ $loop->index }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}" @if(! $loop->first) tabindex="-1" @endif>{{ $tab }}</button>@endforeach</div>
                <div role="tabpanel" id="wa-aud-0" aria-labelledby="wa-aud-tab-0" class="wa-stack">
                    <x-wa.dropzone id="wa-m-file" field="file" label="Choose a contact list or drop it here" hint="Excel or CSV, up to 5 MB and {{ number_format($limit) }} contacts" accept=".xlsx,.csv" />
                    <div class="wa-grid-2" data-wa-mapping hidden><x-wa.field id="wa-m-col-name" name="name_column" label="Name column" as="select"></x-wa.field><x-wa.field id="wa-m-col-phone" name="phone_column" label="Phone column" as="select"></x-wa.field></div>
                </div>
                <div role="tabpanel" id="wa-aud-1" aria-labelledby="wa-aud-tab-1" class="wa-stack" hidden>
                    <div class="wa-search"><x-icon name="search" /><input type="search" id="wa-m-search" aria-label="Search leads and clients" placeholder="Search name or phone" autocomplete="off" maxlength="80"></div>
                    <label class="wa-check"><input type="checkbox" data-wa-pick-all><span>Select everyone shown</span></label>
                    <div class="wa-pick" data-wa-people role="group" aria-label="Leads and clients"></div>
                    <p class="wa-hint" role="status" data-wa-people-note></p>
                </div>
                <div role="tabpanel" id="wa-aud-2" aria-labelledby="wa-aud-tab-2" class="wa-stack" hidden><x-wa.field id="wa-m-paste" name="numbers" label="Phone numbers" as="textarea" rows="6" placeholder="+91 98765 43210" hint="One number on each line. +91 is added to 10-digit numbers." /></div>
            </div>
            <ul class="wa-counts" data-wa-counts hidden><li><strong data-wa-count="ready">0</strong>ready</li><li><strong data-wa-count="duplicates">0</strong>duplicates left out</li><li data-tone="danger"><strong data-wa-count="invalid">0</strong>not a phone number</li></ul>
            <p class="wa-total" role="status"><strong data-wa-audience-count>0</strong> contacts selected</p>
            <p class="wa-error" data-wa-audience-error role="alert"></p>
            <label class="wa-check"><input type="checkbox" id="wa-m-consent" name="consent" data-wa-rule="checked"><span>These contacts agreed to get WhatsApp messages from us.</span></label>
        </x-wa.card>

        <x-wa.card data-wa-step-panel title="Message" description="Only approved templates can be sent." hidden>
            <div class="wa-split">
                <div class="wa-stack">
                    <fieldset class="wa-choices"><legend>Template</legend>@foreach($templates as $template)<label class="wa-choice"><input type="radio" name="template" value="{{ $template['public_id'] }}" data-waba="{{ $template['waba_id'] }}" @checked($template['public_id'] === ($copy['template'] ?? null))><span><strong>{{ $template['name'] }}</strong><span>{{ ucfirst($template['category']) }}, {{ $template['language_label'] }}</span></span></label>@endforeach</fieldset>
                    <p class="wa-note" data-wa-no-templates hidden><x-icon name="help" />The account of this number has no approved template. Go back and choose another number, or create a template first.</p>
                    <div class="wa-stack" data-wa-variables></div>
                    <div data-wa-header-media hidden><x-wa.dropzone id="wa-m-header" field="header_file" label="Choose the header file or drop it here" hint="JPG or PNG, up to 5 MB" accept="image/jpeg,image/png" /></div>
                </div>
                <x-wa.phone-preview label="Campaign message preview" />
            </div>
        </x-wa.card>

        <x-wa.card data-wa-step-panel title="Schedule" description="All times are in India time (IST)." hidden>
            <fieldset class="wa-choices wa-grid-2"><legend>When to send</legend>
                <label class="wa-choice"><input type="radio" name="when" value="now" checked><span><strong>Send now</strong><span>Starts as soon as you confirm.</span></span></label>
                <label class="wa-choice"><input type="radio" name="when" value="later"><span><strong>Schedule for later</strong><span>Pick a date and time in the next 90 days.</span></span></label>
            </fieldset>
            <div data-wa-later hidden><x-wa.field id="wa-m-time" name="scheduled_at" label="Date and time" type="datetime-local" rule="future" /></div>
        </x-wa.card>

        <x-wa.card data-wa-step-panel title="Review" description="Check everything before you send." hidden>
            <dl class="wa-rows" data-wa-review></dl>
            <p class="wa-note"><x-icon name="help" />Meta charges your WhatsApp account for template messages. Check the current rates in WhatsApp Manager.</p>
            <div class="wa-test-box" data-wa-test-box><x-wa.field id="wa-m-test" name="phone" label="Send a test first" optional type="tel" rule="phone" placeholder="+91 98765 43210" hint="Sends this message to one phone. It counts as a real message." /><x-wa.button icon="send" data-wa-send-test>Send test</x-wa.button></div>
        </x-wa.card>

        <div class="wa-actionbar"><x-wa.button data-wa-back>Back</x-wa.button><x-wa.button variant="primary" data-wa-next data-last="Review and send">Continue</x-wa.button></div>
    </div>
    <x-wa.dialog id="wa-m-confirm" title="Send this campaign?">
        <p data-wa-confirm-text></p>
        <x-slot:footer><x-wa.button data-dialog-close>Go back</x-wa.button><x-wa.button variant="primary" data-wa-send-campaign>Send campaign</x-wa.button></x-slot>
    </x-wa.dialog>
</x-wa.page>
