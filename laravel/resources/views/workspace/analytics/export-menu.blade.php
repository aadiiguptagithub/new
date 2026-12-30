@unless($demo ?? false)
@php($menuId = 'analytics-export-'.\Illuminate\Support\Str::slug($exportLabel ?? 'main'))
<div class="analytics-export">
    <button type="button" class="button" popovertarget="{{ $menuId }}"><x-icon name="download" />{{ $exportLabel ?? 'Export' }}<x-icon name="chevron" /></button>
    <div id="{{ $menuId }}" class="analytics-export-options" popover aria-label="Export options">
        @foreach(['filtered' => 'Filtered file', 'complete' => 'Complete file'] as $mode => $label)
            <div class="analytics-export-group">
                <strong>{{ $label }}</strong>
                <small class="muted">{{ $mode === 'filtered' ? 'Current date range and filters' : ('All dates in '.($team ? 'Team' : 'My').' scope') }}</small>
                <div class="analytics-controls">
                    @foreach(($exportFormats ?? ['xlsx' => 'Excel', 'csv' => 'CSV']) as $format => $formatLabel)
                        <a class="analytics-chip" aria-label="{{ $label }} ({{ $formatLabel }})" href="{{ $link(['export' => $format, 'export_scope' => $mode, 'section' => $exportSection ?? null]) }}">{{ $formatLabel }}</a>
                    @endforeach
                </div>
            </div>
        @endforeach
    </div>
</div>

@endunless
