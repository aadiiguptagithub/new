@component('layouts.auth', ['panel' => $panel, 'title' => 'Reset your password', 'description' => 'We will send a single-use link if this email belongs to an account.'])
    <form method="post" action="{{ \App\Http\PanelResolver::path(request(), '/forgot-password') }}" data-submit-once>@csrf<x-input name="email" label="Email address" type="email" autocomplete="username" required maxlength="254" /><x-button :primary="true">Send reset link</x-button></form>
    <a class="studio-back-login" href="{{ \App\Http\PanelResolver::path(request(), '/login') }}">
        <svg width="22" height="16" viewBox="0 0 22 16" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M21 8H1.5m4-4-4 4 4 4"/>
                    </svg>
        Back to sign in
    </a>
@endcomponent
