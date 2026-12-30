{{-- Phone only (< 768px): permission-driven tabs + More drawer button, always in reach of the thumb. --}}
@props(['panel', 'groups'])
@php($shortcuts = \App\Support\BottomNav::items($panel, $groups))
@if($shortcuts !== [] || $panel === \App\Domain\Identity\Panel::Workspace)
    <nav class="bottom-nav" aria-label="Mobile navigation">
        @foreach($shortcuts as $item)
            <a @class(['bottom-nav-link', 'is-centre' => $item['centre']]) href="{{ $item['href'] }}" aria-label="{{ $item['label'] }}" @if($item['current']) aria-current="page" @endif>
                <span class="bottom-nav-icon"><x-icon :name="$item['icon']" /></span>
                <span class="bottom-nav-name" aria-hidden="true">{{ $item['short'] }}</span>
            </a>
        @endforeach
        @if($panel === \App\Domain\Identity\Panel::Workspace)
            <button type="button" class="bottom-nav-link bottom-nav-more" data-dialog-open="mobile-navigation" aria-label="More pages and settings">
                <span class="bottom-nav-icon"><x-icon name="menu" /></span>
                <span class="bottom-nav-name" aria-hidden="true">More</span>
            </button>
        @endif
    </nav>
@endif
