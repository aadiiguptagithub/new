<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Too many requests — Atelier BOQ</title>
    @vite(['resources/css/app.css'])
</head>
<body class="error-page">
    <main class="auth-shell">
        <section class="card auth-card">
            <p class="eyebrow">Error 429</p>
            <h1>Too many requests</h1>
            <p class="muted">You did that too many times in a short while. Wait a minute and try again.</p>
            <div class="row">
                <a class="button button-primary" href="{{ url('/') }}">Go to dashboard</a>
            </div>
        </section>
    </main>
</body>
</html>
