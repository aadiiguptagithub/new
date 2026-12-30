@php
    $isLengthAware = method_exists($paginator, 'total') && method_exists($paginator, 'lastPage');
    $current = (int) $paginator->currentPage();
    $last = $isLengthAware ? max(1, (int) $paginator->lastPage()) : $current;
    $total = $isLengthAware ? (int) $paginator->total() : null;
    $firstItem = $paginator->firstItem() ?? 0;
    $lastItem = $paginator->lastItem() ?? 0;
    $currentPerPage = (int) $paginator->perPage();
    $pageName = method_exists($paginator, 'getPageName') ? $paginator->getPageName() : 'page';
    $perPageParam = ($pageName === 'page' || in_array($pageName, ['categories_page', 'subcategories_page'], true))
        ? 'per_page'
        : $pageName.'_per_page';
    $isAllSelected = strtolower((string) request()->query($perPageParam, '')) === 'all'
        || $currentPerPage === \App\Support\PerPage::ALL_LIMIT;
    $sizeOptions = \App\Support\PerPage::OPTIONS;
    if (! $isAllSelected && ! in_array($currentPerPage, $sizeOptions, true) && $currentPerPage > 0) {
        $sizeOptions[] = $currentPerPage;
        sort($sizeOptions);
    }

    $pages = [];
    if ($isLengthAware && $last > 1) {
        $pages[] = 1;
        $start = max(2, $current - 1);
        $end = min($last - 1, $current + 1);
        if ($start > 2) {
            $pages[] = null;
        }
        for ($p = $start; $p <= $end; $p++) {
            $pages[] = $p;
        }
        if ($end < $last - 1) {
            $pages[] = null;
        }
        $pages[] = $last;
    }
@endphp
<nav class="directory-pager" aria-label="Pagination">
    <div class="directory-pager-meta">
        @if($isLengthAware)
            @if($total > 0)
                <span class="directory-pager-range">Showing <strong>{{ number_format($firstItem) }}–{{ number_format($lastItem) }}</strong> of <strong>{{ number_format($total) }}</strong></span>
            @else
                <span class="directory-pager-range">No records</span>
            @endif
        @else
            <span class="directory-pager-range">Page {{ $current }}</span>
        @endif

        @if($isLengthAware && $total > 0)
            <label class="directory-pager-size">
                <span>Rows</span>
                <select class="pager-per-page" aria-label="Rows per page" data-per-page-select>
                    @foreach($sizeOptions as $opt)
                        <option
                            value="{{ $opt }}"
                            data-url="{{ request()->fullUrlWithQuery([$pageName => 1, $perPageParam => $opt]) }}"
                            @selected(! $isAllSelected && $currentPerPage === $opt)
                        >{{ $opt }}</option>
                    @endforeach
                    <option
                        value="all"
                        data-url="{{ request()->fullUrlWithQuery([$pageName => 1, $perPageParam => 'all']) }}"
                        @selected($isAllSelected)
                    >All</option>
                </select>
            </label>
        @endif
    </div>

    @if($paginator->hasPages())
        <div class="directory-pager-controls">
            @if($paginator->previousPageUrl())
                <a class="button pager-nav-btn" href="{{ $paginator->previousPageUrl() }}" rel="prev"><x-icon name="forward" /><span>Previous</span></a>
            @else
                <span class="button pager-nav-btn is-disabled" aria-disabled="true"><x-icon name="forward" /><span>Previous</span></span>
            @endif

            @if($isLengthAware && count($pages) > 0)
                <div class="directory-pager-pages" role="group" aria-label="Page numbers">
                    @foreach($pages as $pageNum)
                        @if($pageNum === null)
                            <span class="pager-ellipsis" aria-hidden="true">…</span>
                        @elseif($pageNum === $current)
                            <span class="pager-page is-active" aria-current="page">{{ $pageNum }}</span>
                        @else
                            <a class="pager-page" href="{{ $paginator->url($pageNum) }}" aria-label="Page {{ $pageNum }}">{{ $pageNum }}</a>
                        @endif
                    @endforeach
                </div>
            @endif

            @if($paginator->nextPageUrl())
                <a class="button pager-nav-btn is-next" href="{{ $paginator->nextPageUrl() }}" rel="next"><span>Next</span><x-icon name="forward" /></a>
            @else
                <span class="button pager-nav-btn is-next is-disabled" aria-disabled="true"><span>Next</span><x-icon name="forward" /></span>
            @endif
        </div>
    @endif
</nav>
