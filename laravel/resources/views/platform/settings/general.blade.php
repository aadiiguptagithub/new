@php
    $tz = (string) ($settings['values']['display_timezone'] ?? 'Asia/Kolkata');
    try {
        $liveNow = \Carbon\CarbonImmutable::now($tz)->format('D, d M Y · g:i A T');
    } catch (\Throwable) {
        $liveNow = \Carbon\CarbonImmutable::now('UTC')->format('D, d M Y · g:i A \U\T\C');
    }
    $supportEmail = (string) ($settings['values']['support_email'] ?? '');
    $supportPhone = (string) ($settings['values']['support_phone'] ?? '');
    $currency = 'INR';
    $trialDays = (int) ($settings['values']['default_trial_days'] ?? 14);
    $graceDays = (int) ($settings['values']['default_grace_days'] ?? 7);
    $statusNotice = trim((string) ($settings['values']['status_notice'] ?? ''));
@endphp

<x-kpi-cards aria-label="General platform defaults" :items="[
    ['label' => 'Support contact', 'value' => $supportEmail !== '' ? \Illuminate\Support\Str::limit($supportEmail, 24) : 'Not set', 'note' => $supportPhone !== '' ? $supportPhone : 'Shown in Help Center & footer', 'icon' => 'mail'],
    ['label' => 'Timezone', 'value' => str_replace('_', ' ', $tz), 'note' => $liveNow, 'icon' => 'clock'],
    ['label' => 'Currency', 'value' => $currency, 'note' => 'Plans, invoices and payments', 'icon' => 'card'],
    ['label' => 'Trial & grace policy', 'value' => $trialDays.'d trial · '.$graceDays.'d grace', 'note' => 'Default onboarding window for studios', 'icon' => 'calendar'],
]" />

<div class="ps-two-col platform-defaults">
    <x-card title="Platform defaults & support" description="Configure support contact details, display timezone, currency, and default trial/grace periods applied across new workspaces.">
        <form class="stack" method="post" action="{{ route('platform.settings.update', 'general') }}" data-submit-once>
            @method('PATCH')
            <x-plan-mutation-fields form="platform-settings" :revision="$settings['revision']" />

            <div class="ps-section-group">
                <div class="ps-section-label">Support &amp; regional settings</div>
                <div class="form-grid smtp-fields">
                    <x-input name="support_email" label="Support email *" type="email" :value="$supportEmail" required placeholder="e.g. support@example.com" autocomplete="off" />
                    <x-input name="support_phone" label="Support phone" type="tel" :value="$supportPhone" maxlength="24" placeholder="+91 98765 43210" />
                    <div class="field">
                        <label for="display_timezone">Display timezone (IANA) *</label>
                        <input id="display_timezone" name="display_timezone" list="iana-timezones" value="{{ old('display_timezone', $tz) }}" required>
                        <datalist id="iana-timezones">
                            @foreach(['Asia/Kolkata', 'UTC', 'Asia/Dubai', 'Europe/London', 'America/New_York', 'Asia/Singapore', 'Australia/Sydney'] as $tzOpt)
                                <option value="{{ $tzOpt }}">
                            @endforeach
                        </datalist>
                        @error('display_timezone')<span class="field-error">{{ $message }}</span>@enderror
                    </div>
                    <label class="field">Billing currency
                        <input type="text" value="INR (₹)" readonly>
                        <small class="muted">Plans, invoices and payments are always in INR.</small>
                    </label>
                </div>
            </div>

            <div class="ps-section-group">
                <div class="ps-section-label">New studio trial &amp; status banner</div>
                <div class="form-grid smtp-fields">
                    <x-input name="default_trial_days" label="Default trial length (days)" type="number" :value="$trialDays" min="1" max="60" />
                    <x-input name="default_grace_days" label="Default grace period (days)" type="number" :value="$graceDays" min="1" max="30" />
                </div>
                <small class="muted">Every paid plan gets these grace days after its period ends. A change applies from each studio's next payment or renewal.</small>
                <x-input name="status_notice" label="Platform status note (optional)" :value="$statusNotice" maxlength="180" placeholder="e.g. All systems operational · Scheduled maintenance Sunday 2 AM IST" />
            </div>

            <x-admin-password-confirm id="general-admin-password" />

            <div class="platform-save-actions">
                <x-button primary><x-icon name="check" />Save general settings</x-button>
            </div>
        </form>
    </x-card>

    <div class="stack">
        <x-card title="Live defaults preview" description="How your saved defaults appear to customer studios and finance reports.">
            <div class="ps-preview-list">
                <div class="ps-preview-row">
                    <span>Current platform time</span>
                    <strong>{{ $liveNow }}</strong>
                </div>
                <div class="ps-preview-row">
                    <span>Knowledge Base contact</span>
                    <strong>{{ $supportEmail !== '' ? $supportEmail : 'Not configured' }}</strong>
                </div>
                <div class="ps-preview-row">
                    <span>Support helpline</span>
                    <strong>{{ $supportPhone !== '' ? $supportPhone : 'Not set' }}</strong>
                </div>
                <div class="ps-preview-row">
                    <span>New company trial default</span>
                    <strong>{{ $trialDays }} days (+{{ $graceDays }} days grace)</strong>
                </div>
            </div>
            @if($statusNotice !== '')
                <div class="ps-status-banner">
                    <x-icon name="megaphone" />
                    <span>{{ $statusNotice }}</span>
                </div>
            @else
                <p class="muted">No platform status notice is active. Add one on the left to show a live notice in the customer Knowledge Base.</p>
            @endif
        </x-card>
    </div>
</div>
