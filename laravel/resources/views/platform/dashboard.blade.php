@use('App\Domain\Entitlements\PlanPrice')
@php
    $greeting = $greeting ?? ('Good morning, '.(trim((string) strtok((string) ($account->name ?? 'Admin'), ' ')) ?: 'Admin'));
    $icons = [
        'Companies' => 'building',
        'Active companies' => 'shield',
        'Current trials' => 'calendar',
        'Periods ending in 7 days' => 'clock',
    ];
    $captions = [
        'Companies' => 'Registered studio workspaces',
        'Active companies' => 'Live active tenants',
        'Current trials' => 'Active trial workspaces',
        'Periods ending in 7 days' => 'Upcoming 7-day renewals window',
    ];
    $pages = [
        'Companies' => route('platform.companies.index'),
        'Active companies' => route('platform.companies.index', ['status' => 'active']),
        'Current trials' => route('platform.subscriptions.index', ['status' => 'trial']),
        // The renewals page needs access to companies; finance staff see the same periods under Subscriptions, nearest end first.
        'Periods ending in 7 days' => $companyAccess ? route('platform.renewals.index') : route('platform.subscriptions.index'),
    ];
    $platformItems = [];
    foreach ($metrics as $label => $number) {
        $platformItems[] = [
            'label' => $label,
            'value' => number_format($number),
            'note' => $captions[$label] ?? 'Platform metric',
            'icon' => $icons[$label] ?? 'chart',
            'href' => $pages[$label] ?? null,
        ];
    }
    $financeKpis = $financeKpis ?? null;
    $financeItems = $financeKpis !== null ? [
        ['label' => 'Monthly recurring revenue', 'value' => '₹'.PlanPrice::formatIndian((int) $financeKpis['mrr_minor']), 'note' => 'Active & grace paid subscriptions (INR)', 'icon' => 'chart'],
        ['label' => 'Collections (last 30 days)', 'value' => '₹'.PlanPrice::formatIndian((int) $financeKpis['received_30d_minor']), 'note' => 'Net settled INR payments after refunds', 'icon' => 'check'],
        ['label' => 'Outstanding balance', 'value' => '₹'.PlanPrice::formatIndian((int) $financeKpis['outstanding_minor']), 'note' => 'All open upgrades & overdue renewals', 'icon' => 'clock'],
        ['label' => 'Payments to verify', 'value' => number_format($financeKpis['pending_payments']), 'note' => 'Bank transfers waiting for your check', 'icon' => 'receipt', 'href' => route('platform.manual-payments.index')],
    ] : [];
    $trendPoints = $trendChart['points'] ?? [];
    $defaultPoint = $trendPoints !== [] ? $trendPoints[count($trendPoints) - 1] : ['full' => \App\Support\DisplayTime::now()->format('M Y'), 'enquiries' => 0, 'conversions' => 0];
    $revenueBars = $revenueBars ?? [];
    $revenueTotalMinor = (int) ($revenueTotalMinor ?? 0);
    $opsTasks = $opsTasks ?? [];
@endphp

@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => 'Platform overview',
    'description' => 'Manage customer workspaces, subscription revenue and platform operations.',
    'hidePageHeading' => true,
])
    {{-- 1. Theme-Adaptive Greeting Hero Banner (Identical to User Panel) --}}
    <section class="db-hero" aria-label="Platform welcome">
        <div class="db-hero-copy">
            <h1 class="db-hero-title">{{ $greeting }}</h1>
            <p class="db-hero-sub">Here’s what’s happening across your SaaS customer workspaces today.</p>
        </div>

        <svg class="db-hero-scene" viewBox="0 0 320 124" aria-hidden="true" focusable="false">
            <g class="db-scene-flutes">
                <rect x="148" y="0" width="128" height="124" rx="4" opacity=".28" />
                <line x1="164" y1="0" x2="164" y2="124" />
                <line x1="180" y1="0" x2="180" y2="124" />
                <line x1="196" y1="0" x2="196" y2="124" />
                <line x1="212" y1="0" x2="212" y2="124" />
                <line x1="228" y1="0" x2="228" y2="124" />
                <line x1="244" y1="0" x2="244" y2="124" />
                <line x1="260" y1="0" x2="260" y2="124" />
            </g>
            <ellipse cx="165" cy="116" rx="112" ry="6" class="db-scene-shadow" />
            <g>
                <rect x="82" y="90" width="4" height="26" rx="2" fill="#cbd5e1" />
                <rect x="108" y="90" width="4" height="26" rx="2" fill="#94a3b8" />
                <ellipse cx="97" cy="89" rx="28" ry="4.5" fill="#fff" stroke="#cbd5e1" stroke-width="1" />
                <rect x="76" y="83" width="20" height="4" rx="1.5" fill="#e2e8f0" />
                <path d="M104 64 C98 50, 90 42, 84 35 M105 64 C104 47, 106 38, 109 28 M106 64 C113 51, 119 43, 125 37" class="db-scene-stems" fill="none" stroke-width="1.5" stroke-linecap="round" />
                <circle cx="84" cy="35" r="2.6" class="db-scene-bloom" />
                <circle cx="91" cy="43" r="2.2" class="db-scene-bloom" />
                <circle cx="109" cy="28" r="2.7" class="db-scene-bloom" />
                <circle cx="106" cy="39" r="2.2" class="db-scene-bloom" />
                <circle cx="125" cy="37" r="2.6" class="db-scene-bloom" />
                <circle cx="118" cy="45" r="2.1" class="db-scene-bloom" />
                <path d="M99 63 h12 l3 16 a6 6 0 0 1 -6 7 h-6 a6 6 0 0 1 -6 -7 z" class="db-scene-vase" />
            </g>
            <g>
                <path d="M148 106 v10 M238 106 v10" stroke="#94a3b8" stroke-width="3" stroke-linecap="round" />
                <rect x="142" y="44" width="102" height="62" rx="28" fill="#f8fafc" stroke="#cbd5e1" stroke-width="1.4" />
                <rect x="155" y="52" width="76" height="42" rx="18" fill="#eef2f6" />
                <path d="M190 54 l25 -5 l6 26 l-26 6 z" rx="5" class="db-scene-pillow" />
                <rect x="154" y="82" width="78" height="18" rx="9" fill="#fff" stroke="#cbd5e1" stroke-width="1.2" />
                <rect x="138" y="66" width="18" height="42" rx="9" fill="#fff" stroke="#cbd5e1" stroke-width="1.2" />
                <rect x="230" y="66" width="18" height="42" rx="9" fill="#f1f5f9" stroke="#cbd5e1" stroke-width="1.2" />
            </g>
        </svg>

        <div class="db-hero-actions">
            @if($companyAccess)
                <a class="button db-hero-secondary" href="{{ route('platform.renewals.index') }}"><x-icon name="calendar" />Renewals &amp; work</a>
            @endif
            @can('manage', App\Domain\Tenancy\Models\Tenant::class)
                <a class="button button-primary" href="{{ route('platform.companies.index', ['add' => 1]) }}"><x-icon name="add" />Add company</a>
            @endcan
        </div>
    </section>

    {{-- 2. Four Wave KPI Cards --}}
    <x-kpi-cards aria-label="Platform totals" :items="$platformItems" />
    @if($financeItems !== [])
        <x-kpi-cards aria-label="Finance KPIs" :items="$financeItems" />
    @endif

    {{-- 3. Analytics Row: Studio Growth Trend + Workspace Status Donut + Revenue Overview --}}
    <section class="db-analytics-grid" aria-label="SaaS analytics">
        <article class="card db-chart-card" data-trend-card>
            <header class="db-card-head">
                <div>
                    <h2>Studio Growth Trend</h2>
                    <p class="muted">New workspaces &amp; subscriptions over 12 months.</p>
                </div>
                <div class="db-legend-inline">
                    <span class="db-legend-item"><i class="db-dot db-dot-primary"></i>Studios</span>
                    <span class="db-legend-item"><i class="db-dot db-dot-secondary"></i>Subscriptions</span>
                </div>
            </header>

            <div class="db-trend-stage">
                <div class="db-trend-tooltip" data-trend-tooltip aria-live="polite">
                    <strong data-trend-month>{{ $defaultPoint['full'] }}</strong>
                    <span><i class="db-dot db-dot-primary"></i>Studios <b data-trend-enq>{{ $defaultPoint['enquiries'] }}</b></span>
                    <span><i class="db-dot db-dot-secondary"></i>Subscriptions <b data-trend-conv>{{ $defaultPoint['conversions'] }}</b></span>
                </div>

                <svg class="db-trend-svg" viewBox="0 0 544 196" role="img" aria-label="12-month studio onboarding and subscription trend">
                    <defs>
                        <linearGradient id="pfEnqGrad" x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" class="db-stop-primary" stop-opacity="0.24" />
                            <stop offset="100%" class="db-stop-primary" stop-opacity="0.01" />
                        </linearGradient>
                        <linearGradient id="pfConvGrad" x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" class="db-stop-secondary" stop-opacity="0.2" />
                            <stop offset="100%" class="db-stop-secondary" stop-opacity="0.01" />
                        </linearGradient>
                    </defs>

                    @foreach(($trendChart['ticks'] ?? [4, 3, 2, 1, 0]) as $tIdx => $tickVal)
                        @php
                            $gy = round(16 + ($tIdx * 37), 1);
                        @endphp
                        <line x1="36" y1="{{ $gy }}" x2="528" y2="{{ $gy }}" class="db-grid-line" />
                        <text x="26" y="{{ $gy + 4 }}" text-anchor="end" class="db-axis-text">{{ $tickVal }}</text>
                    @endforeach

                    @if(! empty($trendChart['enquiries_area']))
                        <path d="{{ $trendChart['enquiries_area'] }}" fill="url(#pfEnqGrad)" />
                        <path d="{{ $trendChart['conversions_area'] }}" fill="url(#pfConvGrad)" />
                        <path d="{{ $trendChart['enquiries_line'] }}" class="db-line-primary" fill="none" />
                        <path d="{{ $trendChart['conversions_line'] }}" class="db-line-secondary" fill="none" />
                    @endif

                    @foreach($trendPoints as $pIdx => $pt)
                        <g
                            class="db-trend-node {{ $pIdx === count($trendPoints) - 1 ? 'is-selected' : '' }}"
                            tabindex="0"
                            data-trend-point
                            data-month="{{ $pt['full'] }}"
                            data-enquiries="{{ $pt['enquiries'] }}"
                            data-conversions="{{ $pt['conversions'] }}"
                            aria-label="{{ $pt['full'] }}: {{ $pt['enquiries'] }} studios, {{ $pt['conversions'] }} subscriptions"
                        >
                            <line x1="{{ $pt['x'] }}" y1="16" x2="{{ $pt['x'] }}" y2="164" class="db-hover-guide" />
                            <rect x="{{ $pt['x'] - 18 }}" y="12" width="36" height="168" fill="transparent" />
                            <circle cx="{{ $pt['x'] }}" cy="{{ $pt['ey'] }}" r="4" class="db-point-primary" />
                            <circle cx="{{ $pt['x'] }}" cy="{{ $pt['cy'] }}" r="3.8" class="db-point-secondary" />
                            <text x="{{ $pt['x'] }}" y="184" text-anchor="middle" class="db-axis-text">{{ $pt['short'] }}</text>
                        </g>
                    @endforeach
                </svg>
            </div>
        </article>

        <article class="card db-chart-card db-donut-card">
            <header class="db-card-head">
                <div>
                    <h2>Workspace Distribution</h2>
                    <p class="muted">Share of customer workspaces by status.</p>
                </div>
            </header>

            <div class="db-donut-layout">
                <div class="db-donut-wrap">
                    <svg class="db-donut-svg" viewBox="0 0 112 112" aria-hidden="true">
                        <circle cx="56" cy="56" r="40" class="db-donut-track" />
                        @foreach(($distribution['segments'] ?? []) as $seg)
                            @if($seg['pct'] > 0)
                                <circle
                                    cx="56"
                                    cy="56"
                                    r="40"
                                    class="db-donut-seg db-donut-seg-{{ $seg['tone'] }}"
                                    stroke-dasharray="{{ $seg['dasharray'] }}"
                                    stroke-dashoffset="{{ $seg['dashoffset'] }}"
                                />
                            @endif
                        @endforeach
                    </svg>
                    <div class="db-donut-center">
                        <strong>{{ $distribution['total'] ?? 0 }}</strong>
                        <small>{{ $distribution['unit'] ?? 'Studios' }}</small>
                    </div>
                </div>

                <ul class="db-donut-legend">
                    @foreach(($distribution['segments'] ?? []) as $seg)
                        <li>
                            <span class="db-donut-label">
                                <i class="db-dot db-donut-dot-{{ $seg['tone'] }}"></i>
                                <span>{{ $seg['label'] }}</span>
                            </span>
                            <strong>{{ $seg['pct'] }}%</strong>
                        </li>
                    @endforeach
                </ul>
            </div>
        </article>

        @if($revenue !== null)
            <article class="card db-chart-card">
                <header class="db-card-head db-perf-head">
                    <div class="db-perf-title">
                        <span class="db-perf-badge" aria-hidden="true"><x-icon name="chart" /></span>
                        <div>
                            <h2>Revenue overview <small class="muted db-perf-period-sub">(6 Months)</small></h2>
                        </div>
                    </div>
                </header>

                <div class="db-perf-kpi">
                    <strong class="db-perf-amount">₹{{ PlanPrice::formatIndian($revenueTotalMinor) }}</strong>
                    <span class="db-perf-delta">Recorded INR SaaS payments</span>
                </div>

                @php
                    $barCount = max(1, count($revenueBars));
                    $slotW = 240 / $barCount;
                @endphp
                <svg class="db-bars-svg" viewBox="0 0 256 126" role="img" aria-label="Recorded monthly SaaS payments in INR">
                    <defs>
                        <linearGradient id="pfRevBarGrad" x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" class="db-stop-primary" stop-opacity="0.92" />
                            <stop offset="100%" class="db-stop-primary" stop-opacity="0.28" />
                        </linearGradient>
                    </defs>
                    @foreach($revenueBars as $bIdx => $bar)
                        @php
                            $barW = min(28, round($slotW * 0.62, 1));
                            $bx = round(8 + ($bIdx * $slotW) + (($slotW - $barW) / 2), 1);
                            $bh = round(($bar['height_pct'] / 100) * 86, 1);
                            $by = round(98 - $bh, 1);
                        @endphp
                        <g>
                            <rect x="{{ $bx }}" y="{{ $by }}" width="{{ $barW }}" height="{{ $bh }}" rx="7" fill="url(#pfRevBarGrad)" />
                            <text x="{{ round($bx + ($barW / 2), 1) }}" y="116" text-anchor="middle" class="db-axis-text">{{ $bar['label'] }}</text>
                        </g>
                    @endforeach
                </svg>

                <details class="platform-revenue-values">
                    <summary>View monthly amounts</summary>
                    <table id="revenue-amounts">
                        <thead><tr><th scope="col">Month</th><th scope="col">Recorded payments</th></tr></thead>
                        <tbody>
                            @foreach($revenue as $month => $amount)
                                <tr data-revenue-amount="{{ $amount }}"><th scope="row">{{ $month }}</th><td>₹{{ PlanPrice::formatIndian($amount) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </details>
            </article>
        @else
            <article class="card db-chart-card">
                <header class="db-card-head">
                    <div class="db-perf-title">
                        <span class="db-perf-badge" aria-hidden="true"><x-icon name="shield" /></span>
                        <div>
                            <h2>Platform health</h2>
                            <p class="muted">Authorized workspace overview.</p>
                        </div>
                    </div>
                </header>
                <div class="db-perf-kpi">
                    <strong class="db-perf-amount">{{ number_format((int) ($metrics['Active companies'] ?? 0)) }}</strong>
                    <span class="db-perf-delta">Live active customer studios</span>
                </div>
                <p class="muted">Finance revenue charts are restricted to platform finance roles.</p>
            </article>
        @endif
    </section>

    {{-- 4. Bottom Action Grid: Customer Workspaces + Operations & Activity --}}
    <section class="db-bottom-grid" aria-label="Recent studios and platform operations">
        @if($recentCompanies !== null)
            <x-card title="Customer workspaces" description="Recently onboarded studios and active subscription plans." class="client-directory db-recent-card">
                <x-slot:actions>
                    <a class="button" href="{{ route('platform.companies.index') }}">All companies <x-icon name="forward" /></a>
                </x-slot:actions>
                @include('platform.companies.directory-table', [
                    'companies' => $recentCompanies,
                    'tableLabel' => 'Recently onboarded companies',
                    'emptyMessage' => 'Add a company to get started.',
                ])
                <footer class="table-footer muted">{{ $recentCompanies->count() }} {{ Str::plural('record', $recentCompanies->count()) }}</footer>
            </x-card>
        @endif

        <article class="card db-tasks-card">
            <header class="db-card-head">
                <div class="db-tasks-heading">
                    <span class="db-tasks-icon" aria-hidden="true"><x-icon name="check" /></span>
                    <h2>Platform Operations</h2>
                </div>
                @if($activity !== null)
                    <a class="db-view-link" href="{{ route('platform.audit.index') }}">View logs <x-icon name="forward" class="icon-inline" /></a>
                @endif
            </header>

            <ul class="db-task-list">
                @foreach($opsTasks as $taskItem)
                    <li>
                        <a href="{{ $taskItem['href'] }}" class="db-task-row {{ $taskItem['done'] ? 'is-done' : '' }}">
                            <span class="db-task-check {{ $taskItem['done'] ? 'is-checked' : '' }}" aria-hidden="true">
                                @if($taskItem['done'])
                                    <x-icon name="check" />
                                @endif
                            </span>
                            <span class="db-task-label">{{ $taskItem['label'] }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>

            @if($activity !== null && $activity->isNotEmpty())
                <div class="platform-activity-mini">
                    <p class="muted platform-activity-heading">Recent platform activity</p>
                    @foreach($activity->take(4) as $event)
                        <div class="smtp-setting-row">
                            <strong>{{ \App\Support\AuditLabel::for($event->action) }}</strong>
                            <time class="muted" datetime="{{ $event->created_at }}">{{ \App\Support\DisplayTime::format($event->created_at, 'd M, g:i a') }}</time>
                        </div>
                    @endforeach
                </div>
            @endif
        </article>
    </section>
@endcomponent
