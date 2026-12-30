@php
    $v = $settings['values'];
    $smtpStatusLabel = $smtpVerified
        ? (($v['smtp_enabled'] ?? false) ? 'Active' : 'Verified')
        : ($smtpConfigured ? 'Awaiting check' : 'Not configured');
    $hostDisplay = ! empty($v['smtp_host'])
        ? $v['smtp_host'].':'.($v['smtp_port'] ?? '')
        : 'Default server mailer';
    $lastCheck = $checks->first();
    $queueDisplay = ($v['smtp_queue'] ?? true) ? 'Queued (MySQL)' : 'Immediate';
@endphp

<x-kpi-cards aria-label="SMTP service summary" :items="[
    ['label' => 'Service status', 'value' => $smtpStatusLabel, 'note' => ($v['smtp_enabled'] ?? false) ? 'Shared outbound delivery active' : 'Verify connection before enabling', 'icon' => 'mail'],
    ['label' => 'Configured endpoint', 'value' => \Illuminate\Support\Str::limit($hostDisplay, 24), 'note' => strtoupper((string) ($v['smtp_encryption'] ?? 'TLS')).' · '.($smtpProviders[$v['smtp_provider'] ?? 'custom'] ?? 'Custom SMTP'), 'icon' => 'shield'],
    ['label' => 'Delivery mode', 'value' => $queueDisplay, 'note' => ($v['smtp_per_minute'] ?? 60).' emails/min', 'icon' => 'clock'],
    ['label' => 'Last connection check', 'value' => $lastCheck ? ucfirst($lastCheck->status) : 'Not run', 'note' => $lastCheck ? \App\Support\DisplayTime::format($lastCheck->created_at, 'd M Y, g:i a') : 'Run a check after you save', 'icon' => 'check', 'tone' => $lastCheck?->status === 'failed' ? 'danger' : null],
]" />

<div class="ps-two-col platform-defaults">
    <x-card title="Mail server configuration" description="Choose an approved SMTP host and verified sender address. Save settings with shared delivery off, run a connection check, then enable.">
        <form class="stack" method="post" action="{{ route('platform.settings.update', 'smtp') }}" data-submit-once>
            @method('PATCH')
            <x-plan-mutation-fields form="platform-settings" :revision="$settings['revision']" />
            @include('platform.settings.fields', ['values' => $settings['values'], 'configured' => $settings['configured']])
            <x-admin-password-confirm id="smtp-admin-password" />
            <div class="platform-save-actions">
                <x-button primary><x-icon name="check" />Save SMTP settings</x-button>
            </div>
        </form>
    </x-card>

    <div class="stack">
        <x-card title="Email service controls" description="Verify delivery before turning on platform-wide SMTP.">
            <div class="ps-status-banner">
                <x-icon name="mail" />
                <span><strong>Service status:</strong> {{ $smtpStatusLabel }}</span>
            </div>

            <div class="stack">
                <div class="smtp-setting-row">
                    <div>
                        <strong>Connection check</strong>
                        <p class="muted">Send a verification email to your signed-in platform address.</p>
                    </div>
                </div>
                <form class="stack" method="post" action="{{ route('platform.settings.smtp-test') }}" data-submit-once>
                    <x-plan-mutation-fields form="smtp-test" />
                    <x-admin-password-confirm id="smtp-test-admin-password" label="Admin password to run check" compact />
                    <div>
                        <button type="submit" class="button" @disabled(! $smtpConfigured)><x-icon name="check" />Check setup</button>
                    </div>
                </form>

                <div class="smtp-setting-row">
                    <div>
                        <strong>Email preview</strong>
                        <p class="muted">Review the SMTP verification message before sending.</p>
                    </div>
                    <x-button type="button" data-dialog-open="smtp-preview">Preview</x-button>
                </div>
                <div class="smtp-setting-row">
                    <div>
                        <strong>Templates</strong>
                        <p class="muted">Manage onboarding, renewal and billing messages.</p>
                    </div>
                    <a class="button" href="{{ route('platform.settings.show', 'email-templates') }}" aria-label="Open email templates">Open</a>
                </div>
            </div>

            <section class="stack ps-section-group" id="inbox-check" aria-labelledby="inbox-check-title">
                <div class="smtp-setting-row">
                    <div>
                        <strong id="inbox-check-title">Gmail inbox check</strong>
                        <p class="muted">Gmail blocks emails or puts them into spam when the sender's domain has no SPF, DKIM and DMARC records. This looks them up.</p>
                    </div>
                    <a class="button" href="{{ route('platform.settings.show', ['smtp', 'inbox_check' => 1]) }}#inbox-check">Check now</a>
                </div>
                @if($inboxCheck)
                    @foreach($inboxCheck['rows'] as $row)
                        <div class="ps-preview-row">
                            <span>{{ $row['name'] }}</span>
                            <x-badge :tone="['ok' => 'success', 'missing' => 'danger', 'unknown' => 'warning'][$row['state']]">{{ ['ok' => 'Fine', 'missing' => 'To fix', 'unknown' => 'Not found'][$row['state']] }}</x-badge>
                        </div>
                        <small class="muted">{{ $row['note'] }}</small>
                    @endforeach
                @elseif($inboxChecked)
                    <p class="notice">Save the sender address first, then check again.</p>
                @endif
            </section>

            @if($checks->isNotEmpty())
                <section class="stack ps-section-group" aria-labelledby="smtp-history-title">
                    <div class="ps-section-label" id="smtp-history-title">Recent connection checks</div>
                    @foreach($checks as $check)
                        <div class="ps-preview-row">
                            <x-badge :tone="$check->status === 'sent' ? 'success' : 'neutral'">{{ ucfirst($check->status) }}</x-badge>
                            <time class="muted">{{ \App\Support\DisplayTime::format($check->created_at, 'd M Y, g:i a', true) }}</time>
                        </div>
                        @if($check->status === 'uncertain')
                            <small class="muted">Check your inbox before queuing another test.</small>
                        @endif
                    @endforeach
                </section>
            @endif
        </x-card>
    </div>
</div>

@php($verification = \App\Domain\Platform\Actions\EmailTemplates::library(app(\App\Domain\Platform\Actions\PlatformSettings::class)->read('email-templates'))['smtp-test'])
<x-drawer id="smtp-preview" title="Verification email preview" description="Sample only. No email is sent." icon-close>
    <div class="ps-email-preview-card">
        <strong>{{ $verification['subject'] }}</strong>
        <div class="ps-email-preview-body">{{ $verification['body'] }}</div>
    </div>
</x-drawer>
