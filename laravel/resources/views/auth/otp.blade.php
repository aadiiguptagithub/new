@component('layouts.auth', [
    'panel' => $panel,
    'title' => $mode === 'register' ? 'Verify your email' : 'Enter verification code',
    'description' => 'We sent a 6-digit OTP code to '.$maskedEmail.'.',
])
    @if(session('status'))
        <div class="alert alert-success" role="status">{{ session('status') }}</div>
    @endif

    <form action="{{ $verifyAction }}" method="post" data-submit-once class="stack">
        @csrf
        <label class="field" for="otp-code">6-digit OTP code
            <input class="otp-input"
                id="otp-code"
                name="code"
                type="text"
                inputmode="numeric"
                pattern="[0-9]{6}"
                maxlength="6"
                minlength="6"
                autocomplete="one-time-code"
                placeholder="000000"
                required
                autofocus
            >
        </label>
        @error('code')<p class="field-error" role="alert">{{ $message }}</p>@enderror
        <p class="muted flush text-note">
            Code expires in about {{ max(1, (int) ceil($expiresIn / 60)) }} min · {{ $attemptsLeft }} attempt(s) left.
        </p>
        <x-button :primary="true">{{ $mode === 'register' ? 'Verify & create workspace' : 'Verify & sign in' }}</x-button>
    </form>

    <form class="auth-resend" action="{{ $resendAction }}" method="post" data-submit-once>
        @csrf
        <x-button type="submit">
            @if($resendIn > 0)
                Resend OTP (available in {{ $resendIn }}s)
            @else
                Resend OTP email
            @endif
        </x-button>
    </form>

    <p class="studio-switch auth-switch-gap">
        <a href="{{ $backUrl }}">{{ $backLabel }}</a>
    </p>
@endcomponent
