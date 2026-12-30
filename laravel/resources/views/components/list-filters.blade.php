@props(['list', 'id', 'title' => 'Advanced filters', 'placeholder' => 'Search…', 'maxlength' => 120])
{{-- The filter drawer of a list, opened from x-list-toolbar with the same id. The view stands first, then the sections of the list. --}}
@php($views = count($list->views) > 1 ? [$list->viewName => ['Show', array_map(fn (array $view): string => $view[0], $list->views)]] : [])
<x-filter-drawer :id="$id" :title="$title" :action="route($list->route)" :groups="[]" class="lf-drawer" :hidden-inputs="$list->always">
    <label class="lf-search">
        <x-icon name="search" />
        <input name="{{ $list->searchName }}" type="search" aria-label="Search" maxlength="{{ $maxlength }}" value="{{ $list->value($list->searchName) }}" placeholder="{{ $placeholder }}">
    </label>
    @foreach($list->sections as $heading => [$icon, $fields])
        <details class="lead-filter-block" open>
            <summary>
                <span class="lf-icon"><x-icon :name="$icon" /></span>
                <span>{{ $heading }}</span>
                <span class="lf-count" hidden></span>
                <x-icon name="chevron" class="lf-chevron" />
            </summary>
            <div class="lf-content">
                <div class="lead-filter-grid">
                    @foreach(($loop->first ? $views : []) + $fields as $name => [$label, $choices])
                        <label class="field">{{ $label }}
                            @if(is_array($choices))
                                <select name="{{ $name }}">
                                    @unless(array_key_exists('', $choices))<option value="">All</option>@endunless
                                    @foreach($choices as $value => $choice)<option value="{{ $value }}" @selected($list->value($name) === (string) $value)>{{ $choice }}</option>@endforeach
                                </select>
                            @elseif($choices === 'date')
                                <input type="date" name="{{ $name }}" value="{{ $list->value($name) }}">
                            @else
                                <input type="number" name="{{ $name }}" value="{{ $list->value($name) }}" min="0" step="1" inputmode="numeric" placeholder="₹">
                            @endif
                        </label>
                    @endforeach
                </div>
            </div>
        </details>
    @endforeach
</x-filter-drawer>
