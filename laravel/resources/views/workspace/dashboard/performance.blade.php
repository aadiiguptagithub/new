@use('App\Support\DisplayTime')
@php
    $slot = 240 / count($performance['bars']);
    $width = min(32, $slot * 0.5);
@endphp
<section class="card db-chart-card wd-performance">
    <header class="db-card-head">
        <div><h2>Performance</h2><p class="muted">Quoted value</p></div>
        <x-dashboard.period :period="$period" :query="$query" label="Performance period" />
    </header>
    <div class="db-perf-kpi">
        <strong class="db-perf-amount">₹{{ DisplayTime::formatInr($performance['amount'] / 100) }}</strong>
        <span class="db-perf-delta">{{ $performance['note'] }}</span>
    </div>
    <svg class="db-bars-svg" viewBox="0 0 256 112" role="group" aria-label="Quoted value by part of the period">
        @foreach($performance['bars'] as $bar)
            @php($x = 8 + $loop->index * $slot + ($slot - $width) / 2)
            <g role="img" aria-label="{{ $bar['label'] }}: ₹{{ DisplayTime::formatInr($bar['amount'] / 100) }}">
                <title>{{ $bar['label'] }}: ₹{{ DisplayTime::formatInr($bar['amount'] / 100) }}</title>
                <rect x="{{ round($x - ($slot - $width) / 2, 1) }}" y="0" width="{{ round($slot, 1) }}" height="112" fill="transparent" />
                <rect x="{{ round($x, 1) }}" y="{{ round(88 - $bar['height'], 1) }}" width="{{ round($width, 1) }}" height="{{ $bar['height'] }}" rx="4" class="{{ $bar['amount'] > 0 ? 'wd-bar' : 'wd-bar-empty' }}" />
                <text x="{{ round($x + $width / 2, 1) }}" y="106" text-anchor="middle" class="db-axis-text">{{ $bar['label'] }}</text>
            </g>
        @endforeach
    </svg>
</section>
