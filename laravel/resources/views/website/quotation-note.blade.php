@use('App\Domain\Entitlements\PlanPrice')
@use('App\Support\DisplayTime')
{{-- PDF-only quotations have no web page of the document, so this signed page is where the client writes the change they want. --}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $number }} · Ask for a change</title>
    @vite(['resources/css/app.css'])
</head>
<body class="public-quote-body" data-panel="workspace">
    <div class="public-quote-shell">
        <header class="public-quote-topbar">
            <div class="public-quote-brand">
                <strong>Quotation {{ $number }}</strong>
                <span class="public-quote-status">{{ $company !== '' ? $company.' · ' : '' }}Prepared for {{ $client !== '' ? $client : 'you' }} · ₹{{ PlanPrice::formatIndian($total_minor) }}</span>
            </div>
        </header>
        <main class="public-quote-stage" id="main">
            <section class="public-quote-remark card" aria-labelledby="quotation-note-title" data-quotation-note>
                <h1 id="quotation-note-title" class="public-quote-remark-title">Want a change in this quotation?</h1>
                <p class="public-quote-remark-lead">Write what you would like changed. {{ $company !== '' ? $company : 'The studio' }} gets your note with this quotation and replies with a revised one. The quotation itself is in the PDF you received.</p>
                @if($sent)
                    <p class="public-quote-remark-done" role="status" data-quotation-note-sent>Thank you. Your note has reached the studio.</p>
                @endif
                @if($remarks->isNotEmpty())
                    <h2 class="public-quote-remark-sub">Your notes so far</h2>
                    <ol class="public-quote-remark-list">
                        @foreach($remarks as $remark)
                            <li class="public-quote-remark-item">
                                <p class="public-quote-remark-body">{{ $remark->body }}</p>
                                <small class="public-quote-remark-meta">{{ $remark->author_name ? $remark->author_name.' · ' : '' }}{{ DisplayTime::format($remark->created_at, 'd M Y, g:i a', true) }}</small>
                            </li>
                        @endforeach
                    </ol>
                @endif
                <form class="public-quote-remark-form" method="post" action="{{ $action }}">
                    <label class="field" for="quotation-note-name">Your name <span class="muted">(optional)</span>
                        <input id="quotation-note-name" name="name" type="text" maxlength="80" autocomplete="name" value="{{ $old['name'] ?? '' }}">
                    </label>
                    <label class="field" for="quotation-note-text">What would you like changed? *
                        <textarea id="quotation-note-text" name="remark" rows="5" maxlength="{{ $maxLength }}" required
                            @if($error) aria-invalid="true" aria-describedby="quotation-note-error" @endif
                            placeholder="e.g. Please change the wardrobe finish to laminate and remove the TV unit">{{ $old['remark'] ?? '' }}</textarea>
                    </label>
                    @if($error)
                        <p class="public-quote-remark-error" id="quotation-note-error" role="alert">{{ $error }}</p>
                    @endif
                    <button class="button button-primary" type="submit">Send to the studio</button>
                </form>
            </section>
        </main>
    </div>
</body>
</html>
