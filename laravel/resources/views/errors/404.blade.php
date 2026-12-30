<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Page not found — Atelier BOQ</title>
    @vite(['resources/css/app.css'])
</head>
<body class="error-page">
    <main class="auth-shell">
        <section class="card auth-card">
            <p class="eyebrow">Error 404</p>
            <h1>Page not found</h1>
            <p class="muted">This page does not exist or was moved. Check the address, or go back to the dashboard.</p>
            <div class="row">
                <a class="button button-primary" href="{{ url('/') }}">Go to dashboard</a>
            </div>
        </section>
    </main>
</body>
</html>
