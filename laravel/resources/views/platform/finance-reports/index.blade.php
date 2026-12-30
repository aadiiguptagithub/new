@use('App\Domain\Entitlements\PlanPrice')
@use('App\Support\FriendlyUrl')
@use('App\Support\ReadableId')
@use('Carbon\CarbonImmutable')

@php
    $invalidReport = $errors->hasAny(['from', 'to', 'timezone', 'cycle', 'status']);
    $attempt = static fn ($key) => is_string(old($key, $filters[$key])) ? old($key, $filters[$key]) : '';
    $cycleLabel = $filters['cycle'] === null ? 'All cycles' : \App\Domain\Entitlements\BillingCycle::label($filters['cycle']).' cycle';
    $statusLabel = match ($filters['status']) {
        'paid' => 'Paid only',
        'refunded' => 'Refunded only',
        'unpaid' => 'Outstanding only',
        default => 'All statuses',
    };
    $rangeLabel = CarbonImmutable::parse($filters['from'])->format('d M Y').' – '.CarbonImmutable::parse($filters['to'])->format('d M Y');
@endphp

@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Finance reports', 'description' => 'Collections and refunds by date. Outstanding renewals reflect current status and exclude future dues.', 'heroScreen' => 'reports'])
    @slot('pageActions')
        <div class="row">
            <a href="{{ route('platform.saas-invoices.index') }}" class="button"><x-icon name="receipt" />Invoice register</a>
            @unless($invalidReport)
            <a href="{{ route('platform.saas-reports.export', $filters) }}" class="button button-primary"><x-icon name="download" />Export revenue report</a>
            @endunless
        </div>
    @endslot

    @if($invalidReport)
        <p class="notice notice-error" role="alert">Correct the filters and apply again. Results are hidden until the filters are valid.</p>
    @else
    <x-kpi-cards aria-label="Finance summary" :items="[
        ['label' => 'Payments received', 'value' => '₹'.PlanPrice::formatIndian($paid), 'note' => 'Settled collections', 'icon' => 'card'],
        ['label' => 'Approved refunds', 'value' => '₹'.PlanPrice::formatIndian($refunded), 'note' => 'Processed customer refunds', 'icon' => 'history'],
        ['label' => 'Net collections', 'value' => ($net < 0 ? '−' : '').'₹'.PlanPrice::formatIndian(abs($net)), 'note' => 'After approved refunds', 'icon' => 'chart'],
        ['label' => 'Outstanding', 'value' => '₹'.PlanPrice::formatIndian($unpaid), 'note' => 'In this date range · ₹'.PlanPrice::formatIndian($outstandingTotal).' owed in total', 'icon' => 'file'],
    ]" />

    @endif
    <x-card title="Report filters" description="Filter ledger collections, refunds, and unpaid renewals by local date window, billing cycle, and status.">
        <form method="get" action="{{ route('platform.saas-reports.index') }}" class="stack">
            <div class="fr-filter-grid">
                <x-input type="date" name="from" label="From" :value="$filters['from']" required />
                <x-input type="date" name="to" label="To" :value="$filters['to']" required />
                <label class="field">
                    <span>Time zone</span>
                    <input type="text" name="timezone" value="{{ $attempt('timezone') }}" list="fr-timezone-list" placeholder="Asia/Kolkata" required>
                    <datalist id="fr-timezone-list">
                        @foreach($commonTimezones ?? ['Asia/Kolkata', 'UTC'] as $tz)
                            <option value="{{ $tz }}"></option>
                        @endforeach
                    </datalist>
                    @error('timezone')<span class="field-error">{{ $message }}</span>@enderror
                </label>
                <label class="field">
                    <span>Billing cycle</span>
                    <select name="cycle">
                        <option value="">All cycles</option>
                        @foreach(\App\Domain\Entitlements\BillingCycle::options() as $cycleValue => $cycleName)
                            <option value="{{ $cycleValue }}" @selected($attempt('cycle') === $cycleValue)>{{ $cycleName }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="field">
                    <span>Activity status</span>
                    <select name="status">
                        @foreach(['all' => 'All statuses', 'paid' => 'Paid', 'refunded' => 'Refunded', 'unpaid' => 'Outstanding'] as $key => $label)
                            <option value="{{ $key }}" @selected($attempt('status') === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            </div>

            <div class="fr-filter-footer">
                <div class="fr-presets" aria-label="Quick date presets">
                    <span class="fr-preset-label">Quick range:</span>
                    @foreach($presets ?? [] as $preset)
                        <a href="{{ $preset['href'] }}" @class(['fr-preset-pill', 'is-active' => $preset['active']])>{{ $preset['label'] }}</a>
                    @endforeach
                </div>
                <div class="row">
                    <a class="button" href="{{ route('platform.saas-reports.index') }}">Reset</a>
                    <x-button primary><x-icon name="filter" />Apply filters</x-button>
                </div>
            </div>
        </form>
    </x-card>

    @unless($invalidReport)
    <section class="card">
        <header class="table-toolbar">
            <div>
                <h2>Subscription finance activity</h2>
                <p class="muted">{{ $rangeLabel }} · {{ $filters['timezone'] }} · {{ $cycleLabel }} · {{ $statusLabel }}</p>
            </div>
            <x-badge tone="neutral">{{ number_format($entries->total()) }} {{ $entries->total() === 1 ? 'entry' : 'entries' }}</x-badge>
        </header>
        <div class="table-scroll" role="region" aria-label="Finance activity ledger" tabindex="0">
            <table class="directory-table fr-activity-table">
                <thead>
                    <tr>
                        <th scope="col">Date ({{ $filters['timezone'] }})</th>
                        <th scope="col">Company</th>
                        <th scope="col">Plan</th>
                        <th scope="col">Reference</th>
                        <th scope="col">Cycle</th>
                        <th scope="col">Status</th>
                        <th scope="col">Amount</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($entries as $entry)
                        @php
                            $localTime = CarbonImmutable::parse($entry->occurred_at, 'UTC')->setTimezone($filters['timezone']);
                            $currencyPrefix = $entry->currency === 'INR' ? '₹' : $entry->currency.' ';
                            $companySlug = FriendlyUrl::slug($entry->company_name);
                            $routeKey = $entry->invoice_number !== null
                                ? ($companySlug !== '' ? $entry->invoice_number.'-'.$companySlug : $entry->invoice_number)
                                : null;
                            $archivedEntry = str_starts_with((string) $entry->event_key, 'archived-');
                            $readableRef = match (true) {
                                $entry->invoice_number !== null => ReadableId::invoice($entry->invoice_number, $entry->occurred_at, isset($entry->invoice_id) && $entry->invoice_id !== null ? (int) $entry->invoice_id : null),
                                $archivedEntry => (string) $entry->reference,
                                str_starts_with((string) $entry->event_key, 'checkout-') => ReadableId::order((string) $entry->reference),
                                default => ReadableId::subscription((string) $entry->reference),
                            };
                            $statusClass = match ($entry->kind) {
                                'paid' => 'company-status-active',
                                'refunded' => 'company-status-suspended',
                                default => 'company-status-pending',
                            };
                            $statusText = $entry->kind === 'unpaid' ? 'Outstanding' : ucfirst($entry->kind);
                        @endphp
                        <tr>
                            <td>
                                <strong>{{ $localTime->format('d M Y') }}</strong>
                                <small class="muted sub-plan-meta">{{ $localTime->format('h:i A') }}</small>
                            </td>
                            <th scope="row"><strong>{{ $entry->company_name }}</strong>@if($archivedEntry || isset($deletedCompanies[(int) $entry->invoice_id]))<small class="muted sub-plan-meta">Company deleted</small>@endif</th>
                            <td>{{ $entry->plan_name }}</td>
                            <td class="fr-reference">
                                @if($routeKey !== null)
                                    <a class="table-link-clean" href="{{ route('platform.saas-invoices.show', $routeKey) }}" title="{{ $entry->reference }}">
                                        <strong>{{ $readableRef }}</strong>
                                    </a>
                                    <span class="sr-only">{{ $entry->reference }}</span>
                                @else
                                    <code class="plan-code-pill" title="{{ $entry->reference }}">{{ $readableRef }}</code>
                                    <span class="sr-only">{{ $entry->reference }}</span>
                                @endif
                            </td>
                            <td><x-badge tone="neutral">{{ $entry->cycle === null ? 'Unavailable' : \App\Domain\Entitlements\BillingCycle::label((string) $entry->cycle) }}</x-badge></td>
                            <td><span class="company-status-pill {{ $statusClass }}">{{ $statusText }}</span></td>
                            <td><strong>{{ $currencyPrefix }}{{ PlanPrice::format((int) $entry->amount_minor) }}</strong></td>
                            <td>
                                @if($routeKey !== null)
                                    <div class="row company-directory-actions">
                                        <a class="button" href="{{ route('platform.saas-invoices.show', $routeKey) }}"><x-icon name="eye" />View</a>
                                        <a class="button" data-no-soft-nav href="{{ route('platform.saas-invoices.pdf', [$routeKey, 'download' => 1]) }}"><x-icon name="download" />PDF</a>
                                    </div>
                                @else
                                    <span class="muted">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8"><x-empty-state title="No subscription billing activity in this period.">Try widening the date range or switching billing cycle and activity status filters.</x-empty-state></td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($entries->total() > 0)
            <footer class="table-footer">{{ $entries->links('components.directory-pagination') }}</footer>
        @endif
    </section>
    @endunless
@endcomponent
