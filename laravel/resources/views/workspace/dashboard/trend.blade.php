@php($latest = $trend['points'][11])
<section class="card db-chart-card wd-trend" data-trend-card>
    <header class="db-card-head">
        <div><h2>Enquiry Trend</h2><p class="muted">Enquiries received and converted over 12 months.</p></div>
        <div class="db-legend-inline">
            <span class="db-legend-item"><i class="db-dot db-dot-primary"></i>Enquiries</span>
            <span class="db-legend-item"><i class="db-dot wd-dot-second"></i>Conversions</span>
        </div>
    </header>
    <p class="wd-readout" data-trend-tooltip aria-live="polite">
        <strong data-trend-month>{{ $latest['full'] }}</strong> · Enquiries <b data-trend-enq>{{ $latest['enquiries'] }}</b> · Conversions <b data-trend-conv>{{ $latest['conversions'] }}</b>
    </p>
    <svg class="db-trend-svg" viewBox="0 0 544 192" role="group" aria-label="Enquiries and conversions of the last 12 months">
        <defs>
            <linearGradient id="wdTrend" x1="0" y1="0" x2="0" y2="1">
                <stop offset="0%" class="db-stop-primary" stop-opacity="0.24" />
                <stop offset="100%" class="db-stop-primary" stop-opacity="0.02" />
            </linearGradient>
        </defs>
        @foreach($trend['ticks'] as $row => $tick)
            <line x1="40" y1="{{ 16 + $row * 37 }}" x2="524" y2="{{ 16 + $row * 37 }}" class="db-grid-line" />
            <text x="30" y="{{ 20 + $row * 37 }}" text-anchor="end" class="db-axis-text">{{ $tick }}</text>
        @endforeach
        <path d="{{ $trend['area'] }}" fill="url(#wdTrend)" />
        <path d="{{ $trend['enquiries'] }}" class="db-line-primary" fill="none" />
        <path d="{{ $trend['conversions'] }}" class="wd-line-second" fill="none" />
        @foreach($trend['points'] as $point)
            <g class="db-trend-node {{ $loop->last ? 'is-selected' : '' }}" tabindex="0" role="img" data-trend-point data-month="{{ $point['full'] }}" data-enquiries="{{ $point['enquiries'] }}" data-conversions="{{ $point['conversions'] }}"
                aria-label="{{ $point['full'] }}: {{ $point['enquiries'] }} enquiries, {{ $point['conversions'] }} conversions">
                <line x1="{{ $point['x'] }}" y1="16" x2="{{ $point['x'] }}" y2="164" class="db-hover-guide" />
                <rect x="{{ $point['x'] - 22 }}" y="8" width="44" height="180" fill="transparent" />
                <circle cx="{{ $point['x'] }}" cy="{{ $point['ey'] }}" r="4.5" class="db-point-primary" />
                <circle cx="{{ $point['x'] }}" cy="{{ $point['cy'] }}" r="4.5" class="wd-point-second" />
                <text x="{{ $point['x'] }}" y="184" text-anchor="middle" class="db-axis-text">{{ $point['short'] }}</text>
            </g>
        @endforeach
    </svg>
</section>
