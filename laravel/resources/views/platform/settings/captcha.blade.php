@php
    $v = $settings['values'];
    $provider = (string) ($v['captcha_provider'] ?? 'disabled');
    $providerLabels = [
        'disabled' => 'Disabled',
        'google-v2' => 'Google reCAPTCHA v2',
        'google-v3' => 'Google reCAPTCHA v3',
        'turnstile' => 'Cloudflare Turnstile',
    ];
    $passwordRequired = app(\App\Domain\Platform\Actions\PlatformSettings::class)->requiresPlatformPassword();
    $platformOtpOn = (bool) ($v['require_platform_email_otp'] ?? false);
    $workspaceOtpOn = (bool) ($v['require_workspace_email_otp'] ?? false);
    $registerOtpOn = (bool) ($v['require_registration_email_otp'] ?? false);
    $protectCount = ((bool) ($v['protect_platform_login'] ?? false) ? 1 : 0) + ((bool) ($v['protect_workspace_login'] ?? false) ? 1 : 0);
@endphp

<x-kpi-cards aria-label="Security & CAPTCHA summary" :items="[
    ['label' => 'Bot protection', 'value' => $providerLabels[$provider] ?? ucfirst($provider), 'note' => $provider === 'disabled' ? 'Login forms without CAPTCHA challenge' : $protectCount.' of 2 login portals protected', 'icon' => 'shield'],
    ['label' => 'Sign-in email OTP', 'value' => ($platformOtpOn || $workspaceOtpOn) ? 'Active' : 'Off', 'note' => 'Admin: '.($platformOtpOn ? 'ON' : 'OFF').' · User: '.($workspaceOtpOn ? 'ON' : 'OFF'), 'icon' => 'mail'],
    ['label' => 'Signup email OTP', 'value' => $registerOtpOn ? 'Active' : 'Off', 'note' => $registerOtpOn ? 'New studios confirm their email' : 'New studios sign up without a code', 'icon' => 'add'],
    ['label' => 'Settings confirmation', 'value' => $passwordRequired ? 'Password' : 'Off', 'note' => 'Super Admin update verification', 'icon' => 'user'],
]" />

<div class="ps-two-col platform-defaults">
    <form class="stack" method="post" action="{{ route('platform.settings.update', 'captcha') }}" data-submit-once>
        @method('PATCH')
        <x-plan-mutation-fields form="platform-settings" :revision="$settings['revision']" />

        <x-card title="CAPTCHA configuration" description="Choose a provider and enter the keys for your sign-in pages.">
            @include('platform.settings.fields', ['values' => $v, 'configured' => $settings['configured']])
        </x-card>

        <x-card title="Sign-in & security" description="Choose which sign-ins use CAPTCHA and whether SaaS Admin updates require password confirmation.">
            @foreach(['protect_platform_login' => 'Super Admin sign-in', 'protect_workspace_login' => 'Customer sign-in'] as $setting => $label)
                <div class="smtp-setting-row">
                    <input type="hidden" name="{{ $setting }}" value="0">
                    <label for="{{ $setting }}"><strong>Protect {{ $label }}</strong></label>
                    <span class="smtp-switch"><input id="{{ $setting }}" type="checkbox" role="switch" name="{{ $setting }}" value="1" @checked(old($setting, $v[$setting] ?? false))><span aria-hidden="true"></span></span>
                </div>
            @endforeach
            <div class="smtp-setting-row">
                <input type="hidden" name="require_platform_email_otp" value="0">
                <label for="require_platform_email_otp"><strong>Admin Login Email OTP (SMTP)</strong><span class="muted">When ON, Super Admin / staff sign-in requires a 6-digit OTP sent via SMTP. When OFF, sign-in goes directly in.</span></label>
                <span class="smtp-switch"><input id="require_platform_email_otp" type="checkbox" role="switch" name="require_platform_email_otp" value="1" @checked(old('require_platform_email_otp', $platformOtpOn))><span aria-hidden="true"></span></span>
            </div>
            @error('require_platform_email_otp')<p class="field-error" role="alert" id="require_platform_email_otp-error">{{ $message }}</p>@enderror
            <div class="smtp-setting-row">
                <input type="hidden" name="require_workspace_email_otp" value="0">
                <label for="require_workspace_email_otp"><strong>User Login Email OTP (SMTP)</strong><span class="muted">When ON, workspace customer sign-in requires a 6-digit OTP sent via SMTP. When OFF, sign-in goes directly in.</span></label>
                <span class="smtp-switch"><input id="require_workspace_email_otp" type="checkbox" role="switch" name="require_workspace_email_otp" value="1" @checked(old('require_workspace_email_otp', $workspaceOtpOn))><span aria-hidden="true"></span></span>
            </div>
            @error('require_workspace_email_otp')<p class="field-error" role="alert" id="require_workspace_email_otp-error">{{ $message }}</p>@enderror
            <div class="smtp-setting-row">
                <input type="hidden" name="require_registration_email_otp" value="0">
                <label for="require_registration_email_otp"><strong>Registration Email OTP verification (SMTP)</strong><span class="muted">When ON, new users must verify their email with a 6-digit OTP before their workspace is created.</span></label>
                <span class="smtp-switch"><input id="require_registration_email_otp" type="checkbox" role="switch" name="require_registration_email_otp" value="1" @checked(old('require_registration_email_otp', $registerOtpOn))><span aria-hidden="true"></span></span>
            </div>
            @error('require_registration_email_otp')<p class="field-error" role="alert" id="require_registration_email_otp-error">{{ $message }}</p>@enderror
            <div class="smtp-setting-row">
                <input type="hidden" name="require_platform_password" value="0">
                <label for="require_platform_password"><strong>Require password for SaaS Admin updates</strong><span class="muted">When off, staff can save permitted changes without entering their password again. Account security and sign-in checks stay active.</span></label>
                <span class="smtp-switch"><input id="require_platform_password" type="checkbox" role="switch" name="require_platform_password" value="1" @checked(old('require_platform_password', $v['require_platform_password'] ?? true))><span aria-hidden="true"></span></span>
            </div>
            <p class="muted">Use site keys authorized for the selected sign-in hosts.</p>
            <x-admin-password-confirm id="captcha-admin-password" />
            <div class="platform-save-actions">
                <x-button primary><x-icon name="check" />Save security settings</x-button>
            </div>
        </x-card>
    </form>

    <div class="stack">
        <x-card class="ps-policies" title="Authentication policies" description="Live enforcement rules currently active across both panels.">
            <div class="smtp-setting-row">
                <div>
                    <strong>Admin Login Email OTP</strong>
                    <p class="muted">{{ $platformOtpOn ? '6-digit SMTP OTP required on every Admin sign-in (10 min expiry, max 5 tries).' : 'Disabled — direct sign-in after password.' }}</p>
                </div>
                <x-badge :tone="$platformOtpOn ? 'success' : 'neutral'">{{ $platformOtpOn ? 'Enabled' : 'Off' }}</x-badge>
            </div>
            <div class="smtp-setting-row">
                <div>
                    <strong>User Login Email OTP</strong>
                    <p class="muted">{{ $workspaceOtpOn ? '6-digit SMTP OTP required on every workspace sign-in.' : 'Disabled — direct sign-in after password.' }}</p>
                </div>
                <x-badge :tone="$workspaceOtpOn ? 'success' : 'neutral'">{{ $workspaceOtpOn ? 'Enabled' : 'Off' }}</x-badge>
            </div>
            <div class="smtp-setting-row">
                <div>
                    <strong>Registration Email OTP</strong>
                    <p class="muted">{{ $registerOtpOn ? 'New studio signups must verify email via 6-digit SMTP OTP.' : 'Disabled — workspace created immediately.' }}</p>
                </div>
                <x-badge :tone="$registerOtpOn ? 'success' : 'neutral'">{{ $registerOtpOn ? 'Enabled' : 'Off' }}</x-badge>
            </div>
            <div class="smtp-setting-row">
                <div>
                    <strong>Settings confirmation</strong>
                    <p class="muted">{{ $passwordRequired ? 'SaaS Admin updates require a password confirmed within the last five minutes.' : 'SaaS Admin updates do not prompt for a password.' }}</p>
                </div>
                <x-badge :tone="$passwordRequired ? 'success' : 'neutral'">{{ $passwordRequired ? 'Password only' : 'Off' }}</x-badge>
            </div>
            <div class="smtp-setting-row">
                <div>
                    <strong>Audit sensitive events</strong>
                    <p class="muted">Platform settings and privileged updates are logged immutably.</p>
                </div>
                <x-badge tone="success">Enabled</x-badge>
            </div>
        </x-card>
    </div>
</div>
