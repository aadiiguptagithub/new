{{-- Shapes match what is loading: table, stats, cards, chat or form. --}}
@props(['shape' => 'table', 'rows' => 5])
<div {{ $attributes->class('wa-skeleton') }} data-shape="{{ $shape }}" aria-hidden="true">
    @if($shape === 'stats' || $shape === 'cards')
        @for($i = 0; $i < ($shape === 'stats' ? 4 : 3); $i++)<div class="wa-card wa-skeleton-stat"><span class="sk-bar sk-sm"></span><span class="sk-bar sk-lg"></span><span class="sk-bar sk-md"></span></div>@endfor
    @elseif($shape === 'chat')
        <div class="wa-skeleton-list">@for($i = 0; $i < $rows; $i++)<div><span class="sk-pill"></span><p><span class="sk-bar sk-md"></span><span class="sk-bar"></span></p></div>@endfor</div>
        <div class="wa-skeleton-thread">@for($i = 0; $i < $rows; $i++)<div><span class="sk-bar"></span><span class="sk-bar sk-md"></span></div>@endfor</div>
    @elseif($shape === 'form')
        @for($i = 0; $i < $rows; $i++)<div class="wa-skeleton-field"><span class="sk-bar sk-sm"></span><span class="sk-pill"></span></div>@endfor
    @else
        @for($i = 0; $i <= $rows; $i++)<div class="wa-skeleton-row"><span class="sk-bar"></span><span class="sk-bar"></span><span class="sk-bar"></span><span class="sk-bar"></span></div>@endfor
    @endif
</div>
