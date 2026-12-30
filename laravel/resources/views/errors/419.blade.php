<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Page expired — Atelier BOQ</title>
    @vite(['resources/css/app.css'])
</head>
<body class="error-page">
    <main class="auth-shell">
        <section class="card auth-card">
            <p class="eyebrow">Error 419</p>
            <h1>Page expired</h1>
            <p class="muted">This page was open for too long, so the form could not be sent. Go back in your browser, refresh the page and try again.</p>
            <div class="row">
                <a class="button button-primary" href="{{ url('/') }}">Go to dashboard</a>
            </div>
        </section>
    </main>
</body>
</html>
