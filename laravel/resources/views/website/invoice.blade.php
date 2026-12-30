{{-- The page behind the link in an invoice email: the buyer sees, prints and downloads the invoice without signing in. --}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $paper ? $paper['title'].' '.$paper['number'].' · '.$paper['brand']['name'] : 'Invoice link' }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="public-quote-body" data-panel="workspace">
    <div class="public-quote-shell">
        @if($paper)
            <header class="public-quote-topbar">
                <div class="public-quote-brand">
                    <strong>{{ $paper['title'] }} {{ $paper['number'] }}</strong>
                    <span class="public-quote-status">{{ $paper['brand']['name'] }} · {{ $paper['net'] }} · {{ $paper['status'] }}</span>
                </div>
                <div class="public-quote-actions">
                    <button class="button" type="button" data-print-page>Print</button>
                    <a class="button button-primary" href="{{ $pdfUrl }}">Download PDF</a>
                </div>
            </header>
            <main class="public-quote-stage" id="main">
                @include('platform.saas-invoices.paper')
            </main>
        @else
            <main class="public-quote-stage" id="main">
                <section class="public-quote-remark card">
                    <h1 class="public-quote-remark-title">This invoice link does not work any more</h1>
                    <p class="public-quote-remark-lead">The link has expired or is not complete. Please open it again from the email, or ask us for a new one. You also find every invoice after signing in, under Plan &amp; Billing.</p>
                </section>
            </main>
        @endif
    </div>
</body>
</html>
