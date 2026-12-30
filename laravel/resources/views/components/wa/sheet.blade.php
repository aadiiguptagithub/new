{{-- Side panel. Opened by data-dialog-open="{id}"; the browser keeps focus inside and returns it on close. --}}
@props(['id', 'title', 'description' => null, 'wide' => false])
<dialog {{ $attributes->class(['wa-sheet', 'wa-sheet-wide' => $wide]) }} id="{{ $id }}" aria-labelledby="{{ $id }}-title" closedby="any">
    <div class="wa-sheet-inner">
        <header class="wa-sheet-head"><div><h2 id="{{ $id }}-title">{{ $title }}</h2>@if($description)<p>{{ $description }}</p>@endif</div><x-wa.button variant="ghost" size="icon" icon="close" data-dialog-close aria-label="Close {{ $title }}" /></header>
        <div class="wa-sheet-body">{{ $slot }}</div>
        @isset($footer)<footer class="wa-sheet-foot">{{ $footer }}</footer>@endisset
    </div>
</dialog>
