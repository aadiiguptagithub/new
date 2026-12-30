<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Quotation Proposal</title>
    @unless(app(Illuminate\Foundation\Vite::class)->isRunningHot())
        <link rel="preload" href="{{ Vite::asset('node_modules/@fontsource-variable/outfit/files/outfit-latin-wght-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
    @endunless
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="public-quote-body" data-panel="workspace">
    <div class="public-quote-shell" data-public-quotation data-document-url="{{ route('public.quotation.document', $share) }}" data-download-url="{{ route('public.quotation.download', $share) }}" data-remark-url="{{ route('public.quotation.remark', $share) }}">
        <header class="public-quote-topbar">
            <div class="public-quote-brand">
                <strong data-quotation-heading>Client Quotation Proposal</strong>
                <span class="public-quote-status" role="status" data-quotation-status>Loading your A4 quotation…</span>
            </div>
            <div class="public-quote-actions">
                <button class="button" data-quotation-print-public type="button" hidden>Print A4</button>
                <button class="button button-primary" data-quotation-download type="button" hidden>Download PDF</button>
            </div>
        </header>
        <main class="public-quote-stage" id="main">
            <div class="public-quote-skeleton card" data-quotation-skeleton aria-hidden="true">
                <span class="sk-bar sk-title"></span>
                <span class="sk-bar sk-sub"></span>
                <span class="sk-bar"></span>
                <span class="sk-bar"></span>
                <span class="sk-bar"></span>
            </div>
            <div class="public-quote-canvas" data-quotation-content></div>
            {{-- Shown once the quotation has opened; the studio's own preview of the link does not get the form. --}}
            <section class="public-quote-remark card" aria-labelledby="quotation-remark-title" data-quotation-remark hidden>
                <h2 id="quotation-remark-title" class="public-quote-remark-title">Want a change in this quotation?</h2>
                <p class="public-quote-remark-lead">Write what you would like changed. The studio gets your note with this quotation and replies with a revised one.</p>
                <div data-quotation-remark-history hidden>
                    <h3 class="public-quote-remark-sub">Your notes so far</h3>
                    <ol class="public-quote-remark-list" data-quotation-remark-list></ol>
                </div>
                <form class="public-quote-remark-form" data-quotation-remark-form novalidate>
                    <label class="field" for="quotation-remark-name">Your name <span class="muted">(optional)</span>
                        <input id="quotation-remark-name" name="name" type="text" maxlength="80" autocomplete="name">
                    </label>
                    <label class="field" for="quotation-remark-text">What would you like changed? *
                        <textarea id="quotation-remark-text" name="remark" rows="5" maxlength="{{ \App\Domain\Boq\QuotationRemarks::MAX_LENGTH }}" required aria-describedby="quotation-remark-count"
                            placeholder="e.g. Please change the wardrobe finish to laminate and remove the TV unit"></textarea>
                    </label>
                    <p class="public-quote-remark-error" role="alert" data-quotation-remark-error hidden></p>
                    <div class="public-quote-remark-foot">
                        <button class="button button-primary" type="submit" data-quotation-remark-send>Send to the studio</button>
                        <span class="public-quote-remark-count" id="quotation-remark-count" data-quotation-remark-count>0 / {{ \App\Domain\Boq\QuotationRemarks::MAX_LENGTH }}</span>
                    </div>
                </form>
                <p class="public-quote-remark-done" role="status" data-quotation-remark-done hidden>Thank you. Your note has reached the studio.</p>
                <p class="public-quote-remark-lead" data-quotation-remark-preview hidden>Your client sees a box here to ask for a change. This is your own preview, so the box is off.</p>
            </section>
        </main>
    </div>
</body>
</html>
