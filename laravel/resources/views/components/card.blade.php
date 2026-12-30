@props(['title', 'description' => null])
<section {{ $attributes->class('card') }}>
    <div class="card-heading">
        @isset($actions)
            <div class="table-toolbar"><div><h2>{{ $title }}@isset($titleBadge) {{ $titleBadge }}@endisset</h2>@if($description)<p class="muted">{{ $description }}</p>@endif</div>{{ $actions }}</div>
        @else
            <div class="card-heading-copy">
            <h2>{{ $title }}@isset($titleBadge) {{ $titleBadge }}@endisset</h2>
            @if($description)<p class="muted">{{ $description }}</p>@endif
            </div>
        @endisset
    </div>
    <div class="card-body">{{ $slot }}</div>
</section>
