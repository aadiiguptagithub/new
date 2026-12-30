<section class="card db-chart-card db-donut-card wd-donut">
    <header class="db-card-head">
        <div><h2>Project Distribution</h2><p class="muted">{{ str_starts_with($distribution['unit'], 'Project') ? 'Share of projects by type.' : 'No project yet: share of enquiries by type.' }}</p></div>
    </header>
    <div class="db-donut-layout">
        <div class="db-donut-wrap">
            <svg class="db-donut-svg" viewBox="0 0 112 112" aria-hidden="true">
                <circle cx="56" cy="56" r="40" class="db-donut-track" />
                @foreach($distribution['segments'] as $part)
                    @if($part['count'] > 0)<circle cx="56" cy="56" r="40" class="db-donut-seg wd-part-{{ $part['tone'] }}" stroke-dasharray="{{ $part['dash'] }}" stroke-dashoffset="{{ $part['offset'] }}" />@endif
                @endforeach
            </svg>
            <div class="db-donut-center"><strong>{{ number_format($distribution['total']) }}</strong><small>{{ $distribution['unit'] }}</small></div>
        </div>
        <ul class="db-donut-legend">
            @foreach($distribution['segments'] as $part)
                <li><span class="db-donut-label"><i class="db-dot wd-part-{{ $part['tone'] }}"></i><span>{{ $part['label'] }}</span></span><strong>{{ $part['percent'] }}%</strong></li>
            @endforeach
        </ul>
    </div>
</section>
