@php
    // Someone whose access to the studio was suspended or removed is refused on the dashboard itself, so "Go to dashboard"
    // would only bring this page back. They are offered what still works: signing out.
    try {
        $refusedPanel = \App\Http\PanelResolver::forRequest(request());
        $refusedAtHome = trim(request()->getPathInfo(), '/') === trim(\App\Http\PanelResolver::path(request(), '/'), '/')
            && auth()->guard($refusedPanel->guard())->check();
    } catch (\Throwable) {
        $refusedAtHome = false;
    }
    // A signed link (invitation, e-mail verification) that is too old or was cut short in the mail program: say so in
    // plain words instead of the framework's "Invalid signature."
    $deadLink = $exception instanceof \Illuminate\Routing\Exceptions\InvalidSignatureException;
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>403 Forbidden — Atelier BOQ</title>
    @vite(['resources/css/app.css'])
</head>
<body class="error-page">
    <main class="auth-shell">
        <section class="card auth-card">
            <p class="eyebrow">Error 403</p>
            <h1>Forbidden</h1>
            <p class="muted">{{ $deadLink ? 'This link has expired or is incomplete, so it cannot be used. Ask for a new link and open that one.' : ($exception->getMessage() ?: 'You do not have permission to access this page.') }}</p>
            @if($refusedAtHome)
                {{-- Nobody inside a company the SaaS Admin suspended can restore it, so that case is not sent to "the person who manages your access". --}}
                <p class="muted">{{ $exception->getMessage() === \App\Http\Middleware\ResolveTenant::COMPANY_SUSPENDED ? 'You can sign out to use another account.' : 'Ask the person who manages your access to restore it, or sign out to use another account.' }}</p>
            @endif
            <div class="row">
                @if($refusedAtHome)
                    <form method="post" action="{{ \App\Http\PanelResolver::path(request(), '/logout') }}">@csrf<button type="submit" class="button button-primary">Sign out</button></form>
                @else
                    <a class="button button-primary" href="{{ url('/') }}">Go to dashboard</a>
                @endif
            </div>
        </section>
    </main>
</body>
</html>
