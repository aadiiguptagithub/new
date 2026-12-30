@props(['title', 'prompt', 'url', 'placeholder' => null])
<x-drawer id="screen-search" :title="$title" icon-close class="workspace-search">
    <div class="workspace-search-field">
        <x-icon name="search" />
        <input id="page-search" type="search" aria-label="{{ $prompt }}"
            placeholder="{{ $placeholder ?? $prompt }}" maxlength="80"
            data-page-search data-live-search-url="{{ $url }}"
            autocomplete="off" autofocus>
    </div>
    <p class="workspace-search-status" role="status" data-workspace-search-status></p>
    <div class="page-search-results" data-live-search-results></div>
    <section class="workspace-search-group" aria-labelledby="workspace-search-pages">
        <h3 id="workspace-search-pages">Pages</h3>
        <div class="page-search-results" data-page-search-results></div>
    </section>
    <template data-workspace-search-result>
        <a class="workspace-search-result">
            <span class="workspace-search-result-icon"><x-icon name="file" /></span>
            <span>
                <strong data-search-result-title></strong>
                <small data-search-result-meta></small>
            </span>
            <x-icon name="forward" class="workspace-search-result-arrow" />
        </a>
    </template>
</x-drawer>
