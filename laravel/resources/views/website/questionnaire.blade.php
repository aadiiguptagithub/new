<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Project Questionnaire</title>
    <x-assets />
</head>
<body class="pq-body">
    <main
        class="pq-shell"
        data-questionnaire
        data-fields-url="{{ route('public.questionnaire.fields', $share, absolute: false) }}"
        data-submit-url="{{ route('public.questionnaire.submit', $share, absolute: false) }}"
    >
        <header class="pq-head">
            {{-- The studio's name comes with the questions: this page alone does not know a valid link from a guessed one. --}}
            <span class="pq-brand" data-questionnaire-studio></span>
            <h1 class="pq-title">Project Questionnaire</h1>
            <p class="pq-subtitle">Share a few quick details about your project so your studio can prepare an accurate BOQ estimate.</p>
        </header>

        <p role="status" class="pq-status" data-questionnaire-status>Opening questionnaire…</p>

        <form class="pq-card" hidden>
            <div data-questionnaire-fields class="pq-fields"></div>
            <div class="pq-actions">
                <x-button primary>Submit answers</x-button>
            </div>
        </form>

        <p class="pq-footer">Your responses are encrypted and shared privately with your design studio.</p>
    </main>
</body>
</html>
