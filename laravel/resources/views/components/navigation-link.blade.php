@props(['item'])

<a class="nav-link" href="{{ $item['href'] }}" @if($item['current']) aria-current="page" @endif>
    <x-icon :name="$item['icon']" />
    <span>{{ $item['label'] }}</span>
    @if($item['preview'])
        <small class="nav-preview" title="UI preview · Backend pending">UI</small>
    @endif
</a>
