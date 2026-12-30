@component('layouts.auth', ['panel' => $panel, 'title' => 'Verify your email', 'description' => 'Open the verification link sent to your account email before continuing.'])
    <form method="post" action="{{ \App\Http\PanelResolver::path(request(), '/verify-email') }}" data-submit-once>@csrf<x-button :primary="true">Send verification email</x-button></form><form method="post" action="{{ \App\Http\PanelResolver::path(request(), '/logout') }}">@csrf<x-button>Sign out</x-button></form>
@endcomponent
