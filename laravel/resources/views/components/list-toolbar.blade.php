@props(['list', 'id', 'label', 'placeholder' => 'Search…', 'maxlength' => 120])
{{-- The bar above a list, the same as the one above the leads: search, saved views, filters (the x-list-filters drawer with this id) and refresh.
     Below it stand the filters in use, each with a cross. --}}
@php
    $view = $list->view();
    $chips = $list->chips();
    $search = $list->value($list->searchName);
@endphp
<div class="ltb-bar" role="toolbar" aria-label="{{ $label }} controls">
    <div class="ltb-left">
        <form method="get" action="{{ route($list->route) }}" class="ltb-search" role="search" data-panel-fresh>
            @foreach($list->hidden($list->searchName) as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
            <x-icon name="search" />
            <input type="search" name="{{ $list->searchName }}" value="{{ $search }}" maxlength="{{ $maxlength }}" placeholder="{{ $placeholder }}" aria-label="Search {{ mb_strtolower($label) }}" autocomplete="off" data-lead-quick-search>
            @if($search !== '')
                <a class="ltb-search-clear" href="{{ $list->url([$list->searchName => null]) }}" title="Clear search" aria-label="Clear search"><x-icon name="close" class="icon-inline" /></a>
            @endif
        </form>
        @if(count($list->views) > 1)
            <details class="ltb-dropdown" data-ltb-menu>
                <summary @class(['ltb-pill-btn', 'ltb-view-trigger', 'is-active' => $view['key'] !== ''])>
                    <x-icon name="bookmark" />
                    <span data-lead-view-label>{{ $view['label'] }}</span>
                    @if($view['count'] !== null)<span class="ltb-count-badge">{{ number_format($view['count']) }}</span>@endif
                    <x-icon name="chevron" />
                </summary>
                <div class="ltb-popover ltb-views-popover" role="menu" aria-label="Saved views">
                    <div class="ltb-pop-head">Saved Views</div>
                    @foreach($list->views as $key => [$name, $count])
                        <a @class(['ltb-menu-item', 'is-selected' => $key === $view['key']]) href="{{ $list->url([$list->viewName => $key]) }}" role="menuitemradio" aria-checked="{{ $key === $view['key'] ? 'true' : 'false' }}"
                            aria-label="{{ $name }}@if($count !== null) ({{ number_format($count) }})@endif">
                            <span class="ltb-menu-label">{{ $name }}</span>
                            <span class="ltb-menu-meta">
                                @if($count !== null)<span class="ltb-item-count">{{ number_format($count) }}</span>@endif
                                <span class="ltb-check-mark" aria-hidden="true" @if($key !== $view['key']) hidden @endif><x-icon name="check" /></span>
                            </span>
                        </a>
                    @endforeach
                </div>
            </details>
        @endif
    </div>
    <div class="ltb-right">
        <button type="button" class="ltb-pill-btn" data-dialog-open="{{ $id }}" aria-haspopup="dialog">
            <x-icon name="filter" /> Advanced filters
            <span class="ltb-item-count" data-advanced-count @if($chips === []) hidden @endif>{{ count($chips) }}</span>
        </button>
        {{ $slot }}
        <a class="ltb-icon-btn" href="{{ $list->url() }}" title="Refresh" aria-label="Refresh {{ mb_strtolower($label) }}"><x-icon name="refresh" /></a>
    </div>
</div>
@if($chips !== [])
    <div class="chip-options ltb-chips" aria-label="Active filters">
        <a class="chip" href="{{ $list->plain() }}">Clear all filters</a>
        @foreach($chips as $chip)
            <a class="chip" href="{{ $chip['url'] }}" aria-label="Remove {{ $chip['label'] }} filter">{{ $chip['label'] }} · {{ $chip['value'] }} <x-icon name="close" class="icon-inline" /></a>
        @endforeach
    </div>
@endif
