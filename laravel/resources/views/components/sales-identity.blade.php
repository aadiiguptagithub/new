@props(['name', 'url' => null])
<div class="sales-identity">
    <span class="sales-avatar" aria-hidden="true">{{ \Illuminate\Support\Str::of($name)->trim()->explode(' ')->filter()->take(2)->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))->implode('') }}</span>
    <div>
        @if($url)<a class="sales-name" href="{{ $url }}">{{ $name }}</a>@else<strong class="sales-name">{{ $name }}</strong>@endif
        @if($slot->isNotEmpty())<div class="sales-identity-meta">{{ $slot }}</div>@endif
    </div>
</div>