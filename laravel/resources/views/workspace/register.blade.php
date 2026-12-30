@component('layouts.auth', ['panel' => $panel, 'title' => 'Create your studio workspace', 'description' => 'Set up your company account to start estimating.'])
    <form action="{{ route('workspace.register.store') }}" method="post" data-submit-once @if(($captchaProvider ?? null) === 'google-v3') data-recaptcha-v3="{{ $captchaSiteKey ?? '' }}" data-recaptcha-action="register" @endif>
        @csrf
        <input type="hidden" name="cycle" value="{{ old('cycle', $selectedCycle) }}">
        <input type="text" name="website_url" value="" tabindex="-1" autocomplete="off" aria-hidden="true" hidden>
        <x-input name="name" label="Your full name" autocomplete="name" maxlength="120" required autofocus />
        <x-input name="company_name" label="Studio or company name" autocomplete="organization" maxlength="120" required />
        <x-input name="email" label="Work email" type="email" autocomplete="email" maxlength="254" required />
        <div class="form-grid">
            <x-input name="phone" label="Phone number (optional)" type="tel" autocomplete="tel" maxlength="24" placeholder="+91 98765 43210" />
            <x-input name="city" label="City (optional)" maxlength="80" placeholder="Bengaluru" />
        </div>
        @if($plans->isNotEmpty())
            @php($activeCycle = old('cycle', $selectedCycle))
            <label class="field">Starting plan
                <select name="plan_version">
                    @php($gstNote = app(\App\Domain\Billing\SaleTax::class)->note())
                    @foreach($plans as $plan)
                        @php($v = $plan->publishedVersion)
                        <option value="{{ $v->public_id }}" @selected(old('plan_version', $selectedPlan) === $v->public_id)>
                            @if($v->monthly_amount_minor === 0)
                                {{ $v->name }} · Free
                            @elseif($activeCycle === 'annual' && $v->annual_amount_minor > 0)
                                {{ $v->name }} · ₹{{ $v->annualPrice() }}/yr {{ $gstNote }}
                            @else
                                {{ $v->name }} · ₹{{ $v->monthlyPrice() }}/mo {{ $gstNote }}
                            @endif
                        </option>
                    @endforeach
                </select>
            </label>
        @endif
        <x-input name="password" label="Password (12–72 characters)" type="password" revealable autocomplete="new-password" minlength="12" maxlength="72" required />
        <x-input name="password_confirmation" label="Confirm password" type="password" revealable autocomplete="new-password" minlength="12" maxlength="72" required />
        @if(($captchaProvider ?? null) === 'google-v2')
            <div class="g-recaptcha" data-size="compact" data-sitekey="{{ $captchaSiteKey }}"></div>
            <script src="https://www.google.com/recaptcha/api.js" defer></script>
        @elseif(($captchaProvider ?? null) === 'google-v3')
            <input type="hidden" name="g-recaptcha-response">
            <p role="status" data-captcha-status></p>
            <script src="https://www.google.com/recaptcha/api.js?render={{ $captchaSiteKey }}" defer></script>
        @elseif(($captchaProvider ?? null) === 'turnstile')
            <div class="cf-turnstile" data-sitekey="{{ $captchaSiteKey }}" data-action="register"></div>
            <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" defer></script>
        @endif
        @error('captcha')<p class="field-error" role="alert">{{ $message }}</p>@enderror
        <x-button :primary="true">Create workspace</x-button>
    </form>
    <p class="studio-switch">Already have a workspace? <a href="{{ route('workspace.login') }}">Sign in</a></p>
@endcomponent
