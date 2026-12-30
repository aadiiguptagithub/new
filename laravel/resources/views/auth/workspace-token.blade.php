@component('layouts.auth', [
    'panel' => $panel,
    'title' => 'Enter workspace PIN',
    'description' => 'New device detected for '.$email.'. Enter your 4-digit workspace PIN to continue. Signing in here will log out your previous device.',
])
    @if(session('status'))
        <div class="alert alert-success" role="status">{{ session('status') }}</div>
    @endif

    <form action="{{ $verifyAction }}" method="post" data-submit-once class="stack">
        @csrf
        <label class="field" for="workspace-token">Workspace PIN (4 digits)
            <input class="token-input"
                id="workspace-token"
                name="workspace_token"
                type="text"
                inputmode="numeric"
                pattern="[0-9]{4}"
                minlength="4"
                maxlength="4"
                autocomplete="off"
                placeholder="0000"
                required
                autofocus
            >
        </label>
        @error('workspace_token')<p class="field-error" role="alert">{{ $message }}</p>@enderror
        <p class="muted flush text-note">
            This attaches your account to this device ({{ $attemptsLeft }} attempt(s) left). If you already logged in on another laptop, that session will be signed out automatically.
        </p>
        <x-button :primary="true">Verify PIN &amp; sign in</x-button>
    </form>

    <p class="studio-switch auth-switch-gap">
        <a href="{{ $backUrl }}">Back to sign in</a>
    </p>
@endcomponent
