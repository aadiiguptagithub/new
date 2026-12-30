{{-- Phone only: five links of the side menu, always in reach of the thumb. The side menu itself stays complete. --}}
@props(['panel', 'groups'])
@php($shortcuts = \App\Support\BottomNav::items($panel, $groups))
@if($shortcuts !== [])
    <nav class="bottom-nav" aria-label="Shortcuts">
        @foreach($shortcuts as $item)
            <a @class(['bottom-nav-link', 'is-centre' => $item['centre']]) href="{{ $item['href'] }}" aria-label="{{ $item['label'] }}" @if($item['current']) aria-current="page" @endif>
                <span class="bottom-nav-icon"><x-icon :name="$item['icon']" /></span>
                <span class="bottom-nav-name" aria-hidden="true">{{ $item['short'] }}</span>
            </a>
        @endforeach
    </nav>
@endif
