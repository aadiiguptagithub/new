@php
    $v = $settings['values'];
    $c = $settings['configured'];
    $mode = (string) ($v['gateway_mode'] ?? 'disabled');
    $modeLabel = match ($mode) {
        'live' => 'Razorpay Live',
        'test' => 'Razorpay Test',
        default => 'Disabled',
    };
    $hasKey = ! empty($v['key_id']) && in_array('gateway_secret', $c, true);
    $hasWebhook = in_array('webhook_secret', $c, true);
    $webhookUrl = route('platform.api.billing.webhook');
    $liveSwitch = (bool) config('billing.razorpay_live_checkout', false);
    $liveReady = $mode === 'live' && $hasKey && $hasWebhook && $liveSwitch && app()->environment('production');
    $razorpayOn = (bool) ($v['razorpay_enabled'] ?? ($mode !== 'disabled'));
    $bankOn = (bool) ($v['manual_payment_enabled'] ?? true);
    $bankReady = ! empty($v['bank_account_number']) && ! empty($v['bank_ifsc']);
    $modeDesc = match (true) {
        ! $razorpayOn && $hasKey => 'Switched off · your keys are kept',
        $mode === 'disabled' => 'Online checkout paused',
        $mode === 'live' && $liveReady => 'Accepting live subscription payments',
        $mode === 'live' && (! $hasKey || ! $hasWebhook) => 'Add Live API & webhook keys to activate',
        $mode === 'live' => 'Live credentials saved · Server locked to Test',
        ! $hasKey => 'Add Sandbox Key ID & secret to test',
        default => 'Sandbox keys active for testing',
    };
@endphp

<x-kpi-cards aria-label="Payment gateway summary" :items="[
    ['label' => 'Bank transfer', 'value' => ! $bankOn ? 'Off' : ($bankReady ? 'On' : 'Add bank details'), 'note' => ! $bankOn ? 'Customers do not see your account' : ($bankReady ? $v['bank_name'].' · account ending '.substr((string) $v['bank_account_number'], -4) : 'Customers can pay only after you save the account'), 'icon' => 'building', 'tone' => $bankOn && $bankReady ? 'success' : null],
    ['label' => 'Razorpay', 'value' => $razorpayOn ? $modeLabel : 'Off', 'note' => $modeDesc, 'icon' => 'card'],
    ['label' => 'Razorpay keys', 'value' => $hasKey ? 'Configured' : 'Incomplete', 'note' => ! empty($v['key_id']) ? \Illuminate\Support\Str::limit((string) $v['key_id'], 22) : 'Needed only for Razorpay', 'icon' => 'shield'],
    ['label' => 'Webhook secret', 'value' => $hasWebhook ? 'Saved' : 'Missing', 'note' => $hasWebhook ? 'Razorpay confirms payments by itself' : 'Needed only for Razorpay', 'icon' => 'link'],
]" />

<div class="ps-two-col platform-defaults gateway-settings">
    <x-card title="Payment settings" description="Your bank account for transfers, and Razorpay for online checkout.">
        <form class="stack" method="post" action="{{ route('platform.settings.update', 'gateway') }}" data-submit-once>
            @method('PATCH')
            <x-plan-mutation-fields form="platform-settings" :revision="$settings['revision']" />
            @include('platform.settings.fields', ['values' => $settings['values'], 'configured' => $settings['configured']])
            <x-admin-password-confirm id="gateway-admin-password" />
            <div class="platform-save-actions">
                <x-button primary><x-icon name="check" />Save payment settings</x-button>
            </div>
        </form>
    </x-card>

    <div class="stack">
        <x-card title="Webhook endpoint & setup" description="Register this URL in your Razorpay Dashboard under Account & Settings → Webhooks.">
            <div class="stack">
                <div class="ps-copy-box">
                    <code>{{ $webhookUrl }}</code>
                    <x-button type="button" :data-copy-text="$webhookUrl">Copy URL</x-button>
                </div>

                <div class="ps-preview-list">
                    <div class="ps-preview-row">
                        <span>Active events</span>
                        <strong>payment.captured, order.paid</strong>
                    </div>
                    <div class="ps-preview-row">
                        <span>Test mode prefix</span>
                        <strong>rzp_test_…</strong>
                    </div>
                    <div class="ps-preview-row">
                        <span>Live mode prefix</span>
                        <strong>rzp_live_… + acc_…</strong>
                    </div>
                    <div class="ps-preview-row">
                        <span>Server live checkout</span>
                        <strong>{{ $liveSwitch ? 'Allowed' : 'Locked to Test' }}</strong>
                    </div>
                </div>

                <div class="ps-status-banner">
                    <x-icon name="shield" />
                    <span>Secrets are AES-256 encrypted at rest and never rendered back into HTML, logs, or audit exports.</span>
                </div>
            </div>
        </x-card>

        <x-card title="Check Razorpay connection" description="Run a live authenticated API handshake using your saved Key ID and API secret.">
            <form class="stack" method="post" action="{{ route('platform.settings.gateway-check') }}" data-submit-once>
                <x-plan-mutation-fields form="gateway-check" />
                <x-admin-password-confirm id="gateway-check-admin-password" compact />
                <div class="platform-save-actions">
                    <x-button><x-icon name="shield" />Check saved configuration</x-button>
                </div>
            </form>
        </x-card>
    </div>
</div>
