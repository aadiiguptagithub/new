@use('App\Domain\Entitlements\PlanPrice')
@use('App\Support\FriendlyUrl')
@use('App\Support\ReadableId')

@php
    $isPayments = (bool) ($isPaymentsPage ?? request()->routeIs('platform.saas-payments.index', 'platform.saas-payments.friendly'));
    $pageDescription = $isPayments
        ? 'Settled company subscription payments, approved refunds, and downloadable receipts.'
        : 'Settled company subscription invoices, payment records, and A4 PDF receipts.';
@endphp

@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => $title, 'description' => $pageDescription, 'heroScreen' => $isPayments ? 'payments' : 'invoices'])
    @slot('pageActions')
        <div class="row">
            <a class="button" href="{{ route('platform.saas-refunds.index', $isPayments ? ['from' => 'payments'] : []) }}"><x-icon name="history" />Refund review</a>
            <a class="button" href="{{ route('platform.saas-invoices.export', request()->only(['company', 'method', 'q', 'status', 'from', 'to']) + ($isPayments ? ['payments_ledger' => 1] : [])) }}"><x-icon name="download" />Export CSV</a>
            <a class="button button-primary" href="{{ route('platform.manual-payments.index', request()->only('company')) }}"><x-icon name="add" />Record payment</a>
        </div>
    @endslot

    @if($totals)
        <x-kpi-cards aria-label="{{ $isPayments ? 'SaaS payment totals' : 'SaaS invoice totals' }}" :items="[
            ['label' => $isPayments ? 'Settled payments' : 'Settled invoices', 'value' => number_format((int) $totals->invoices), 'note' => $isPayments ? 'Completed subscription payments' : 'Paid subscription bills', 'icon' => 'file'],
            ['label' => $isPayments ? 'Total received' : 'Received', 'value' => '₹'.PlanPrice::formatIndian((int) $totals->received), 'note' => 'Gross settled collections', 'icon' => 'card'],
            ['label' => $isPayments ? 'Approved refunds' : 'Refunded', 'value' => '₹'.PlanPrice::formatIndian((int) $totals->refunded), 'note' => 'Processed customer refunds', 'icon' => 'history'],
            ['label' => 'Net collections', 'value' => '₹'.PlanPrice::formatIndian((int) $totals->received - (int) $totals->refunded), 'note' => 'Net subscription revenue', 'icon' => 'chart'],
        ]" />
    @endif

    @if($selectedCompany || request()->filled('company'))
        <div class="ps-status-banner inv-filter-banner">
            <x-icon name="building" />
            <span>
                @if($selectedCompany)
                    Showing {{ $isPayments ? 'payments' : 'invoices' }} for <strong>{{ $selectedCompany->name }}</strong>
                    (<code class="plan-code-pill">{{ ReadableId::company($selectedCompany->public_id) }}</code>)
                @else
                    Filtered by company workspace
                @endif
            </span>
            <a class="button" href="{{ route(request()->route()->getName()) }}">Show all companies</a>
        </div>
    @endif

    <section class="card">
        <header class="table-toolbar">
            <div>
                <h2>{{ $isPayments ? 'Payment history' : 'Invoice register' }}</h2>
                <p class="muted">{{ $isPayments ? 'Verified Razorpay captures and approved manual subscription payments.' : 'Settled subscriptions, net collected amounts, and downloadable A4 invoice PDFs.' }}</p>
            </div>
            @if($isPayments)
                <form method="get" action="{{ route('platform.saas-payments.index') }}" class="ledger-methods">
                    @if(request()->filled('company'))<input type="hidden" name="company" value="{{ request('company') }}">@endif
                    <select name="method" aria-label="Filter payment method">
                        <option value="">All methods</option>
                        @foreach(['razorpay' => 'Razorpay', 'cash' => 'Cash', 'upi' => 'UPI', 'bank_transfer' => 'Bank transfer'] as $mKey => $mLabel)
                            <option value="{{ $mKey }}" @selected(($methodFilter ?? '') === $mKey)>{{ $mLabel }}</option>
                        @endforeach
                    </select>
                    <x-button>Filter</x-button>
                    @if(! empty($methodFilter))
                        <a class="button" href="{{ route('platform.saas-payments.index', request()->only('company')) }}">Clear</a>
                    @endif
                </form>
            @else
                <form method="get" action="{{ route('platform.saas-invoices.index') }}" class="ledger-filters">
                    @if(request()->filled('company'))<input type="hidden" name="company" value="{{ request('company') }}">@endif
                    <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Search invoice # or company…" aria-label="Search invoices" maxlength="80">
                    <select name="status" aria-label="Invoice status">
                        <option value="all" @selected(($filters['status'] ?? 'all') === 'all')>All statuses</option>
                        <option value="paid" @selected(($filters['status'] ?? '') === 'paid')>Paid</option>
                        <option value="refunded" @selected(($filters['status'] ?? '') === 'refunded')>Refunded</option>
                        <option value="cancelled" @selected(($filters['status'] ?? '') === 'cancelled')>Cancelled / Void</option>
                    </select>
                    <input type="date" name="from" value="{{ $filters['from'] ?? '' }}" aria-label="Issued from">
                    <input type="date" name="to" value="{{ $filters['to'] ?? '' }}" aria-label="Issued to">
                    <x-button>Filter</x-button>
                    @if(! empty($filters['q']) || (($filters['status'] ?? 'all') !== 'all') || ! empty($filters['from']) || ! empty($filters['to']))
                        <a class="button" href="{{ route('platform.saas-invoices.index', request()->only('company')) }}">Clear</a>
                    @endif
                </form>
            @endif
        </header>
        <div class="table-scroll" role="region" aria-label="Subscription payment ledger" tabindex="0">
            <table class="directory-table invoice-directory-table">
                <thead>
                    <tr>
                        <th scope="col">Invoice</th>
                        <th scope="col">Company</th>
                        <th scope="col">Plan</th>
                        <th scope="col">Method</th>
                        <th scope="col">Issued</th>
                        <th scope="col">Paid</th>
                        <th scope="col">Net</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($invoices as $invoice)
                        @php
                            $companySlug = FriendlyUrl::slug($invoice->company_name);
                            $routeKey = $companySlug !== '' ? $invoice->number.'-'.$companySlug : $invoice->number;
                            $readableInv = ReadableId::invoice($invoice->number, $invoice->issued_at, (int) $invoice->id);
                            $currencyPrefix = $invoice->currency === 'INR' ? '₹' : $invoice->currency.' ';
                            $refundedMinor = (int) $invoice->refunded_minor;
                            $netMinor = ! empty($invoice->cancelled_at) ? 0 : max(0, (int) $invoice->amount_minor - $refundedMinor);
                            $methodLabel = match ($invoice->channel) {
                                'razorpay' => 'Razorpay',
                                'bank_transfer' => 'Bank transfer',
                                'upi' => 'UPI',
                                default => 'Cash',
                            };
                        @endphp
                        <tr>
                            <th scope="row">
                                <a class="table-link-clean" href="{{ route('platform.saas-invoices.show', $routeKey) }}" title="{{ $invoice->number }}">
                                    <strong>{{ $readableInv }}</strong>
                                </a>
                                <span class="sr-only">{{ $invoice->number }}</span>
                            </th>
                            <td><strong>{{ $invoice->company_name }}</strong>@isset($deletedCompanies[$invoice->id])<small class="muted sub-plan-meta">Company deleted</small>@endisset</td>
                            <td>{{ $invoice->plan_name }}</td>
                            <td>
                                <x-badge tone="neutral">{{ $methodLabel }}</x-badge>
                                @if(! empty($invoice->cancelled_at))
                                    <x-badge tone="warning">Cancelled</x-badge>
                                @endif

                            </td>
                            <td>{{ \App\Support\DisplayTime::format($invoice->issued_at, 'd M Y') }}</td>
                            <td>
                                <strong>{{ $currencyPrefix }}{{ PlanPrice::format((int) $invoice->amount_minor) }}</strong>
                                @if($refundedMinor > 0)
                                    <small class="muted sub-plan-meta">Refunded {{ $currencyPrefix }}{{ PlanPrice::format($refundedMinor) }}</small>
                                @endif
                            </td>
                            <td><strong>{{ $currencyPrefix }}{{ PlanPrice::format($netMinor) }}</strong></td>
                            <td>
                                <div class="row company-directory-actions">
                                    <a class="button" href="{{ route('platform.saas-invoices.show', $routeKey) }}"><x-icon name="eye" />View</a>
                                    <a class="button" data-no-soft-nav href="{{ route('platform.saas-invoices.pdf', [$routeKey, 'download' => 1]) }}"><x-icon name="download" />PDF</a>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8">@if(! empty($methodFilter) || ! empty($filters['q']) || ($filters['status'] ?? 'all') !== 'all' || ! empty($filters['from']) || ! empty($filters['to']))
                                <x-empty-state :title="$isPayments ? 'No payments match your filters' : 'No invoices match your filters'">Clear or change the filters to see other records.</x-empty-state>
                            @else
                                <x-empty-state title="No settled subscription payments yet.">Completed Razorpay checkouts and approved manual payments generate invoices automatically.</x-empty-state>
                            @endif</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($invoices->total() > 0)
            <footer class="table-footer">{{ $invoices->links('components.directory-pagination') }}</footer>
        @endif
    </section>
@endcomponent
