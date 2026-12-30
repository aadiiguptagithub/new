{{-- The dialogs behind "Add API number" and "Link by QR code". A saved number uses them again for its next step. --}}
<x-wa.dialog id="wa-connect" title="Business API number" description="Official WhatsApp from Meta, with templates and campaigns." class="wa-dialog-md" data-wa-connect>
    <div data-wa-view="loading" hidden><p class="sr-only" role="status">Loading this number</p><x-wa.skeleton shape="form" :rows="3" /></div>
    <div class="wa-stack" data-wa-view="official" data-wa-wizard>
        <x-wa.stepper label="Connection steps" :steps="['Details', 'Webhook', 'Test']" />
        <section data-wa-step-panel data-busy="Checking with Meta…" class="wa-stack"><h3 class="sr-only">Details from Meta</h3>
            <details class="wa-help"><summary>What you need from Meta<x-icon name="chevron" /></summary>
                <ul class="wa-checks"><li><x-icon name="check" />A Meta business account you can manage</li><li><x-icon name="check" />A Meta app with WhatsApp added</li><li><x-icon name="check" />A phone number that is not active in the WhatsApp app</li><li><x-icon name="check" />A permanent access token from a system user</li></ul>
            </details>
            <div class="wa-grid-2">
                <x-wa.field id="wa-c-name" name="name" label="Connection name" rule="required" maxlength="60" placeholder="Studio main" />
                <x-wa.field id="wa-c-leads" name="lead_mode" label="New chats" as="select" class="wa-select">@foreach($leadModes as $value => $label)<option value="{{ $value }}" @selected($value === 'default')>{{ $label }}</option>@endforeach</x-wa.field>
                <x-wa.field id="wa-c-app" name="app_id" label="App ID" rule="digits" inputmode="numeric" hint="App settings, Basic" />
                <x-wa.secret-field id="wa-c-secret" data-wa-name="app_secret" label="App secret" rule="required" hint="Same page as the App ID" />
                <x-wa.field id="wa-c-waba" name="waba_id" label="Business Account ID" rule="digits" inputmode="numeric" hint="WhatsApp, API setup" />
                <x-wa.field id="wa-c-phone" name="phone_number_id" label="Phone number ID" rule="digits" inputmode="numeric" hint="WhatsApp, API setup" />
                <x-wa.secret-field id="wa-c-token" data-wa-name="access_token" label="Permanent access token" rule="nospace" hint="Business settings, System users" />
                <x-wa.secret-field id="wa-c-pin" data-wa-name="pin" label="Two-step PIN, if asked" rule="pin?" inputmode="numeric" hint="Only for a number new to Meta" />
            </div>
            <p class="wa-hint wa-hint-icon"><x-icon name="shield" />Meta checks these details first. Secrets are stored encrypted and never shown again.</p>
        </section>
        <section data-wa-step-panel class="wa-stack" hidden><h3>Add the webhook in Meta</h3>
            <p class="wa-hint">Meta sends new messages to this address. In your Meta app, open WhatsApp, then Configuration.</p>
            <div class="wa-warning" data-wa-not-public hidden><x-icon name="warning" /><p>Meta only calls public https addresses. This one starts working after the CRM runs on a public https domain.</p></div>
            <x-wa.copy-field id="wa-c-url" label="Callback URL" value="" />
            <x-wa.copy-field id="wa-c-verify" label="Verify token" value="" />
            <div><strong class="wa-label">Subscribe to these fields</strong>
                <dl class="wa-fields">@foreach(['messages' => 'New messages and delivery reports', 'message_template_status_update' => 'Approved and rejected templates', 'phone_number_quality_update' => 'Changes of quality and limits'] as $field => $why)<div><dt><code>{{ $field }}</code></dt><dd>{{ $why }}</dd></div>@endforeach</dl>
            </div>
        </section>
        <section data-wa-step-panel class="wa-stack" hidden><h3>Test the connection</h3>
            <ul class="wa-tests" data-wa-tests>@foreach(['Token accepted by Meta', 'Phone number found', 'Webhook verified', 'Test message received'] as $check)<li data-state="idle"><span aria-hidden="true"></span>{{ $check }}<em data-wa-test-note></em></li>@endforeach</ul>
            <p role="status" class="wa-hint" data-wa-test-result></p>
            <x-wa.button class="wa-start" size="sm" icon="refresh" data-wa-test>Run test</x-wa.button>
        </section>
        <div class="wa-wizard-foot"><x-wa.button data-wa-back data-first="Cancel">Back</x-wa.button><x-wa.button variant="primary" data-wa-next data-last="Finish">Continue</x-wa.button></div>
    </div>
</x-wa.dialog>

<x-wa.dialog id="wa-link" title="Link by QR code" description="For a number you use in the WhatsApp or WhatsApp Business app." class="wa-dialog-md" data-wa-link-dialog>
    <div class="wa-stack" data-wa-view="qr-name">
        <div class="wa-grid-2">
            <x-wa.field id="wa-q-name" name="name" label="Connection name" rule="required" maxlength="60" placeholder="Sales phone" />
            <x-wa.field id="wa-q-leads" name="lead_mode" label="New chats" as="select" class="wa-select">@foreach($leadModes as $value => $label)<option value="{{ $value }}" @selected($value === 'default')>{{ $label }}</option>@endforeach</x-wa.field>
        </div>
        <ul class="wa-checks"><li><x-icon name="check" />New one-to-one messages arrive in Chats</li><li><x-icon name="check" />Reply from here or from the phone, at any time</li><li><x-icon name="check" />Groups, status updates and old chats stay on the phone</li></ul>
        <div class="wa-warning"><x-icon name="warning" /><div><strong>This way is not official</strong><p>WhatsApp can restrict or ban a number that is linked to other software. Templates and campaigns are not available for it. Use the Business API for a number you cannot lose.</p></div></div>
        <p role="alert" class="wa-qr-note" data-tone="danger" data-wa-link-problem hidden></p>
        <div class="wa-wizard-foot"><x-wa.button data-dialog-close>Cancel</x-wa.button><x-wa.button variant="primary" icon="qr" data-wa-link-start>Show QR code</x-wa.button></div>
    </div>
    <div class="wa-stack" data-wa-view="qr" hidden>
        <div class="wa-qr-layout">
            <div class="wa-qr" data-wa-qr data-state="starting"><img alt="QR code to link WhatsApp" data-wa-qr-image hidden><span data-wa-qr-mark aria-hidden="true"><x-icon name="qr" /><x-icon name="check" /><x-icon name="warning" /></span></div>
            <div class="wa-stack"><h3 tabindex="-1">Scan with the phone</h3>
                <ol class="wa-qr-steps"><li>Open WhatsApp on the phone.</li><li>Open <strong>Linked devices</strong>, in the menu on Android or in Settings on iPhone.</li><li>Choose <strong>Link a device</strong> and point the camera at this code.</li></ol>
            </div>
        </div>
        <p role="status" class="wa-qr-note" data-wa-qr-note></p>
        <p class="wa-hint">Keep the phone switched on. WhatsApp removes the link when the phone is offline for about 14 days. One phone can have four linked devices.</p>
        <div class="wa-wizard-foot"><x-wa.button data-dialog-close>Close</x-wa.button><x-wa.button variant="primary" icon="refresh" data-wa-link-again hidden>Show a new code</x-wa.button></div>
    </div>
</x-wa.dialog>

@foreach(array_filter($blocked) as $kind => [$title, $text, $plansHelp])
    <x-wa.dialog :id="'wa-blocked-'.$kind" :title="$title" class="wa-dialog-sm">
        <p>{{ $text }}</p>
        <x-slot:footer><x-wa.button data-dialog-close>Close</x-wa.button>@if($plansHelp)<x-wa.button variant="primary" :href="route('workspace.account.billing')">See plans</x-wa.button>@endif</x-slot>
    </x-wa.dialog>
@endforeach
