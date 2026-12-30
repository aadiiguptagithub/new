<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Something went wrong — Atelier BOQ</title>
    @vite(['resources/css/app.css'])
</head>
<body class="error-page">
    <main class="auth-shell">
        <section class="card auth-card">
            <p class="eyebrow">Error 500</p>
            <h1>Something went wrong</h1>
            <p class="muted">The page could not be loaded because of a problem on our side. Try again in a moment.</p>
            <div class="row">
                <a class="button button-primary" href="{{ url('/') }}">Go to dashboard</a>
            </div>
        </section>
    </main>
</body>
</html>
