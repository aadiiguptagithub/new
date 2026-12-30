{{--
    Rows are <tr role="row" data-wa-row data-filter="key" data-search="words"> with <x-wa.cell> inside.
    With :pages (a paginator) the server searches, filters and pages; every filter then needs its own href.
--}}
@props(['id', 'caption', 'columns', 'filters' => [], 'searchLabel' => 'Search', 'pageSize' => 10, 'pages' => null, 'search' => '', 'current' => 'all'])
@php
    $numbers = $pages === null ? [] : array_values(array_filter(range(1, $pages->lastPage()), fn (int $at): bool => $at === 1 || $at === $pages->lastPage() || abs($at - $pages->currentPage()) <= 1));
@endphp
<section {{ $attributes->class('wa-table') }} id="{{ $id }}" aria-label="{{ $caption }}" @if($pages === null) data-wa-table data-page-size="{{ $pageSize }}" @endif>
    <div class="wa-table-tools">
        @if($filters !== [])
            <div class="wa-segments" role="group" aria-label="Filter {{ mb_strtolower($caption) }}">
                @foreach($filters as $filter)
                    @if($pages !== null)<a href="{{ $filter['href'] }}" @if($filter['key'] === $current) aria-current="true" @endif>{{ $filter['label'] }}<span>{{ number_format($filter['count']) }}</span></a>
                    @else<button type="button" data-wa-filter="{{ $filter['key'] }}" aria-pressed="{{ $loop->first ? 'true' : 'false' }}">{{ $filter['label'] }}<span>{{ $filter['count'] }}</span></button>@endif
                @endforeach
            </div>
        @endif
        @if($pages !== null)
            <form class="wa-search" method="get" role="search"><x-icon name="search" /><input type="search" name="search" value="{{ $search }}" id="{{ $id }}-search" aria-label="{{ $searchLabel }}" placeholder="{{ $searchLabel }}" autocomplete="off" maxlength="80">@if($current !== 'all')<input type="hidden" name="status" value="{{ $current }}">@endif<input type="hidden" name="per_page" value="{{ $pages->perPage() }}"></form>
        @else
            <div class="wa-search"><x-icon name="search" /><input type="search" id="{{ $id }}-search" aria-label="{{ $searchLabel }}" placeholder="{{ $searchLabel }}" autocomplete="off" maxlength="120" data-wa-search></div>
        @endif
    </div>
    <div class="wa-table-frame">
        @if($pages === null || $pages->isNotEmpty())
            <div class="wa-table-scroll" role="region" aria-label="{{ $caption }} table" tabindex="0">
                <table role="table">
                    <thead role="rowgroup"><tr role="row">
                        @foreach($columns as $column)<th role="columnheader" scope="col">@if($column === 'Actions')<span class="sr-only">{{ $column }}</span>@else{{ $column }}@endif</th>@endforeach
                    </tr></thead>
                    <tbody role="rowgroup">{{ $slot }}</tbody>
                </table>
            </div>
        @endif
        @if($pages === null)
            <div data-wa-none hidden><x-wa.empty-state icon="search" title="No matches" text="Nothing fits this search and filter."><x-wa.button data-wa-reset>Clear search and filter</x-wa.button></x-wa.empty-state></div>
        @elseif($pages->isEmpty())
            <x-wa.empty-state icon="search" title="No matches" text="Nothing fits this search and filter."><x-wa.button :href="request()->url()">Clear search and filter</x-wa.button></x-wa.empty-state>
        @endif
    </div>
    <footer class="wa-table-foot">
        @if($pages === null)
            <p role="status" data-wa-count></p>
            <label class="wa-page-size">Rows per page<select data-wa-size>@foreach(collect([$pageSize, 10, 25, 50])->unique()->sort() as $size)<option value="{{ $size }}" @selected($size === $pageSize)>{{ $size }}</option>@endforeach</select></label>
            <nav class="wa-pager" aria-label="{{ $caption }} pages" data-wa-pager></nav>
        @else
            <p>{{ $pages->isEmpty() ? 'No matches' : 'Showing '.number_format($pages->firstItem()).' to '.number_format($pages->lastItem()).' of '.number_format($pages->total()) }}</p>
            <label class="wa-page-size">Rows per page<select data-per-page-select>@foreach(collect([10, 25, 50, 100, $pages->perPage()])->unique()->sort() as $size)<option value="{{ $size }}" data-url="{{ request()->fullUrlWithQuery(['page' => 1, 'per_page' => $size]) }}" @selected($size === $pages->perPage())>{{ $size }}</option>@endforeach</select></label>
            @if($pages->hasPages())
                <nav class="wa-pager" aria-label="{{ $caption }} pages">
                    @if($pages->previousPageUrl())<x-wa.button size="icon" icon="forward" :href="$pages->previousPageUrl()" data-step="-1" aria-label="Previous page" />@endif
                    @foreach($numbers as $at)
                        @if(! $loop->first && $at - $numbers[$loop->index - 1] > 1)<span aria-hidden="true">…</span>@endif
                        <a class="wa-btn wa-btn-outline" href="{{ $pages->url($at) }}" aria-label="Page {{ $at }}" @if($at === $pages->currentPage()) aria-current="page" @endif>{{ $at }}</a>
                    @endforeach
                    @if($pages->nextPageUrl())<x-wa.button size="icon" icon="forward" :href="$pages->nextPageUrl()" data-step="1" aria-label="Next page" />@endif
                </nav>
            @endif
        @endif
    </footer>
</section>
