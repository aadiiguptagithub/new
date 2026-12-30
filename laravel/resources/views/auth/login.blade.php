@component('layouts.auth', ['panel' => $panel, 'title' => 'Welcome back', 'description' => ($panel->value === 'platform' ? 'Sign in to manage the Atelier BOQ platform.' : 'Sign in to access your estimates and projects.')])
    <form action="{{ \App\Http\PanelResolver::path(request(), '/login') }}" method="post" data-submit-once @if($captchaProvider === 'google-v3') data-recaptcha-v3="{{ $captchaSiteKey }}" @endif>@csrf
        <x-input name="email" label="Email address" type="email" autocomplete="username" maxlength="254" required autofocus />
        <x-input name="password" label="Password" type="password" revealable autocomplete="current-password" maxlength="255" required />
        @if($captchaProvider === 'google-v2')
            <div class="g-recaptcha" data-size="compact" data-sitekey="{{ $captchaSiteKey }}"></div>
            <script src="https://www.google.com/recaptcha/api.js" defer></script>
        @elseif($captchaProvider === 'google-v3')
            <input type="hidden" name="g-recaptcha-response">
            <p role="status" data-captcha-status></p>
            <script src="https://www.google.com/recaptcha/api.js?render={{ $captchaSiteKey }}" defer></script>
        @elseif($captchaProvider === 'turnstile')
            <div class="cf-turnstile" data-sitekey="{{ $captchaSiteKey }}" data-action="login"></div>
            <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" defer></script>
        @endif
        @error('captcha')<p class="field-error" role="alert">{{ $message }}</p>@enderror
        <a href="{{ \App\Http\PanelResolver::path(request(), '/forgot-password') }}">Forgot your password?</a><x-button :primary="true">Sign in</x-button>
    </form>
    <x-button type="button" class="studio-help" data-dialog-open="signin-help">Help with signing in</x-button>
    @if($panel === App\Domain\Identity\Panel::Workspace)
        <p class="studio-switch">New studio? <a href="{{ route('workspace.register') }}">Create a workspace</a></p>
    @endif
    <dialog id="signin-help" class="studio-help-modal" aria-labelledby="signin-help-title" closedby="any">
        <header>
            <h2 id="signin-help-title">Help with signing in</h2>
            <x-button type="button" class="button-icon" data-dialog-close aria-label="Close help"><x-icon name="close" /></x-button>
        </header>
        <p>{{ $panel === App\Domain\Identity\Panel::Platform ? 'Use the email address that received your platform invitation.' : 'Use the email address linked to your studio workspace.' }}</p>
        <a href="{{ \App\Http\PanelResolver::path(request(), '/forgot-password') }}">Reset your password</a>
    </dialog>
@endcomponent
