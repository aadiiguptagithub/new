@component('layouts.auth', ['panel' => $panel, 'title' => 'Accept invitation', 'description' => 'Set a password for the email address that received this invitation.'])
    <form method="post" action="{{ route($panel->value.'.invitation.accept', $invitation) }}" class="stack" data-invitation-form>
        @csrf
        <input type="hidden" name="invitation_token">
        <x-input name="password" type="password" revealable label="New password" minlength="12" maxlength="72" autocomplete="new-password" />
        <x-input name="password_confirmation" type="password" revealable label="Confirm password" maxlength="72" autocomplete="new-password" />
        <x-button :primary="true" disabled>Accept invitation</x-button>
        <p data-invitation-hint>Open the complete link from your invitation email to enable this form.</p>
        <p>Already have an account? Sign in as the invited email, then open the email link again. Leave these password fields empty.</p>
    </form>
@endcomponent
