<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Not included in your plan — Atelier BOQ</title>
    @vite(['resources/css/app.css'])
</head>
<body class="error-page">
    <main class="auth-shell">
        <section class="card auth-card">
            <p class="eyebrow">Plan limit</p>
            <h1>Not included in your plan</h1>
            <p class="muted" role="alert">{{ $message ?: 'Your current plan does not include this.' }}</p>
            @if(! $billingUrl)
                <p class="muted">Ask the studio owner to renew or change the plan.</p>
            @endif
            <div class="row">
                @if($billingUrl)
                    <a class="button button-primary" href="{{ $billingUrl }}">Open Plan &amp; Billing</a>
                @endif
                <a class="button" href="{{ $backUrl }}">Go back</a>
            </div>
        </section>
    </main>
</body>
</html>
