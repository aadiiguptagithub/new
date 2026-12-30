@use('App\Domain\Crm\LeadSource')
@use('App\Domain\Entitlements\PlanPrice')
@use('App\Http\Controllers\Workspace\AnalyticsController')
@use('Carbon\CarbonImmutable')
@use('Illuminate\Support\Number')
@php
    $demo = $demo ?? false;
    $countNumber = fn ($value) => Number::format((int) $value, locale: 'en_IN');
    $link = fn (array $changes = []) => route('workspace.analytics.index', array_filter(array_replace($filters, $changes), fn ($value) => filled($value)));
    $headingLabel = ($demo || $team) ? $workspace : ($account->name ?? 'My reports');
    $heading = $headingLabel.' · '.($from ? $from->format('d M Y').' – '.$to->format('d M Y') : 'All time').' · Asia/Kolkata';
    $tabs = ['executive' => 'Executive', 'calls' => 'Calls', 'whatsapp' => 'WhatsApp', 'team' => $team ? 'Team & Live' : 'My live queue', 'export' => 'Exports'];
    if ($demo) unset($tabs['export']);
    $archived = (int) ($totals->archived ?? 0);
    $open = (int) $totals->total - (int) $totals->won - (int) $totals->closed - $archived;
    $share = fn ($count, $total) => $total > 0 ? number_format(100 * $count / $total, 1).'%' : '0%';
    $dimensions = ['property_type' => 'Property type', 'service' => 'Service / product', 'city' => 'City'];
    $dimension = $filters['dimension'] ?? 'property_type';
    $columns = $filters['columns'] ?? 'stage';
    $matrixLabel = $dimensions[$dimension].' × '.ucfirst($columns);
    $matrixStages = $matrix->pluck('stage')->unique();
    $matrixRows = $matrix->groupBy('property');
    $money = fn ($minor) => '₹'.PlanPrice::formatIndian((int) $minor);
    $measure = $filters['measure'] ?? 'leads';
    $matrixValue = fn ($value) => $measure === 'value' ? $money($value) : $countNumber($value);
    $maxMatrix = max(1, (int) $matrix->max('total'));
    $series = ['leads' => 'Leads', 'won' => 'Booked', 'closed' => 'Closed', 'calls' => 'Calls', 'whatsapp' => 'WhatsApp notes'];
    $activeSeries = $filters['series'] ?? 'leads';
    $outreachMode = $filters['outreach_mode'] ?? 'priority';
    $dateHeads = ['leads' => ['Leads created', 'Leads'], 'won' => ['Booked from cohort', 'Booked'], 'closed' => ['Closed without booking', 'Closed'], 'calls' => ['Calls logged', 'Calls'], 'whatsapp' => ['WhatsApp notes', 'Notes']];
    // The chart takes the first part as its label; the table shows both.
    $bucketLabel = fn (CarbonImmutable $day) => match ($filters['grain']) {
        'week' => [$day->format('d M'), ' – '.$day->addDays(6)->format('d M Y')],
        'month' => [$day->format('M Y'), ''],
        default => [$day->format('d M'), $day->format(' Y')],
    };
@endphp

@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Reports & Analytics', 'description' => $heading])
    @slot('pageActions')
        <div class="analytics-controls">
            <a class="button" data-panel-refresh href="{{ $link() }}"><x-icon name="refresh" />Refresh</a>
            @if($demo)
                <a class="button" href="{{ route('workspace.analytics.index', ['demo' => 1, 'period' => '30d']) }}">Reset demo</a>
                <a class="button" href="{{ route('workspace.analytics.index') }}">Back to live reports</a>
            @elseif(app()->isLocal() && $teamAllowed)
                <a class="button" href="{{ route('workspace.analytics.index', ['demo' => 1, 'period' => '30d']) }}"><x-icon name="eye" />Preview large data</a>
            @endif
            @include('workspace.analytics.export-menu')
        </div>
    @endslot

    @if($demo)
        <p class="notice">Synthetic data preview for 50 lakh leads. Preview figures are separate from live CRM reports.</p>
    @endif
    <section class="card analytics-toolbar" aria-label="Report controls">
        <div class="analytics-controls">
            <nav class="analytics-controls" aria-label="Date range">
                @foreach(AnalyticsController::PERIODS as $key => $label)
                    @if($key === 'custom')
                        @unless($demo)<x-button type="button" data-dialog-open="analytics-filters" data-analytics-custom><x-icon name="calendar" />Custom dates</x-button>@endunless
                    @else
                        <a class="analytics-chip" data-report-choice @if($filters['period'] === $key) aria-current="true" @endif href="{{ $link(['period' => $key, 'from' => null, 'to' => null]) }}">{{ $label }}</a>
                    @endif
                @endforeach
            </nav>
            @unless($demo)
            <div class="analytics-controls">
                @if($teamAllowed)
                    <a class="analytics-chip" data-report-choice @if($team) aria-current="true" @endif href="{{ $link(['scope' => 'team']) }}">All reports</a>
                    <a class="analytics-chip" data-report-choice @if(! $team) aria-current="true" @endif href="{{ $link(['scope' => 'mine', 'user' => null, 'role' => null, 'member_status' => null]) }}">My reports</a>
                @else
                    <span class="muted">My reports</span>
                @endif
                <x-button type="button" data-dialog-open="analytics-filters"><x-icon name="filter" />Filters</x-button>
                <x-button type="button" data-dialog-open="analytics-filters" data-analytics-rule><x-icon name="add" />Filter rule</x-button>
                <form data-panel-mutation method="post" action="{{ route('workspace.analytics.default') }}">
                    @csrf
                    @foreach($filters as $key => $value)@if(filled($value))<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif @endforeach
                    <x-button>Save default</x-button>
                </form>
            </div>
            @endunless
        </div>
        <nav class="analytics-controls analytics-tabs" aria-label="Report sections">
            @foreach($tabs as $key => $label)
                <a class="analytics-chip" data-report-choice @if($filters['view'] === $key) aria-current="page" @endif href="{{ $link(['view' => $key]) }}">{{ $label }}</a>
            @endforeach
        </nav>
    </section>

    @if($filters['view'] === 'executive')
        <nav class="analytics-controls" aria-label="Jump to report section">
            @foreach(['kpis' => 'KPIs', 'stage' => 'Stage & source', 'funnel' => 'Funnel', 'dates' => 'By date', 'users' => 'By user', 'live' => 'Live follow-ups', 'fields' => 'Intake fields & matrix'] as $anchor => $label)
                <a class="analytics-chip" href="#analytics-{{ $anchor }}">{{ $label }}</a>
            @endforeach
        </nav>
        <div id="analytics-kpis" class="analytics-kpi-section">

        <x-kpi-cards aria-label="Lead, booking and outreach KPIs" :items="[
            ['label' => 'Total leads', 'value' => $countNumber($totals->total), 'note' => $countNumber($open).' open in this cohort', 'icon' => 'users'],
            ['label' => 'New stage', 'value' => $countNumber($totals->new_count ?? 0), 'note' => 'Current stage', 'icon' => 'add'],
            ['label' => 'Booked', 'value' => $countNumber($totals->won ?? 0), 'note' => $share($totals->won, $totals->total).' of leads created', 'icon' => 'check'],
            ['label' => 'Closed without booking', 'value' => $countNumber($totals->closed ?? 0), 'note' => 'Current closed stage without a booking', 'icon' => 'archive'],
            ['label' => 'Quoted pipeline value', 'value' => $money($totals->pipeline_minor), 'note' => 'Latest unexpired sent quotation per open lead', 'icon' => 'chart'],
            ['label' => 'Accepted pending conversion', 'value' => $money($totals->pending_minor ?? 0), 'note' => 'Approved quotations awaiting confirmed projects', 'icon' => 'file'],
            ['label' => 'Booked value', 'value' => '₹'.PlanPrice::formatIndian((int) $totals->booked_minor), 'note' => 'Confirmed conversion value through the selected dates', 'icon' => 'chart'],
            ['label' => 'Calls logged', 'value' => $countNumber($callTotals->total), 'note' => $share($callTotals->connected, $callTotals->total).' connected', 'icon' => 'phone'],
            ['label' => 'Site visits done', 'value' => $countNumber($milestones->visited ?? 0), 'note' => $share($milestones->visited ?? 0, $totals->total).' of leads created', 'icon' => 'pin'],
            ['label' => 'Quotations sent', 'value' => $countNumber($milestones->proposal ?? 0), 'note' => 'Leads that got a quotation', 'icon' => 'receipt'],
            ['label' => 'Unanswered calls', 'value' => $countNumber($callTotals->unanswered ?? 0), 'note' => 'No answer or busy', 'icon' => 'clock'],
            ['label' => 'WhatsApp notes', 'value' => $countNumber($whatsappCount), 'note' => 'Logged conversations', 'icon' => 'whatsapp'],
        ]" />
        </div>
        <div id="analytics-stage" class="analytics-panels">
            <x-card data-analytics-chart="stage" title="Pipeline breakdown">
                <x-slot:actions>
                    <nav class="analytics-controls" aria-label="Pipeline breakdown">
                        @foreach(['stage' => 'Stage', 'outcome' => 'Outcome', 'status' => 'Status'] as $key => $label)
                            <a class="analytics-chip" data-report-choice @if(($filters['stage_mode'] ?? 'stage') === $key) aria-current="true" @endif href="{{ $link(['stage_mode' => $key]) }}">{{ $label }}</a>
                        @endforeach
                    </nav>
                </x-slot:actions>
                <div class="analytics-chart" hidden><canvas data-analytics-series="Leads" aria-label="Lead counts by pipeline group" role="img"></canvas></div>
                <ul class="analytics-bars analytics-chart-key">
                    @if(($filters['stage_mode'] ?? '') === 'outcome')
                        @foreach(['Booked' => $totals->won, 'Closed without booking' => $totals->closed, 'Archived' => $archived, 'Open' => $open] as $label => $count)
                            <li data-analytics-count="{{ (int) $count }}"><span data-analytics-label>{{ $label }}</span><meter min="0" max="{{ max(1, $totals->total) }}" value="{{ (int) $count }}" aria-label="{{ $label }}"></meter><strong>{{ $countNumber($count) }}</strong></li>
                        @endforeach
                    @elseif(($filters['stage_mode'] ?? '') === 'status')
                        @foreach(['New' => $totals->new_count, 'Qualified' => $totals->qualified, 'Other open' => max(0, $open - $totals->new_count - $totals->qualified), 'Closed' => $totals->closed + $totals->won, 'Archived' => $archived] as $label => $count)
                            <li data-analytics-count="{{ (int) $count }}"><span data-analytics-label>{{ $label }}</span><meter min="0" max="{{ max(1, $totals->total) }}" value="{{ (int) $count }}" aria-label="{{ $label }}"></meter><strong>{{ $countNumber($count) }}</strong></li>
                        @endforeach
                    @else
                        @forelse($stage as $row)
                            <li data-analytics-count="{{ $row->total }}">@if($row->key)<a data-analytics-label href="{{ $link(['stage' => $row->key]) }}">{{ $row->label ?? 'Unspecified' }}</a>@else<span data-analytics-label>{{ $row->label ?? 'Unspecified' }}</span>@endif<meter min="0" max="{{ max(1, $totals->total) }}" value="{{ $row->total }}" aria-label="{{ $row->label }}"></meter><strong>{{ $countNumber($row->total) }}</strong></li>
                        @empty<li>No matching leads.</li>@endforelse
                    @endif
                </ul>
            </x-card>
            <x-card title="Leads by source">
                <ul class="analytics-bars">
                @forelse($source as $row)
                    <li><a href="{{ $link(['source' => $row->key]) }}">{{ LeadSource::tryFrom((string) $row->key)?->label() ?? 'Unknown' }}</a><meter min="0" max="{{ max(1, $totals->total) }}" value="{{ $row->total }}" aria-label="Source share"></meter><strong>{{ $countNumber($row->total) }}</strong></li>
                @empty<li>No matching sources.</li>@endforelse
                </ul>
            </x-card>
            <x-card title="By property type">
                <ul class="analytics-bars">
                @forelse($property as $row)
                    <li>
                        @if($row->label === 'None')<span>None recorded</span>@else<a href="{{ $link(['property' => $row->label]) }}">{{ $row->label }}</a>@endif
                        <meter min="0" max="{{ max(1, $totals->total) }}" value="{{ $row->total }}" aria-label="Property type share"></meter><strong>{{ $countNumber($row->total) }}</strong>
                    </li>
                @empty<li>No matching property data.</li>@endforelse
                </ul>
            </x-card>
            <x-card title="Follow-up priority & call outcomes">
                <x-slot:actions>
                    <nav class="analytics-controls" aria-label="Outreach breakdown">
                        @foreach(['priority' => 'Task priority', 'outcomes' => 'Call outcomes'] as $key => $label)
                            <a class="analytics-chip" data-report-choice @if($outreachMode === $key) aria-current="true" @endif href="{{ $link(['outreach_mode' => $key]) }}">{{ $label }}</a>
                        @endforeach
                    </nav>
                </x-slot:actions>
                @php($breakdown = $outreachMode === 'priority' ? $priorities : $outcomes)
                <ul class="analytics-bars">
                    @forelse($breakdown as $row)
                        <li><span>{{ \Illuminate\Support\Str::headline($row->label) }}</span><meter min="0" max="{{ max(1, $breakdown->sum('total')) }}" value="{{ $row->total }}" aria-label="Count"></meter><strong>{{ $countNumber($row->total) }}</strong></li>
                    @empty<li>No matching activity.</li>@endforelse
                </ul>
            </x-card>
        </div>
        <x-card id="analytics-funnel" title="Lead conversion funnel" description="Milestones through the selected end date for leads created in the period. Stage, owner and archive labels reflect current CRM records.">
                <ul class="analytics-bars">
                    @foreach(['Created' => $totals->total, 'Connected call' => (int) $milestones->contacted, 'Currently qualified' => (int) $totals->qualified, 'Completed site visit' => (int) $milestones->visited, 'Quotation sent' => (int) $milestones->proposal, 'Booked' => (int) $totals->won] as $label => $count)
                        <li><span>{{ $label }}</span><meter min="0" max="{{ max(1, $totals->total) }}" value="{{ $count }}" aria-label="{{ $label }}"></meter><strong>{{ $countNumber($count) }}</strong></li>
                    @endforeach
                </ul>
            
        <div class="analytics-exits">
            <strong>Pipeline exits and idle leads</strong>
            <span>Closed without booking <b>{{ $countNumber($totals->closed) }}</b></span>
            <span>No calls logged <b>{{ $countNumber($milestones->untouched) }}</b></span>
            <span>Booking rate <b>{{ $share($totals->won, $totals->total) }}</b></span>
        </div>
    </x-card>
        <x-card data-analytics-chart="timeline" id="analytics-dates" title="By date" description="Leads by the date they came in, calls and notes by the date they were logged.">
            <x-slot:titleBadge><x-info-tip text="Lead counts use creation dates. Logged outreach uses activity dates. Future schedules are available in Follow-ups. Shows the latest 366 date buckets. Filtered exports include the full date range." /></x-slot:titleBadge>
            <x-slot:actions>
                <nav class="analytics-controls" aria-label="Date grouping">
                    @foreach(['day' => 'Day', 'week' => 'Week', 'month' => 'Month'] as $key => $label)
                        <a class="analytics-chip" data-report-choice @if($filters['grain'] === $key) aria-current="true" @endif href="{{ $link(['grain' => $key]) }}">{{ $label }}</a>
                    @endforeach
                    @include('workspace.analytics.export-menu', ['exportSection' => 'date', 'exportLabel' => 'Export date'])
                </nav>
            </x-slot:actions>
            @if(count($daily))
                <nav class="analytics-controls" aria-label="Chart metric">
                    @foreach($series as $key => $label)
                        <a class="analytics-chip" data-report-choice @if($activeSeries === $key) aria-current="true" @endif href="{{ $link(['series' => $key]) }}">{{ $label }}</a>
                    @endforeach
                </nav>
                <div class="analytics-chart" hidden>
                    <canvas data-analytics-series="{{ $series[$activeSeries] }}" aria-label="{{ $series[$activeSeries] }} trend" role="img"></canvas>
                </div>
            @endif
            <div class="table-scroll analytics-date-table" role="region" aria-label="Figures by date" tabindex="0"><table class="directory-table table-compact">
                <thead><tr><th scope="col">Date</th>@foreach($dateHeads as [$long, $short])<th scope="col"><span class="head-long">{{ $long }}</span><span class="head-short" aria-hidden="true">{{ $short }}</span></th>@endforeach</tr></thead>
                <tbody>@forelse($daily as $key => $row)
                    @php($day = CarbonImmutable::parse($key))
                    @php([$chartLabel, $rest] = $bucketLabel($day))
                    <tr data-analytics-count="{{ $row[$activeSeries] }}"><th scope="row"><span data-analytics-label>{{ $chartLabel }}</span><span class="date-year">{{ $rest }}</span>@if($filters['grain'] === 'day') <small>{{ $day->format('D') }}</small>@endif</th>@foreach($row as $value)<td @class(['is-zero' => (int) $value === 0])>{{ $countNumber($value) }}</td>@endforeach</tr>
                @empty<tr><td colspan="6">No activity in this period.</td></tr>@endforelse</tbody>
                <tfoot><tr><th scope="row">Displayed total</th>@foreach(array_keys($series) as $key)<td>{{ $countNumber(array_sum(array_column($daily, $key))) }}</td>@endforeach</tr></tfoot>
            </table></div>
        </x-card>
        @include('workspace.analytics.team')
        <x-card id="analytics-fields" :title="'Leads by '.$dimensions[$dimension]" description="Shows the top 50 intake values in the selected cohort. Export includes the full set.">
            <x-slot:actions>@include('workspace.analytics.export-menu', ['exportSection' => 'fields', 'exportLabel' => 'Export fields'])</x-slot:actions>
            <div class="table-scroll" tabindex="0"><table class="directory-table">
                <thead><tr><th>Value</th><th>Leads</th><th>Booked</th><th>Closed</th><th>Booked value</th></tr></thead>
                <tbody>@forelse($fieldBreakdown as $row)
                    <tr><th scope="row">{{ $row->label }}</th><td>{{ $countNumber($row->total) }}</td><td>{{ $countNumber($row->won) }}</td><td>{{ $countNumber($row->closed) }}</td><td>{{ $money($row->value) }}</td></tr>
                @empty<tr><td colspan="5">No matching intake data.</td></tr>@endforelse</tbody>
            </table></div>
        </x-card>
        <x-card :title="$matrixLabel" description="Shows up to 250 combinations. Totals below cover displayed combinations. Export includes the full set.">
            <x-slot:actions>
                <nav class="analytics-controls" aria-label="Matrix dimensions">
                    @foreach($dimensions as $key => $label)
                        <a class="analytics-chip" data-report-choice @if($dimension === $key) aria-current="true" @endif href="{{ $link(['dimension' => $key]) }}">{{ $label }}</a>
                    @endforeach
                    @foreach(['stage' => 'By stage', 'source' => 'By source'] as $key => $label)
                        <a class="analytics-chip" data-report-choice @if($columns === $key) aria-current="true" @endif href="{{ $link(['columns' => $key]) }}">{{ $label }}</a>
                    @endforeach
                    @foreach(['leads' => 'Leads', 'won' => 'Booked', 'closed' => 'Closed', 'value' => 'Booked value'] as $key => $label)
                        <a class="analytics-chip" data-report-choice @if($measure === $key) aria-current="true" @endif href="{{ $link(['measure' => $key]) }}">{{ $label }}</a>
                    @endforeach
                    @include('workspace.analytics.export-menu', ['exportSection' => 'matrix', 'exportLabel' => 'Export matrix'])
                    @unless($demo)
                    <form data-panel-mutation method="post" action="{{ route('workspace.analytics.default') }}">@csrf
                        @foreach($filters as $key => $value)@if(filled($value))<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif @endforeach
                        <x-button>Pin as default</x-button>
                    </form>
                    @endunless
                </nav>
            </x-slot:actions>
            <div class="table-scroll" tabindex="0"><table class="directory-table">
                <thead><tr><th>{{ $dimensions[$dimension] }}</th>@foreach($matrixStages as $label)<th>{{ $columns === 'source' ? (LeadSource::tryFrom((string) $label)?->label() ?? 'Unknown') : ($label ?: 'Unspecified') }}</th>@endforeach<th>Total</th></tr></thead>
                <tbody>@forelse($matrixRows as $label => $rows)
                    @php($counts = $rows->keyBy('stage'))
                    <tr><th scope="row">{{ $label }}</th>@foreach($matrixStages as $name)<td @class(['analytics-cell-strong' => ($counts->get($name)?->total ?? 0) / $maxMatrix >= 0.5])>{{ $matrixValue($counts->get($name)?->total ?? 0) }}</td>@endforeach<td>{{ $matrixValue($rows->sum('total')) }}</td></tr>
                @empty<tr><td>No matching combinations.</td></tr>@endforelse</tbody>
                <tfoot><tr><th scope="row">Column total</th>@foreach($matrixStages as $name)<td>{{ $matrixValue($matrix->where('stage', $name)->sum('total')) }}</td>@endforeach<td>{{ $matrixValue($matrix->sum('total')) }}</td></tr></tfoot>
            </table></div>
        </x-card>
    @elseif($filters['view'] === 'calls')
        @include('workspace.analytics.outreach-kpis')
        <x-card title="Call outcomes">
            <ul class="analytics-bars">
                @forelse($outcomes as $row)
                    <li><span>{{ \Illuminate\Support\Str::headline($row->label) }}</span><meter min="0" max="{{ max(1, $callTotals->total) }}" value="{{ $row->total }}" aria-label="Outcome share"></meter><strong>{{ $countNumber($row->total) }}</strong></li>
                @empty<li>No calls logged in this period.</li>@endforelse
            </ul>
        </x-card>
        <x-card title="Calls by user">
            <div class="table-scroll" tabindex="0"><table class="directory-table">
                <thead><tr><th>Caller</th><th>Calls</th><th>Connected</th><th>Connection rate</th></tr></thead>
                <tbody>@forelse($callsByUser as $row)
                    <tr><th scope="row">{{ $row->name ?? 'Unknown caller' }}</th><td>{{ $countNumber($row->total) }}</td><td>{{ $countNumber($row->connected) }}</td><td>{{ $share($row->connected, $row->total) }}</td></tr>
                @empty<tr><td colspan="4">No matching call records.</td></tr>@endforelse</tbody>
            </table></div>
        </x-card>
    @elseif($filters['view'] === 'whatsapp')
        <x-card title="WhatsApp">
            <p>Conversations logged in the CRM <strong>{{ $countNumber($whatsappCount) }}</strong></p>
            <p class="muted">Delivery and reply tracking requires connected WhatsApp message data.</p>
        </x-card>
    @elseif($filters['view'] === 'team')
        @include('workspace.analytics.team')
    @else
        <x-card title="Export report" description="Includes the selected scope, lead totals, outreach totals, activity by date and the assigned-user summary.">
            <div class="analytics-controls">@include('workspace.analytics.export-menu', ['exportLabel' => 'Download report'])</div>
        </x-card>
    @endif

    @unless($demo)
    <x-drawer id="analytics-filters" title="Report filters" :initial-open="$errors->any()">
        <form id="analytics-filter-form" method="get" data-panel-fresh action="{{ route('workspace.analytics.index') }}" class="analytics-filter-grid">
            <input type="hidden" name="scope" value="{{ $filters['scope'] }}">
            <input type="hidden" name="view" value="{{ $filters['view'] }}">
            <input type="hidden" name="grain" value="{{ $filters['grain'] }}">
            <label class="field">Period<select name="period">
                @foreach(AnalyticsController::PERIODS as $key => $label)<option value="{{ $key }}" @selected(old('period', $filters['period']) === $key)>{{ $label }}</option>@endforeach
            </select></label>
            <x-input name="from" type="date" label="From (custom dates)" :value="$filters['from'] ?? $from?->toDateString() ?? ''" />
            <x-input name="to" type="date" label="To (custom dates)" :value="$filters['to'] ?? $to?->toDateString() ?? ''" />
            @if($team)
                <label class="field">Assigned user<select name="user"><option value="">All staff</option>
                    <option value="unassigned" @selected(($filters['user'] ?? '') === 'unassigned')>Unassigned</option>
                    @foreach($staff as $member)<option value="{{ $member->public_id }}" @selected(($filters['user'] ?? '') === $member->public_id)>{{ $member->name }}</option>@endforeach
                </select></label>
                <label class="field">Staff role<select name="role"><option value="">Any role</option>
                    @foreach(['owner', 'manager', 'sales', 'estimator', 'viewer', 'custom'] as $role)<option value="{{ $role }}" @selected(($filters['role'] ?? '') === $role)>{{ ucfirst($role) }}</option>@endforeach
                </select></label>
                <label class="field">Staff status<select name="member_status"><option value="">Any status</option>
                    @foreach(['active', 'invited', 'suspended'] as $status)<option value="{{ $status }}" @selected(($filters['member_status'] ?? '') === $status)>{{ ucfirst($status) }}</option>@endforeach
                </select></label>
            @endif
            <label class="field">Stage<select name="stage"><option value="">All stages</option>
                @foreach($statuses as $status)<option value="{{ $status->public_id }}" @selected(($filters['stage'] ?? '') === $status->public_id)>{{ $status->name }}</option>@endforeach
            </select></label>
            <label class="field">Source<select name="source"><option value="">All sources</option>
                @foreach(LeadSource::cases() as $sourceOption)<option value="{{ $sourceOption->value }}" @selected(($filters['source'] ?? '') === $sourceOption->value)>{{ $sourceOption->label() }}</option>@endforeach
            </select></label>
            <label class="field">Qualification<select name="qualification"><option value="">Any qualification</option>
                @foreach(['new', 'active', 'qualified', 'closed'] as $state)<option value="{{ $state }}" @selected(($filters['qualification'] ?? '') === $state)>{{ ucfirst($state) }}</option>@endforeach
            </select></label>
            <input type="hidden" name="dimension" value="{{ $dimension }}">
            <input type="hidden" name="columns" value="{{ $columns }}">
            <x-input name="product" label="Service / product" :value="$filters['product'] ?? ''" maxlength="120" />
            <x-input name="property" label="Property type" :value="$filters['property'] ?? ''" maxlength="120" />
            <label class="field">Match field<select name="rule_field">
                @foreach(['name' => 'Lead name', 'city' => 'City', 'campaign' => 'Campaign ID', 'service' => 'Service / product'] as $key => $label)<option value="{{ $key }}" @selected(($filters['rule_field'] ?? '') === $key)>{{ $label }}</option>@endforeach
            </select></label>
            <x-input id="analytics-rule-value" name="rule_value" label="Exact match value" :value="$filters['rule_value'] ?? ''" maxlength="120" />
            <x-input name="search" label="Search leads" :value="$filters['search'] ?? ''" maxlength="120" placeholder="Name, contact or enquiry details" />
        </form>
        <x-slot:footer>
            <a class="button" href="{{ route('workspace.analytics.index', ['period' => '30d', 'scope' => $filters['scope'], 'view' => $filters['view']]) }}">Clear filters</a>
            <x-button primary form="analytics-filter-form">Apply filters</x-button>
        </x-slot:footer>
    </x-drawer>
    @endunless
@endcomponent
