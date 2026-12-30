@php
    // Maintenance says "Back soon". A refusal that carries its own reason (no document scanner, a PDF that is
    // not ready, a switched-off checkout) shows that reason and the way back, not "being updated".
    $reason = isset($exception) ? trim((string) $exception->getMessage()) : '';
    $maintenance = $reason === '' || $reason === 'Service Unavailable';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $maintenance ? 'Back soon' : 'Not available right now' }} — Atelier BOQ</title>
    @vite(['resources/css/app.css'])
</head>
<body class="error-page">
    <main class="auth-shell">
        <section class="card auth-card">
            <p class="eyebrow">Error 503</p>
            @if($maintenance)
                <h1>Back soon</h1>
                <p class="muted">Atelier BOQ is being updated right now. Try again in a few minutes.</p>
                <div class="row">
                    <a class="button button-primary" href="{{ url('/') }}">Try again</a>
                </div>
            @else
                @php
                    $previous = url()->previous();
                    $backUrl = parse_url($previous, PHP_URL_HOST) === request()->getHost() ? $previous : url('/');
                @endphp
                <h1>Not available right now</h1>
                <p class="muted" role="alert">{{ $reason }}</p>
                <div class="row">
                    <a class="button button-primary" href="{{ $backUrl }}">Go back</a>
                </div>
            @endif
        </section>
    </main>
</body>
</html>
