@props(['text'])
{{-- A small "i" beside a word that needs explaining. resources/js/modules/info-tip.js shows the text in one shared bubble. --}}
<span class="info-tip" tabindex="0" role="note" aria-label="{{ $text }}"><span aria-hidden="true">i</span></span>
