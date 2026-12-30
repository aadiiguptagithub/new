@use('App\Domain\Entitlements\PlanPrice')
@php
    $marginMinor = (int) ($budgetHealth['margin_minor'] ?? 0);
    $marginPct = (float) ($budgetHealth['margin_pct'] ?? 0.0);
    $marginDisplay = ($marginMinor < 0 ? '-₹' : '₹').PlanPrice::formatIndian(abs($marginMinor));
    $marginPctText = ($marginMinor > 0 ? '+' : '').number_format($marginPct, 1).'%';
    $totalCost = max(1, (int) $budgetHealth['cost_minor']);
    $matShare = $budgetHealth['cost_minor'] > 0 ? (int) round(($budgetHealth['material_minor'] / $totalCost) * 100) : 0;
    $labShare = $budgetHealth['cost_minor'] > 0 ? max(0, 100 - $matShare) : 0;
    $boqPreTaxMinor = (int) ($budgetHealth['boq_pretax_minor'] ?? $budgetHealth['taxable_minor'] ?? 0);
    $quoteHeadlineTotal = (int) $budgetHealth['quotation_total_minor'];
    $quoteHeadlineTax = (int) $budgetHealth['quotation_tax_minor'];
    $varianceMinor = (int) $budgetHealth['budget_minor'] - (int) $budgetHealth['budget_comparison_minor'];
    $hasQuotationTotals = $budgetHealth['active_quotes_count'] > 0;
    $showCost = $budgetHealth['cost_available'];
    $allQuotesList = $allQuotations ?? collect();
    $quoteTableRows = $quotationRows ?? [];
@endphp
@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => 'Cost reports & margins',
    'description' => $selectedScopeName
        ? ($selectedQuotation ? 'Saved quotation costing and margins for ' : 'Working BOQ costing and margins for ').$selectedScopeName.'.'
        : 'Working BOQ totals for the current directory page, alongside issued quotation figures.',
])
    @slot('pageActions')
        @if($allScopes->isNotEmpty() || $allQuotesList->isNotEmpty())
            <form class="cr-filter-bar" method="get" action="{{ route('workspace.cost-reports.index') }}" data-cr-filter-form>
                @if($allScopes->isNotEmpty())
                    <div class="cr-filter-pill">
                        <label class="cr-filter-tag" for="cr-scope-select">
                            <x-icon name="layers" />
                            <span>BOQ</span>
                        </label>
                        <select id="cr-scope-select" name="scope" class="cr-filter-select" data-cr-scope-select aria-label="Filter by BOQ">
                            <option value="">All BOQs</option>
                            @foreach($allScopes as $scopeOption)
                                <option
                                    value="{{ $scopeOption->friendly_id }}"
                                    @selected($selectedScope === $scopeOption->friendly_id || $selectedScope === $scopeOption->public_id)
                                >{{ $scopeOption->name }}{{ $scopeOption->lead_name ? ' · '.$scopeOption->lead_name : '' }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif

                @if($allQuotesList->isNotEmpty())
                    <div class="cr-filter-pill">
                        <label class="cr-filter-tag" for="cr-quote-select">
                            <x-icon name="receipt" />
                            <span>Quotation</span>
                        </label>
                        <select id="cr-quote-select" name="quotation" class="cr-filter-select" data-cr-quote-select aria-label="Filter by Quotation">
                            <option value="">All quotations</option>
                            @foreach($allQuotesList as $qOpt)
                                <option
                                    value="{{ $qOpt->dropdown_id }}"
                                    @selected(($selectedQuotation ?? null) === $qOpt->dropdown_id || ($selectedQuotation ?? null) === $qOpt->public_id)
                                >{{ $qOpt->number }} · V{{ $qOpt->edition }} ({{ ucfirst($qOpt->status) }})</option>
                            @endforeach
                        </select>
                    </div>
                @endif

                <noscript><x-button type="submit">Apply</x-button></noscript>
                @if($selectedScope || ($selectedQuotation ?? null))
                    <a class="button cr-filter-reset" href="{{ route('workspace.cost-reports.index') }}">Reset</a>
                @endif
            </form>
        @endif
    @endslot

    @if(!$selectedScopeName && $rows->total() > 0)
        <p class="muted">BOQ figures cover records {{ $rows->firstItem() }}–{{ $rows->lastItem() }} of {{ $rows->total() }}.</p>
    @endif
    <x-kpi-cards :items="[
        [
            'label' => 'BOQ value (pre-tax)',
            'value' => '₹'.PlanPrice::formatIndian($boqPreTaxMinor),
            'note' => $budgetHealth['saved_count'].' '.($budgetHealth['saved_count'] === 1 ? 'BOQ' : 'BOQs').' · before GST / tax',
            'icon' => 'layers',
        ],
        [
            'label' => 'Direct execution cost',
            'value' => $showCost ? '₹'.PlanPrice::formatIndian($budgetHealth['cost_minor']) : 'Unavailable',
            'note' => $showCost ? 'Mat ₹'.PlanPrice::formatIndian($budgetHealth['material_minor']).' · Lab ₹'.PlanPrice::formatIndian($budgetHealth['labour_minor']) : 'Saved internal costs were unavailable',
            'icon' => 'book',
        ],
        [
            'label' => 'Quotation total (with tax)',
            'value' => $hasQuotationTotals ? '₹'.PlanPrice::formatIndian($quoteHeadlineTotal) : '—',
            'note' => $hasQuotationTotals ? 'GST / tax added: ₹'.PlanPrice::formatIndian($quoteHeadlineTax) : 'No issued quotation in this BOQ selection',
            'icon' => 'receipt',
        ],
        [
            'label' => 'Net studio margin',
            'value' => $showCost ? $marginDisplay : 'Unavailable',
            'note' => !$showCost ? 'Saved internal costs were unavailable' : ($boqPreTaxMinor > 0 ? $marginPctText.' on pre-tax BOQ value' : 'Add & calculate BOQ items'),
            'icon' => 'chart',
        ],
    ]" />

    <div class="cr-analytics-grid">
        <x-card title="Budget health" description="Budget is compared with the tax-inclusive estimate for the same budgeted BOQs.">
            <div class="cr-stat-grid">
                <div class="cr-stat-tile">
                    <span class="cr-stat-label">Material cost</span>
                    <strong class="cr-stat-value">₹{{ PlanPrice::formatIndian($budgetHealth['material_minor']) }}</strong>
                    <small class="muted">{{ $matShare }}% of direct execution cost</small>
                </div>
                <div class="cr-stat-tile">
                    <span class="cr-stat-label">Labour cost</span>
                    <strong class="cr-stat-value">₹{{ PlanPrice::formatIndian($budgetHealth['labour_minor']) }}</strong>
                    <small class="muted">{{ $labShare }}% of direct execution cost</small>
                </div>
                <div class="cr-stat-tile">
                    <span class="cr-stat-label">BOQ subtotal (excl. tax)</span>
                    <strong class="cr-stat-value">₹{{ PlanPrice::formatIndian($boqPreTaxMinor) }}</strong>
                    <small class="muted">Client BOQ value before GST</small>
                </div>
                <div class="cr-stat-tile">
                    <span class="cr-stat-label">Quotation GST / tax added</span>
                    <strong class="cr-stat-value">₹{{ PlanPrice::formatIndian($quoteHeadlineTax) }}</strong>
                    <small class="muted">Quotation with tax: ₹{{ PlanPrice::formatIndian($quoteHeadlineTotal) }}</small>
                </div>
                <div class="cr-stat-tile">
                    <span class="cr-stat-label">Net studio margin</span>
                    <strong class="cr-stat-value">{{ $marginDisplay }}</strong>
                    <div>
                        @if($boqPreTaxMinor > 0)
                            <x-badge :tone="$marginMinor >= 0 ? 'success' : 'warning'">
                                {{ $marginMinor >= 0 ? $marginPctText.' gross margin' : $marginPctText.' · review markup / wastage' }}
                            </x-badge>
                        @else
                            <small class="muted">No calculated items yet</small>
                        @endif
                    </div>
                </div>
                <div class="cr-stat-tile">
                    <span class="cr-stat-label">Client target budget</span>
                    <strong class="cr-stat-value">{{ $budgetHealth['budget_minor'] > 0 ? '₹'.PlanPrice::formatIndian($budgetHealth['budget_minor']) : 'Not set' }}</strong>
                    <div>
                        @if($budgetHealth['budget_provisional'] > 0)
                            <x-badge tone="warning">Provisional · calculation incomplete</x-badge>
                        @elseif($budgetHealth['budget_minor'] > 0)
                            <x-badge :tone="$varianceMinor >= 0 ? 'success' : 'warning'">
                                {{ $varianceMinor >= 0 ? 'Within budget (₹'.PlanPrice::formatIndian($varianceMinor).' left)' : 'Over budget by ₹'.PlanPrice::formatIndian(abs($varianceMinor)) }}
                            </x-badge>
                        @else
                            <small class="muted">Set target budget inside BOQ settings</small>
                        @endif
                    </div>
                </div>
            </div>
        </x-card>

        <x-card title="Cost distribution by trade" description="Pre-tax BOQ share and execution cost across interior work categories.">
            @if($tradeDistribution !== [])
                <div class="cr-trade-list">
                    @foreach($tradeDistribution as $trade)
                        <div class="cr-trade-item">
                            <div class="cr-trade-head">
                                <div class="cr-trade-name-wrap">
                                    <strong class="cr-trade-name">{{ $trade['trade'] }}</strong>
                                    <span class="cr-count-pill">{{ $trade['items_count'] }} {{ $trade['items_count'] === 1 ? 'item' : 'items' }}</span>
                                </div>
                                <div class="cr-trade-figures">
                                    <strong>₹{{ PlanPrice::formatIndian($trade['total_minor']) }}</strong>
                                    <span class="cr-share-pill">{{ $trade['share_pct'] }}%</span>
                                </div>
                            </div>
                            <progress class="cr-trade-meter" max="100" value="{{ max(2, $trade['share_pct']) }}">{{ $trade['share_pct'] }}%</progress>
                            <small class="muted">Execution cost: ₹{{ PlanPrice::formatIndian($trade['cost_minor']) }} (Mat ₹{{ PlanPrice::formatIndian($trade['material_minor']) }} · Lab ₹{{ PlanPrice::formatIndian($trade['labour_minor']) }})</small>
                        </div>
                    @endforeach
                </div>
            @else
                <div class="cr-empty-state">
                    <p class="muted">Add and calculate included BOQ items to view category-wise cost distribution.</p>
                </div>
            @endif
        </x-card>
    </div>

    <x-card title="Room-by-room investment" description="Space-wise execution cost, pre-tax BOQ amount, added tax, and quotation total." class="client-directory">
        <div class="table-scroll" role="region" aria-label="Room-by-room investment" tabindex="0">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Room / space</th>
                        <th scope="col">BOQ &amp; lead</th>
                        <th scope="col">Items</th>
                        <th scope="col">Execution cost</th>
                        <th scope="col">BOQ (excl. tax)</th>
                        <th scope="col">GST / tax</th>
                        <th scope="col">Quotation total</th>
                        <th scope="col">Net margin</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($roomInvestment as $roomRow)
                        @php($rMargin = (int) $roomRow['margin_minor'])
                        @php($rBoqMinor = (int) ($roomRow['boq_minor'] ?? $roomRow['total_minor']))
                        @php($rTaxMinor = (int) ($roomRow['tax_minor'] ?? max(0, $roomRow['total_minor'] - $rBoqMinor)))
                        <tr>
                            <th scope="row">
                                <strong>{{ $roomRow['room'] }}</strong>
                                <small class="muted">{{ $roomRow['share_pct'] }}% of BOQ</small>
                            </th>
                            <td>
                                <strong>{{ $roomRow['boq'] }}</strong>
                                @if($roomRow['lead'] !== '')
                                    <small class="muted">{{ $roomRow['lead'] }}</small>
                                @endif
                            </td>
                            <td>{{ $roomRow['items_count'] }}</td>
                            <td>₹{{ PlanPrice::formatIndian($roomRow['cost_minor']) }}</td>
                            <td>₹{{ PlanPrice::formatIndian($rBoqMinor) }}</td>
                            <td>₹{{ PlanPrice::formatIndian($rTaxMinor) }}</td>
                            <td><strong>₹{{ PlanPrice::formatIndian($roomRow['total_minor']) }}</strong></td>
                            <td>
                                <div class="cr-margin-cell">
                                    <span>{{ ($rMargin < 0 ? '-₹' : '₹').PlanPrice::formatIndian(abs($rMargin)) }}</span>
                                    <x-badge :tone="$rMargin >= 0 ? 'success' : 'warning'">{{ ($rMargin > 0 ? '+' : '').number_format((float) $roomRow['margin_pct'], 1) }}%</x-badge>
                                </div>
                            </td>
                            <td><a class="button" href="{{ route('workspace.boq.show', $roomRow['scope']) }}">Open BOQ</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="muted">Add calculated items inside any BOQ room to see room-by-room investment totals.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-card>

    @unless($selectedQuotation)
    <x-card title="BOQ & quotation margin directory" description="Working BOQ cost report — pre-tax BOQ subtotal, material & labour execution cost, and studio margin." class="client-directory">
        <div class="table-scroll" role="region" aria-label="BOQ costs and margins" tabindex="0">
            <table>
                <thead>
                    <tr>
                        <th scope="col">BOQ &amp; client / lead</th>
                        <th scope="col">Material cost</th>
                        <th scope="col">Labour cost</th>
                        <th scope="col">Total execution cost</th>
                        <th scope="col">BOQ value (excl. tax)</th>
                        <th scope="col">BOQ margin</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($rows as $row)
                        @php($m = $scopeMetrics[$row->id] ?? null)
                        @php($rowMargin = (int) ($m['margin_minor'] ?? 0))
                        @php($friendlyScope = $m['friendly_scope'] ?? $row->public_id)
                        <tr>
                            <th scope="row">
                                <strong><a href="{{ route('workspace.boq.show', $friendlyScope) }}">{{ $row->name }}</a></strong>
                                <small class="muted">
                                    {{ $m['lead_name'] ?? 'Lead' }} · {{ $m['calculated_count'] ?? 0 }} {{ ($m['calculated_count'] ?? 0) === 1 ? 'item' : 'items' }} · {{ $m['rooms_count'] ?? 0 }} {{ ($m['rooms_count'] ?? 0) === 1 ? 'room' : 'rooms' }}
                                </small>
                            </th>
                            <td>₹{{ PlanPrice::formatIndian($m['material_minor'] ?? 0) }}</td>
                            <td>₹{{ PlanPrice::formatIndian($m['labour_minor'] ?? 0) }}</td>
                            <td><strong>₹{{ PlanPrice::formatIndian($m['cost_minor'] ?? 0) }}</strong></td>
                            <td><strong>₹{{ PlanPrice::formatIndian($m['boq_pretax_minor'] ?? 0) }}</strong></td>
                            <td>
                                @if($m['provisional'] ?? false)
                                    <x-badge tone="warning">Provisional</x-badge>
                                @elseif(($m['calculated_count'] ?? 0) > 0)
                                    <div class="cr-margin-cell">
                                        <strong>{{ ($rowMargin < 0 ? '-₹' : '₹').PlanPrice::formatIndian(abs($rowMargin)) }}</strong>
                                        <x-badge :tone="$rowMargin >= 0 ? 'success' : 'warning'">{{ ($rowMargin > 0 ? '+' : '').number_format((float) ($m['margin_pct'] ?? 0), 1) }}%</x-badge>
                                    </div>
                                @else
                                    <span class="muted">—</span>
                                @endif
                            </td>
                            <td>
                                <div class="lf-actions-row">
                                    <a class="button button-primary" href="{{ route('workspace.boq.show', $friendlyScope) }}">Open BOQ</a>
                                    <a class="button" href="{{ route('workspace.boq.export', $friendlyScope) }}">CSV</a>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="muted">No BOQs have been created yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <footer class="table-footer">{{ $rows->links() }}</footer>
    </x-card>

    @endunless
    <x-card title="Quotation & tax report" description="Issued client quotations — taxable BOQ value, added GST / tax, grand total, and margin per version." class="client-directory">
        <div class="table-scroll" role="region" aria-label="Quotation tax and margin breakdown" tabindex="0">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Quotation &amp; version</th>
                        <th scope="col">BOQ &amp; client / lead</th>
                        <th scope="col">Execution cost</th>
                        <th scope="col">Taxable amount</th>
                        <th scope="col">GST / tax added</th>
                        <th scope="col">Quotation total (incl. tax)</th>
                        <th scope="col">Net margin</th>
                        <th scope="col">Status</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($quoteTableRows as $qItem)
                        @php($qMargin = (int) $qItem['margin_minor'])
                        <tr>
                            <th scope="row">
                                <strong><a href="{{ route('workspace.quotations.show', $qItem['friendly_quote']) }}">{{ $qItem['number'] }}</a></strong>
                                <small class="muted">Version V{{ $qItem['edition'] }}</small>
                            </th>
                            <td>
                                <strong>{{ $qItem['boq_name'] }}</strong>
                                <small class="muted">{{ $qItem['lead_name'] }}</small>
                            </td>
                            <td>
                                @if($qItem['cost_available'])
                                    <span>₹{{ PlanPrice::formatIndian($qItem['cost_minor']) }}</span>
                                    <small class="muted">Mat ₹{{ PlanPrice::formatIndian($qItem['material_minor']) }} · Lab ₹{{ PlanPrice::formatIndian($qItem['labour_minor']) }}</small>
                                @else
                                    <span class="muted">Unavailable</span>
                                @endif
                            </td>
                            <td>₹{{ PlanPrice::formatIndian($qItem['taxable_minor']) }}</td>
                            <td><strong>₹{{ PlanPrice::formatIndian($qItem['tax_minor']) }}</strong></td>
                            <td><strong>₹{{ PlanPrice::formatIndian($qItem['grand_total_minor']) }}</strong></td>
                            <td>
                                @if($qItem['cost_available'])
                                    <div class="cr-margin-cell">
                                        <span>{{ ($qMargin < 0 ? '-₹' : '₹').PlanPrice::formatIndian(abs($qMargin)) }}</span>
                                        <x-badge :tone="$qMargin >= 0 ? 'success' : 'warning'">{{ ($qMargin > 0 ? '+' : '').number_format((float) $qItem['margin_pct'], 1) }}%</x-badge>
                                    </div>
                                @else
                                    <span class="muted">Unavailable</span>
                                @endif
                            </td>
                            <td>
                                <x-badge :tone="match($qItem['status']) { 'accepted' => 'success', 'sent' => 'info', 'rejected' => 'warning', default => 'neutral' }">{{ ucfirst($qItem['status']) }}</x-badge>
                            </td>
                            <td>
                                <a class="button button-primary" href="{{ route('workspace.quotations.show', $qItem['friendly_quote']) }}">View quotation</a>
                                @unless($selectedQuotation)
                                    <a class="button" href="{{ route('workspace.cost-reports.index', ['quotation' => $qItem['report_quote']]) }}">Saved cost report</a>
                                @endunless
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="muted">No quotations generated yet. Convert any BOQ into Quotation V1 to see quotation &amp; GST totals here.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($quotationPage->hasPages())
            <footer class="table-footer">{{ $quotationPage->links() }}</footer>
        @endif
    </x-card>
@endcomponent
