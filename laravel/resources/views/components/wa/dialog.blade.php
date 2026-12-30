@props(['id', 'title', 'description' => null])
<dialog {{ $attributes->class('wa-dialog') }} id="{{ $id }}" aria-labelledby="{{ $id }}-title" closedby="any">
    <header class="wa-dialog-head"><div><h2 id="{{ $id }}-title">{{ $title }}</h2>@if($description)<p>{{ $description }}</p>@endif</div><x-wa.button variant="ghost" size="icon" icon="close" data-dialog-close aria-label="Close {{ $title }}" /></header>
    <div class="wa-dialog-body">{{ $slot }}</div>
    @isset($footer)<footer class="wa-dialog-foot">{{ $footer }}</footer>@endisset
</dialog>
