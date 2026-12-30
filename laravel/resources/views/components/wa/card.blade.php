@props(['title' => null, 'description' => null])
<section {{ $attributes->class('wa-card') }}>
    @if($title)<header class="wa-card-head"><div><h2>{{ $title }}</h2>@if($description)<p>{{ $description }}</p>@endif</div>@isset($actions)<div class="wa-inline">{{ $actions }}</div>@endisset</header>@endif
    <div class="wa-card-body">{{ $slot }}</div>
</section>
