@use('App\Domain\Entitlements\PlanPrice')
@use('App\Support\ReadableId')

@php
    $totalManual = (int) ($summary->total ?? 0);
    $pendingManual = (int) ($summary->pending ?? 0);
    $approvedManual = (int) ($summary->approved ?? 0);
    $approvedMinor = (int) ($summary->approved_minor ?? 0);
@endphp

@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Manual payments', 'description' => 'Verify bank transfers sent by customers, and record payments you received offline.', 'heroScreen' => 'payments'])
    @slot('pageActions')
        <div class="row">
            <a class="button" href="{{ route('platform.saas-payments.index') }}"><x-icon name="card" />Payment ledger</a>
            <a class="button" href="{{ route('platform.saas-refunds.index') }}"><x-icon name="history" />Refund review</a>
        </div>
    @endslot

    <x-kpi-cards aria-label="Manual payment overview" :items="[
        ['label' => 'Manual records', 'value' => number_format($totalManual), 'note' => 'Offline payment submissions', 'icon' => 'receipt'],
        ['label' => 'Pending review', 'value' => number_format($pendingManual), 'note' => 'Verify within 24 hours', 'icon' => 'clock'],
        ['label' => 'Approved collections', 'value' => '₹'.PlanPrice::formatIndian($approvedMinor), 'note' => number_format($approvedManual).' verified offline '.($approvedManual === 1 ? 'payment' : 'payments'), 'icon' => 'check'],
        ['label' => 'Rejected', 'value' => number_format((int) ($summary->rejected ?? 0)), 'note' => 'Checked and not accepted', 'icon' => 'ban'],
    ]" />

    @if($selectedCompany)
        <div class="ps-status-banner inv-filter-banner">
            <x-icon name="building" />
            <span>
                @if($selectedCompanyRow)
                    Filtered for <strong>{{ $selectedCompanyRow->name }}</strong>
                    (<code class="plan-code-pill">{{ ReadableId::company($selectedCompanyRow->public_id) }}</code>)
                @else
                    Filtered by selected company workspace
                @endif
            </span>
            <a class="button" href="{{ route('platform.manual-payments.index') }}">Show all companies</a>
        </div>
    @endif

    <x-card title="Record received payment" description="Log cash, UPI, or bank transfer payments received offline for active paid company subscriptions.">
        <form method="get" action="{{ route('platform.manual-payments.index') }}" class="mp-search-bar">
            @if($selectedCompany)<input type="hidden" name="company" value="{{ $selectedCompany }}">@endif
            <div class="mp-search-input">
                <x-input name="company_search" label="Find company by name" :value="$search" placeholder="Type company name to narrow list…" />
            </div>
            <div class="mp-search-actions">
                <x-button><x-icon name="search" />Find company</x-button>
                @if($search !== '')
                    <a class="button" href="{{ route('platform.manual-payments.index', $selectedCompany ? ['company' => $selectedCompany] : []) }}">Clear</a>
                @endif
            </div>
        </form>

        <form action="{{ route('platform.manual-payments.store') }}" method="post" enctype="multipart/form-data" class="stack" data-manual-payment data-submit-once>
            @csrf
            <input type="hidden" name="request_key" value="{{ $requestKey }}">

            <div class="form-grid mp-payment-grid">
                <div class="field">
                    <label for="manual-payment-company">Company and subscription amount <span class="required">*</span></label>
                    <input type="search" aria-label="Search paid company workspace" placeholder="Live search company name…" data-company-picker-input data-picker-url="{{ route('platform.api.companies.picker', ['scope' => 'paid']) }}" data-picker-target="manual-payment-company" autocomplete="off">
                    <select id="manual-payment-company" name="company" required>
                        <option value="">Select company</option>
                        @foreach($companies as $company)
                            @php
                                $amountMinor = $saleTax->total(\App\Domain\Entitlements\BillingCycle::amountFromVersion($company, (string) $company->cycle));
                            @endphp
                            <option value="{{ $company->public_id }}" @selected(old('company', $selectedCompany) === $company->public_id)>
                                {{ $company->name }} · {{ $company->plan_name }} ({{ \App\Domain\Entitlements\BillingCycle::label((string) $company->cycle) }}) · ₹{{ PlanPrice::formatIndian($amountMinor) }}
                            </option>
                        @endforeach
                    </select>
                    @error('company')<span class="field-error">{{ $message }}</span>@enderror
                </div>

                <label class="field">
                    <span>Payment method <span class="required">*</span></span>
                    <select name="method" required data-manual-payment-method>
                        <option value="">Select payment method</option>
                        <option value="cash" @selected(old('method') === 'cash')>Cash</option>
                        <option value="bank_transfer" @selected(old('method') === 'bank_transfer')>Bank transfer</option>
                        <option value="upi" @selected(old('method') === 'upi')>UPI</option>
                    </select>
                    @error('method')<span class="field-error">{{ $message }}</span>@enderror
                </label>
            </div>

            @if($companies->isEmpty())
                <p class="muted mp-empty-hint">{{ filled($search) ? 'No matching paid companies. Clear your search to show all eligible companies.' : 'No paid subscription is available for payment recording.' }}</p>
            @endif

            <fieldset class="ps-section-group mp-proof-group" data-manual-payment-proof @if(old('method') === 'cash' || ! in_array(old('method'), ['bank_transfer', 'upi'], true)) disabled hidden @endif>
                <legend class="ps-group-title">Bank transfer / UPI verification proof</legend>
                <p class="muted">Both the transaction ID (UTR) and payment screenshot are required.</p>
                <div class="form-grid mp-payment-grid">
                    <x-input name="transaction_id" required label="Transaction ID / UTR" maxlength="80" placeholder="e.g. UTR20261214001" />
                    <label class="field">
                        <span>Payment screenshot (PNG, JPG, WebP · max 4 MB)</span>
                        <input name="proof" required type="file" accept="image/png,image/jpeg,image/webp">
                        @error('proof')<span class="field-error">{{ $message }}</span>@enderror
                    </label>
                </div>
            </fieldset>

            <x-admin-password-confirm id="manual-payment-admin-password" compact />

            <div class="ps-form-actions">
                <x-button primary :disabled="$companies->isEmpty()"><x-icon name="check" />Record for review</x-button>
            </div>
        </form>
    </x-card>

    <section class="card">
        <header class="table-toolbar">
            <div>
                <h2>Payment records</h2>
                <p class="muted">Check that the money reached your account before approving. A payment sent by a customer can be approved by any finance user. {{ $soleReviewer ? 'You are the only finance reviewer, so you approve your own entries too.' : 'An entry you recorded yourself needs a different finance reviewer; you can only reject it.' }}</p>
            </div>
        </header>
        <div class="table-scroll" role="region" aria-label="Scrollable manual payments" tabindex="0">
            <table class="directory-table mp-records-table">
                <thead>
                    <tr>
                        <th scope="col">Company</th>
                        <th scope="col">Method &amp; amount</th>
                        <th scope="col">Reference &amp; proof</th>
                        <th scope="col">Recorded</th>
                        <th scope="col">Status</th>
                        <th scope="col">Review</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($payments as $payment)
                        @php
                            $methodLabel = match ($payment->method) {
                                'bank_transfer' => 'Bank transfer',
                                'upi' => 'UPI',
                                default => 'Cash',
                            };
                            $currencyPrefix = $payment->currency === 'INR' ? '₹' : $payment->currency.' ';
                            $readablePay = ReadableId::payment($payment->public_id);
                            $statusClass = match ($payment->state) {
                                'approved' => 'company-status-active',
                                'rejected' => 'company-status-suspended',
                                default => 'company-status-pending',
                            };
                        @endphp
                        <tr>
                            <th scope="row">
                                <strong>{{ $payment->company_name }}</strong>
                                <span class="company-identifier muted" title="{{ $payment->public_id }}">Payment ID {{ $readablePay }} · {{ \App\Domain\Entitlements\BillingCycle::label((string) ($payment->cycle ?? 'monthly')) }}</span>
                            </th>
                            <td>
                                <strong>{{ $currencyPrefix }}{{ PlanPrice::format((int) $payment->amount_minor) }}</strong>
                                <small class="muted sub-plan-meta">{{ $methodLabel }}{{ $payment->plan_name ? ' · '.$payment->plan_name : '' }}</small>
                                @if($payment->plan_change !== null)<small class="sub-plan-meta">{{ $payment->plan_change }}</small>@endif
                            </td>
                            <td>
                                @if($payment->proof_path !== null)
                                    <div class="mp-proof-cell">
                                        @if($payment->transaction_reference)
                                            <code class="plan-code-pill">{{ $payment->transaction_reference }}</code>
                                        @endif
                                        <a class="button" data-no-soft-nav href="{{ route('platform.manual-payments.proof', $payment->public_id) }}"><x-icon name="download" />Proof</a>
                                    </div>
                                @else
                                    <span class="muted" aria-label="No screenshot">Cash · no proof needed</span>
                                @endif
                            </td>
                            <td>
                                {{ \App\Support\DisplayTime::format($payment->created_at, 'd M Y, g:i a') }}
                                <small class="muted sub-plan-meta">{{ $payment->submitted_by !== null ? 'Sent by '.($payment->submitter_name ?? 'customer') : 'Recorded by admin' }}</small>
                            </td>
                            <td>
                                <span class="company-status-pill {{ $statusClass }}">{{ ucfirst($payment->state) }}</span>
                                @if($payment->state === 'pending' && $payment->submitted_by !== null)
                                    <small class="muted sub-plan-meta">Verify by {{ \App\Support\DisplayTime::parse($payment->created_at)?->addHours(\App\Domain\Billing\PaymentMethods::VERIFY_WITHIN_HOURS)->format('d M, g:i a') }}</small>
                                @elseif($payment->review_note)
                                    <small class="muted sub-plan-meta">{{ $payment->review_note }}</small>
                                @endif
                            </td>
                            <td>
                                @php $ownPayment = $payment->recorded_by !== null && (int) $payment->recorded_by === $account->id; @endphp
                                @if($payment->ticket_id !== null && $canOpenChat)
                                    <a class="button" href="{{ route('platform.tickets.show', $payment->ticket_url_reference ?? $payment->ticket_id) }}"><x-icon name="message" />Chat</a>
                                @endif
                                @if($payment->state === 'pending')
                                    <div class="row company-directory-actions">
                                        @if(! $ownPayment || $soleReviewer)
                                        <button
                                            type="button"
                                            class="button button-primary"
                                            data-dialog-open="manual-payment-review-drawer"
                                            data-mp-action="{{ route('platform.manual-payments.review', $payment->public_id) }}"
                                            data-mp-decision="approve"
                                            data-mp-change="{{ $payment->plan_change }}"
                                            data-mp-company="{{ $payment->company_name }}"
                                            data-mp-ref="{{ $readablePay }}"
                                            data-mp-amount="{{ $methodLabel }} · {{ $currencyPrefix }}{{ PlanPrice::format((int) $payment->amount_minor) }}"
                                            data-mp-txn="{{ $payment->transaction_reference ?: 'Cash payment (no UTR required)' }}"
                                        >Approve</button>
                                        @endif
                                        <button
                                            type="button"
                                            class="button plan-delete-btn"
                                            data-dialog-open="manual-payment-review-drawer"
                                            data-mp-action="{{ route('platform.manual-payments.review', $payment->public_id) }}"
                                            data-mp-decision="reject"
                                            data-mp-company="{{ $payment->company_name }}"
                                            data-mp-ref="{{ $readablePay }}"
                                            data-mp-amount="{{ $methodLabel }} · {{ $currencyPrefix }}{{ PlanPrice::format((int) $payment->amount_minor) }}"
                                            data-mp-txn="{{ $payment->transaction_reference ?: 'Cash payment (no UTR required)' }}"
                                        >Reject</button>
                                    </div>
                                    @if($ownPayment && ! $soleReviewer)
                                        <span class="muted">Awaiting another reviewer</span>
                                    @endif
                                @elseif($payment->ticket_id === null || ! $canOpenChat)
                                    <span class="muted">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6"><x-empty-state title="No manual payments recorded.">Record a received cash, UPI, or bank transfer payment above to start dual-control review.</x-empty-state></td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($payments->total() > 0)
            <footer class="table-footer">{{ $payments->appends(['company_search' => $search])->links('components.directory-pagination') }}</footer>
        @endif
    </section>

    @if($unapplied->isNotEmpty())
        <section class="card">
            <header class="table-toolbar">
                <div>
                    <h2>Razorpay payments not applied</h2>
                    <p class="muted">The customer paid, but the payment could not be added to the subscription — usually because the plan or billing cycle was changed after checkout. Set the company to the plan it paid for and retry, or refund the payment in Razorpay.</p>
                </div>
            </header>
            <div class="table-scroll" role="region" aria-label="Scrollable Razorpay payments not applied" tabindex="0">
                <table class="directory-table table-wide">
                    <thead>
                        <tr>
                            <th scope="col">Company</th>
                            <th scope="col">Order</th>
                            <th scope="col">Amount</th>
                            <th scope="col">Received</th>
                            <th scope="col">Status</th>
                            <th scope="col">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($unapplied as $stuck)
                            <tr>
                                <th scope="row"><strong>{{ $stuck->company_name }}</strong></th>
                                <td>
                                    <code class="plan-code-pill" title="{{ $stuck->public_id }}">{{ ReadableId::order($stuck->public_id) }}</code>
                                    <span class="sr-only">{{ $stuck->public_id }}</span>
                                </td>
                                <td><strong>{{ $stuck->currency === 'INR' ? '₹' : $stuck->currency.' ' }}{{ PlanPrice::formatIndian((int) $stuck->amount_minor) }}</strong></td>
                                <td>{{ $stuck->received_at ? \Illuminate\Support\Carbon::parse($stuck->received_at)->format('d M Y') : '—' }}</td>
                                <td>
                                    @if($stuck->inbox_status === 'failed')
                                        <x-badge tone="warning">Not applied · needs action</x-badge>
                                    @else
                                        <x-badge tone="warning">Retrying · attempt {{ (int) $stuck->attempts }} of 8</x-badge>
                                    @endif
                                </td>
                                <td>
                                    <form method="post" action="{{ route('platform.manual-payments.captures.retry', $stuck->public_id) }}">
                                        @csrf
                                        <button type="submit" class="button">Retry now</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <section class="card">
        <header class="table-toolbar">
            <div>
                <h2>Razorpay payments</h2>
                <p class="muted">Online Razorpay checkouts verified via webhook and merchant settlement checks.</p>
            </div>
        </header>
        <div class="table-scroll" role="region" aria-label="Scrollable verified Razorpay payments" tabindex="0">
            <table class="directory-table table-wide">
                <thead>
                    <tr>
                        <th scope="col">Company</th>
                        <th scope="col">Order</th>
                        <th scope="col">Amount</th>
                        <th scope="col">Captured</th>
                        <th scope="col">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($captured as $payment)
                        @php
                            $currencyPrefix = $payment->currency === 'INR' ? '₹' : $payment->currency.' ';
                            $readableOrd = ReadableId::order($payment->public_id);
                        @endphp
                        <tr>
                            <th scope="row"><strong>{{ $payment->company_name }}</strong></th>
                            <td>
                                <code class="plan-code-pill" title="{{ $payment->public_id }}">{{ $readableOrd }}</code>
                                <span class="sr-only">{{ $payment->public_id }}</span>
                            </td>
                            <td><strong>{{ $currencyPrefix }}{{ PlanPrice::format((int) $payment->amount_minor) }}</strong></td>
                            <td>{{ $payment->created_at ? \Illuminate\Support\Carbon::parse($payment->created_at)->format('d M Y') : '—' }}</td>
                            <td><x-badge tone="success">Captured · {{ ucfirst($payment->provider_mode) }}</x-badge></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5"><x-empty-state title="No verified Razorpay payments.">Completed Razorpay checkouts appear here automatically after settlement verification.</x-empty-state></td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($captured->total() > 0)
            <footer class="table-footer">{{ $captured->appends(['company_search' => $search])->links('components.directory-pagination') }}</footer>
        @endif
    </section>

    @include('platform.manual-payments.review-drawer')
@endcomponent
