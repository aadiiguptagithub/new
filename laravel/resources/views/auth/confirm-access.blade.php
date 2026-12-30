@component('layouts.auth', ['panel' => $panel, 'title' => 'Confirm secure access', 'description' => 'Confirm your current password to manage sensitive security settings.'])
    <form method="post" action="{{ \App\Http\PanelResolver::path(request(), '/confirm-access') }}" data-submit-once>
        @csrf
        <x-input name="password" label="Current password" type="password" autocomplete="current-password" required />
        <x-button :primary="true">Confirm access</x-button>
    </form>
    <a href="{{ \App\Http\PanelResolver::path(request(), '/security') }}">Back to account security</a>
@endcomponent
