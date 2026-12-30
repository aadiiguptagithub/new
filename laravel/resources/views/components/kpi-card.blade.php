@props([
    'label',
    'value',
    'note' => null,
    'icon' => 'chart',
    'tone' => null,
    'href' => null,
    'badge' => null,
    'aggregate' => null,
])
@php
    // A count, an amount or "3 / 10" stays on one line and a narrow card shrinks it to fit (kpi-cards.css).
    // Its length is counted in digit widths (a comma, a point or a space takes about half a digit), from 6 to 20.
    // The page's style policy allows no inline style, so the length travels as an attribute.
    $text = trim((string) $value);
    $digits = preg_match('~\A[^\s\p{L}]*\d[^\s\p{L}]*( / [^\s\p{L}]+)?\z~u', $text) === 1
        ? min(20, max(6, (int) ceil(mb_strlen($text) - 0.5 * preg_match_all('/[,. ]/', $text))))
        : null;
@endphp
{{-- The colour follows the card's place in the row. A tone of danger or warning overrules it. --}}
<article class="kpi-card" @if(in_array($tone, ['danger', 'warning'], true)) data-tone="{{ $tone }}" @endif>
    <header>
        <h2 class="kpi-label">{{ $label }}</h2>
        @if($badge)<span class="kpi-badge">{{ $badge }}</span>@endif
        @if($href)
            <a class="kpi-mark kpi-open" href="{{ $href }}" aria-label="Open {{ $label }}"><x-icon name="arrow-out" /></a>
        @elseif(! $badge)
            <span class="kpi-mark" aria-hidden="true"><x-icon :name="$icon" /></span>
        @endif
    </header>
    <strong @class(['kpi-value', 'is-text' => $digits === null]) @if($digits !== null) data-kpi-digits="{{ $digits }}" @endif @if($aggregate) data-boq-aggregate="{{ $aggregate }}" @endif>{{ $value }}</strong>
    @if(filled($note))<p class="kpi-note">{{ $note }}</p>@endif
</article>
