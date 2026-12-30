@switch($section)
    @case('general')
        <div class="form-grid smtp-fields">
            <x-input name="support_email" label="Support email" type="email" :value="$values['support_email'] ?? ''" required />
            <x-input name="support_phone" label="Support phone" type="tel" :value="$values['support_phone'] ?? ''" maxlength="24" placeholder="+91 98765 43210" />
            <div class="field">
                <label for="display_timezone">Display timezone (IANA)</label>
                <input id="display_timezone" name="display_timezone" list="iana-timezones" value="{{ old('display_timezone', $values['display_timezone'] ?? 'UTC') }}" required>
                <datalist id="iana-timezones">
                    @foreach(['UTC', 'Asia/Kolkata', 'Asia/Calcutta', 'Asia/Dubai', 'Europe/London', 'America/New_York', 'Asia/Singapore', 'Australia/Sydney'] as $tz)
                        <option value="{{ $tz }}">
                    @endforeach
                </datalist>
                @error('display_timezone')<span class="field-error">{{ $message }}</span>@enderror
            </div>
            <label class="field">Billing currency
                <input type="text" value="INR (₹)" readonly>
                <small class="muted">Plans, invoices and payments are always in INR.</small>
            </label>
            <x-input name="default_trial_days" label="Default trial length (days)" type="number" :value="$values['default_trial_days'] ?? 14" min="1" max="60" />
            <x-input name="default_grace_days" label="Default grace period (days)" type="number" :value="$values['default_grace_days'] ?? 7" min="1" max="30" />
        </div>
        <x-input name="status_notice" label="Platform status note (optional)" :value="$values['status_notice'] ?? ''" maxlength="180" placeholder="All systems operational" />
        @break
    @case('branding')
        <div class="form-grid smtp-fields">
            <x-input name="brand_name" label="Platform name" :value="$values['brand_name'] ?? 'Atelier BOQ'" required maxlength="28" />
            <x-input name="title_suffix" label="Browser title suffix" :value="$values['title_suffix'] ?? ''" maxlength="48" placeholder="Atelier BOQ" />
            <x-input name="brand_mark" label="Monogram fallback (1-3 chars)" :value="$values['brand_mark'] ?? ''" maxlength="3" placeholder="a" />
            <label class="field">SaaS Admin accent color
                <select name="brand_theme">
                    @foreach(($brandThemes ?? App\Domain\Tenancy\ClientTheme::labels()) as $themeKey => $themeLabel)
                        <option value="{{ $themeKey }}" @selected(old('brand_theme', \App\Domain\Tenancy\ClientTheme::fromStored((string) ($values['brand_theme'] ?? ''))->value) === $themeKey)>{{ $themeLabel }}</option>
                    @endforeach
                </select>
            </label>
            <x-input name="tagline" label="Tagline" :value="$values['tagline'] ?? ''" maxlength="180" />
        </div>
        <div class="form-grid smtp-fields">
            <div class="field">
                <label for="logo_file">Platform logo (PNG/JPG/WEBP, max 512KB)</label>
                <input id="logo_file" name="logo_file" type="file" accept="image/png,image/jpeg,image/webp">
                @error('logo_file')<span class="field-error">{{ $message }}</span>@enderror
                @if(! empty($values['logo_path']))
                    <div class="row brand-asset-preview">
                        <img src="{{ route('platform.brand.asset', 'logo') }}?v={{ $values['asset_v'] ?? 1 }}" alt="Current platform logo" class="brand-preview-img">
                        <label><input type="checkbox" name="remove_logo" value="1"> Remove logo</label>
                    </div>
                @endif
            </div>
            <div class="field">
                <label for="favicon_file">Favicon (PNG/ICO, max 256KB)</label>
                <input id="favicon_file" name="favicon_file" type="file" accept="image/png,image/x-icon,.ico">
                @error('favicon_file')<span class="field-error">{{ $message }}</span>@enderror
                @if(! empty($values['favicon_path']))
                    <div class="row brand-asset-preview">
                        <img src="{{ route('platform.brand.asset', 'favicon') }}?v={{ $values['asset_v'] ?? 1 }}" alt="Current favicon" class="brand-preview-favicon">
                        <label><input type="checkbox" name="remove_favicon" value="1"> Remove favicon</label>
                    </div>
                @endif
            </div>
        </div>
        <x-input name="support_url" label="Support URL (HTTPS)" type="url" :value="$values['support_url'] ?? ''" />
        <x-input name="legal_url" label="Terms URL (HTTPS)" type="url" :value="$values['legal_url'] ?? ''" />
        <x-input name="privacy_url" label="Privacy URL (HTTPS)" type="url" :value="$values['privacy_url'] ?? ''" />
        @break
    @case('smtp')
        @php
            $savedHost = $values['smtp_host'] ?? '';
            $savedScheme = $smtpEndpoints[$savedHost][$values['smtp_port'] ?? 0] ?? null;
            $encryption = $values['smtp_encryption'] ?? match (true) {
                $savedScheme === 'smtps' => 'ssl',
                $savedHost === '127.0.0.1' && app()->environment('local', 'testing') => 'none',
                default => 'tls',
            };
        @endphp
        <div class="form-grid smtp-fields">
            <label class="field">Provider
                <select name="smtp_provider" required>
                    @foreach($smtpProviders as $provider => $label)
                        <option value="{{ $provider }}" @selected(old('smtp_provider', $values['smtp_provider'] ?? 'custom') === $provider)>{{ $label }}</option>
                    @endforeach
                </select>
                @error('smtp_provider')<span class="field-error">{{ $message }}</span>@enderror
            </label>
            <label class="field">SMTP host
                <select name="smtp_host" required>
                    <option value="">Select approved host</option>
                    @foreach($smtpEndpoints as $host => $ports)
                        <option value="{{ $host }}" @selected(old('smtp_host', $savedHost) === $host)>{{ $host }} ({{ implode(', ', array_keys($ports)) }})</option>
                    @endforeach
                </select>
                @error('smtp_host')<span class="field-error">{{ $message }}</span>@enderror
            </label>
            <x-input name="smtp_port" label="Port" type="number" :value="$values['smtp_port'] ?? ''" placeholder="587" min="1" max="65535" required />
            <label class="field">Encryption
                <select name="smtp_encryption" required>
                    <option value="tls" @selected(old('smtp_encryption', $encryption) === 'tls')>TLS (STARTTLS)</option>
                    <option value="ssl" @selected(old('smtp_encryption', $encryption) === 'ssl')>SSL (implicit TLS)</option>
                    @if(app()->environment('local', 'testing'))<option value="none" @selected(old('smtp_encryption', $encryption) === 'none')>None (local only)</option>@endif
                </select>
                @error('smtp_encryption')<span class="field-error">{{ $message }}</span>@enderror
            </label>
            <x-input name="smtp_user" label="Username" :value="$values['smtp_user'] ?? ''" maxlength="254" />
            <x-setting-secret name="smtp_password" label="Password / API key" :configured="$configured" />
            <x-input name="smtp_from" label="From email" type="email" :value="$values['smtp_from'] ?? config('mail.from.address')" maxlength="254" required />
            <x-input name="smtp_from_name" label="Sender name" :value="$values['smtp_from_name'] ?? config('mail.from.name')" maxlength="120" required />
            <x-input name="smtp_reply_to" label="Reply-to email" type="email" :value="$values['smtp_reply_to'] ?? ''" maxlength="254" />
            <x-input name="smtp_per_minute" label="Emails per minute" type="number" :value="$values['smtp_per_minute'] ?? 60" min="1" max="600" required />
        </div>
        <div class="smtp-setting-row">
            <input type="hidden" name="smtp_enabled" value="0">
            <div>
                <label for="smtp-enabled"><strong>Use custom SMTP for outbound email</strong></label>
                <p id="smtp-enabled-help" class="muted">Use shared SMTP after verification. When off, delivery uses the server's default mailer.</p>
                @error('smtp_enabled')<p id="smtp-enabled-error" class="field-error">{{ $message }}</p>@enderror
            </div>
            <span class="smtp-switch">
                <input id="smtp-enabled" type="checkbox" role="switch" name="smtp_enabled" value="1" aria-describedby="smtp-enabled-help{{ $errors->has('smtp_enabled') ? ' smtp-enabled-error' : '' }}" @checked(old('smtp_enabled', $values['smtp_enabled'] ?? false))>
                <span aria-hidden="true"></span>
            </span>
        </div>
        <div class="smtp-setting-row">
            <input type="hidden" name="smtp_queue" value="0">
            <div>
                <label for="smtp-queue"><strong>Queue SMTP connection checks</strong></label>
                <p id="smtp-queue-help" class="muted">Run SMTP checks in the background. Account and security emails always use the queue.</p>
            </div>
            <span class="smtp-switch">
                <input id="smtp-queue" type="checkbox" role="switch" name="smtp_queue" value="1" aria-describedby="smtp-queue-help" @checked(old('smtp_queue', $values['smtp_queue'] ?? true))>
                <span aria-hidden="true"></span>
            </span>
        </div>
        @break
    @case('captcha')
        <div class="form-grid smtp-fields ps-captcha-fields">
        <label class="field">CAPTCHA provider<select name="captcha_provider" @error('captcha_provider') aria-invalid="true" aria-describedby="captcha-provider-error" @enderror>
            @foreach(['disabled' => 'Disabled', 'google-v2' => 'Google reCAPTCHA v2', 'google-v3' => 'Google reCAPTCHA v3', 'turnstile' => 'Cloudflare Turnstile'] as $mode => $label)
                <option value="{{ $mode }}" @selected(old('captcha_provider', $values['captcha_provider'] ?? 'disabled') === $mode)>{{ $label }}</option>
            @endforeach
        </select>
            @error('captcha_provider')<span id="captcha-provider-error" class="field-error">{{ $message }}</span>@enderror
        </label>
        <x-input name="site_key" label="Site key" :value="$values['site_key'] ?? ''" />
        <x-setting-secret name="captcha_secret" label="CAPTCHA secret" :configured="$configured" />
        <x-input name="captcha_score" label="Google v3 minimum score" type="number" min="0.1" max="1" step="0.1" :value="$values['captcha_score'] ?? 0.5" />
        </div>
        @break
    @case('gateway')
        @php($razorpayOn = (bool) old('razorpay_enabled', $values['razorpay_enabled'] ?? (($values['gateway_mode'] ?? 'disabled') !== 'disabled')))
        <p class="muted">Choose how companies pay for their plan in Plan &amp; Billing. You can keep bank transfer, Razorpay, or both on.</p>
        <fieldset class="ps-section-group">
            <legend class="ps-group-title">Bank transfer</legend>
            <div class="smtp-setting-row">
                <input type="hidden" name="manual_payment_enabled" value="0">
                <label for="manual_payment_enabled"><strong>Accept bank transfer</strong><span class="muted">Customers see your account, pay from their bank, then send the transaction ID and screenshot in support chat. You verify it within 24 hours.</span></label>
                <span class="smtp-switch"><input id="manual_payment_enabled" type="checkbox" role="switch" name="manual_payment_enabled" value="1" @checked(old('manual_payment_enabled', $values['manual_payment_enabled'] ?? true))><span aria-hidden="true"></span></span>
            </div>
            <div class="form-grid smtp-fields">
                <x-input name="bank_account_holder" label="Account holder name" :value="$values['bank_account_holder'] ?? ''" maxlength="120" placeholder="e.g. Atelier Software Pvt Ltd" />
                <x-input name="bank_name" label="Bank name" :value="$values['bank_name'] ?? ''" maxlength="120" placeholder="e.g. HDFC Bank" />
                <x-input name="bank_account_number" label="Account number" :value="$values['bank_account_number'] ?? ''" inputmode="numeric" maxlength="30" autocomplete="off" />
                <x-input name="bank_ifsc" label="IFSC code" :value="$values['bank_ifsc'] ?? ''" maxlength="15" placeholder="e.g. HDFC0001234" autocomplete="off" />
                <x-input name="bank_branch" label="Branch (optional)" :value="$values['bank_branch'] ?? ''" maxlength="120" />
                <label class="field">Account type (optional)<select name="bank_account_type">
                    @foreach(['' => 'Not shown', 'current' => 'Current account', 'savings' => 'Savings account'] as $type => $label)
                        <option value="{{ $type }}" @selected((string) old('bank_account_type', $values['bank_account_type'] ?? '') === $type)>{{ $label }}</option>
                    @endforeach
                </select></label>
            </div>
            <label class="field">Note for customers (optional)
                <textarea name="manual_payment_instructions" rows="3" maxlength="2000" placeholder="Example: Write your studio name in the transfer remarks.">{{ old('manual_payment_instructions', $values['manual_payment_instructions'] ?? '') }}</textarea>
            </label>
        </fieldset>
        <fieldset class="ps-section-group">
            <legend class="ps-group-title">Razorpay online checkout</legend>
            <div class="smtp-setting-row">
                <input type="hidden" name="razorpay_enabled" value="0">
                <label for="razorpay_enabled"><strong>Accept Razorpay payments</strong><span class="muted">Turn this off to take bank transfer only. Your saved Razorpay keys stay here for later.</span></label>
                <span class="smtp-switch"><input id="razorpay_enabled" type="checkbox" role="switch" name="razorpay_enabled" value="1" @checked($razorpayOn)><span aria-hidden="true"></span></span>
            </div>
            <div class="form-grid smtp-fields">
        <label class="field">Razorpay gateway mode<select name="gateway_mode">
            @foreach(['disabled' => 'Disabled', 'test' => 'Razorpay Test', 'live' => 'Razorpay Live'] as $mode => $label)
                <option value="{{ $mode }}" @selected(old('gateway_mode', $values['gateway_mode'] ?? 'disabled') === $mode)>{{ $label }}</option>
            @endforeach
        </select></label>
        <x-input name="key_id" label="Razorpay key ID" :value="$values['key_id'] ?? ''" />
        <x-input name="gateway_account_id" label="Razorpay webhook account ID" :value="$values['gateway_account_id'] ?? ''" />
        <x-setting-secret name="gateway_secret" label="Gateway secret" :configured="$configured" />
        <x-setting-secret name="webhook_secret" label="Webhook secret" :configured="$configured" />
            </div>
        </fieldset>
        @break
    @case('email-templates')
        <x-input name="template_subject" label="SMTP test subject" :value="$values['template_subject'] ?? 'Atelier BOQ SMTP verification'" required maxlength="140" />
        <label class="field">SMTP test message<textarea name="template_body" required maxlength="4000">{{ old('template_body', $values['template_body'] ?? 'This message confirms your platform SMTP connection.') }}</textarea></label>
        @break
@endswitch
