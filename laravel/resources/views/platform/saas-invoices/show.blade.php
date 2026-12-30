@use('App\Domain\Entitlements\PlanPrice')
@use('App\Support\DisplayTime')
@use('App\Support\FriendlyUrl')

@php
    $companySlug = FriendlyUrl::slug($invoice->company_name);
    $routeKey = $companySlug !== '' ? $invoice->number.'-'.$companySlug : $invoice->number;
    $isCancelled = $paper['cancelled'] !== null;
    $netMinor = $isCancelled ? 0 : max(0, (int) $invoice->amount_minor - $refunded);
@endphp
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Subscription invoice · '.$paper['number'], 'description' => 'Settled SaaS subscription invoice, downloadable A4 PDF, and refund ledger.'])
    @slot('pageBeforeHeading')
        <div class="company-back no-print">
            <a class="button" href="{{ route('platform.saas-invoices.index') }}"><x-icon name="back" />All invoices</a>
        </div>
    @endslot
    @slot('pageActions')
        <div class="row no-print">
            <a class="button button-primary" data-no-soft-nav href="{{ route('platform.saas-invoices.pdf', [$routeKey, 'download' => 1]) }}"><x-icon name="download" />Download PDF</a>
            <x-button type="button" data-print-page><x-icon name="download" />Print / Save PDF</x-button>
            @unless($companyDeleted)
                <form method="post" action="{{ route('platform.saas-invoices.email', $invoice->number) }}" data-submit-once>
                    @csrf
                    <x-button><x-icon name="mail" />Email to company</x-button>
                </form>
            @endunless
            <a class="button" data-no-soft-nav href="{{ $webLink }}" target="_blank" rel="noopener"><x-icon name="link" />Open web link</a>
            <x-button type="button" data-copy-text="{{ $webLink }}" aria-live="polite"><x-icon name="copy" />Copy link</x-button>
            <a class="button" href="{{ route('platform.saas-payments.index') }}"><x-icon name="card" />Payments</a>
            @can('manage', \App\Domain\Identity\Models\PlatformUser::class)
                @if(! $isCancelled && $refunded === 0 && ($pendingRefundMinor ?? 0) === 0)
                    <x-button type="button" data-dialog-open="cancel-invoice-drawer"><x-icon name="ban" />Cancel / Void</x-button>
                @endif
            @endcan
        </div>
    @endslot

    {{-- Why a cancellation was refused. It is shown on the page because the cancel drawer is not offered any more once the invoice is cancelled or has a refund. --}}
    @error('cancel_reason')
        <div class="notice notice-error no-print" role="alert">{{ $message }}</div>
    @enderror
    @error('invoice_email')
        <div class="notice notice-error no-print" role="alert">{{ $message }}</div>
    @enderror

    <div class="no-print">
        <x-kpi-cards aria-label="Invoice summary" :items="[
            ['label' => 'Paid', 'value' => $invoice->currency.' '.PlanPrice::format((int) $invoice->amount_minor), 'note' => 'Original settled amount', 'icon' => 'card'],
            ['label' => 'Refunded', 'value' => $invoice->currency.' '.PlanPrice::format($refunded), 'note' => 'Approved refunds', 'icon' => 'history'],
            ['label' => 'Net', 'value' => $invoice->currency.' '.PlanPrice::format($netMinor), 'note' => 'Retained invoice total', 'icon' => 'chart'],
            ['label' => 'Available for refund', 'value' => $invoice->currency.' '.PlanPrice::format($available), 'note' => 'Remaining refundable balance', 'icon' => 'file'],
        ]" />
    </div>

    {{-- What happened to the email of this invoice. It leaves by itself when the payment is settled. --}}
    <p class="saas-inv-mail no-print">
        <x-icon name="mail" />
        @if($companyDeleted)
            Company deleted. The invoice shows its details from that day and cannot be emailed any more.
        @elseif(! $canSend)
            Emails are not set up yet, so this one waits. Switch SMTP on under Settings &gt; SMTP and it leaves by itself.
        @elseif($lastEmail === null)
            Not emailed to the company yet.
        @elseif($lastEmail->state === 'sent')
            Emailed to the company on {{ DisplayTime::format($lastEmail->updated_at) }}, with a link to view, print and download it.
        @elseif(in_array($lastEmail->state, ['pending', 'sending'], true))
            The email to the company is on its way.
        @else
            The last email did not go out: {{ $lastEmail->last_error ?: 'the mail server did not confirm it' }}
        @endif
    </p>

    <section class="saas-inv-card" aria-label="Invoice document preview">
        @include('platform.saas-invoices.paper')
    </section>

    @if($available > 0)
        <div class="no-print">
            <x-card title="Record a completed refund" description="Record an already-processed Razorpay or offline refund for second-reviewer approval.">
                @if($invoice->channel === 'razorpay')
                    <p class="muted">Enter the ID of a processed Razorpay refund. The provider supplies the exact refund amount.</p>
                @else
                    <p class="muted">Enter the reference and amount of the refund already paid to the customer.</p>
                @endif
                <form method="post" action="{{ route('platform.saas-invoices.refunds.store', $invoice->number) }}" class="stack" data-submit-once>
                    @csrf
                    <input type="hidden" name="request_key" value="{{ $requestKey }}">
                    <div class="form-grid">
                        <x-input name="refund_reference" :label="$invoice->channel === 'razorpay' ? 'Razorpay refund ID' : 'Refund reference'" maxlength="80" required />
                        @if($invoice->channel !== 'razorpay')
                            <x-input name="amount" label="Refund amount (INR)" inputmode="decimal" maxlength="10" required />
                        @endif
                    </div>
                    <x-admin-password-confirm id="invoice-refund-admin-password" compact />
                    <div class="invoice-refund-actions"><x-button primary><x-icon name="check" />Record for review</x-button></div>
                </form>
            </x-card>
        </div>
    @endif

    <div class="no-print">
        <x-card title="Refund history" description="Recorded refunds and dual-control approval status.">
            <div class="table-scroll" role="region" aria-label="Invoice refunds" tabindex="0">
                <table class="directory-table">
                    <thead><tr><th scope="col">Reference</th><th scope="col">Amount</th><th scope="col">Status</th><th scope="col">Review</th></tr></thead>
                    <tbody>
                        @forelse($refunds as $refund)
                            <tr>
                                <th scope="row"><code>{{ $refund->reference }}</code></th>
                                <td><strong>{{ $invoice->currency }} {{ PlanPrice::format((int) $refund->amount_minor) }}</strong></td>
                                <td><x-badge :tone="$refund->state === 'approved' ? 'success' : 'neutral'">{{ ucfirst($refund->state) }}</x-badge></td>
                                <td>
                                    @if($refund->state === 'pending')
                                        @php $ownRefund = (int) $refund->recorded_by === $account->id; @endphp
                                        <form method="post" action="{{ route('platform.saas-invoices.refunds.review', [$invoice->number, $refund->public_id]) }}" class="stack">
                                            @csrf
                                            @if(app(\App\Domain\Platform\Actions\PlatformSettings::class)->requiresPlatformPassword() && (int) session('password_confirmed_at') < now()->subMinutes(5)->timestamp)
                                                <input type="password" name="admin_password" autocomplete="current-password" placeholder="Admin password" required aria-label="Admin password">
                                            @endif
                                            <div class="row">
                                                @if(! $ownRefund || $soleReviewer)
                                                    <x-button name="decision" value="approve" :aria-label="'Approve refund '.$refund->reference">Approve</x-button>
                                                @endif
                                                <x-button name="decision" value="reject" :aria-label="'Reject refund '.$refund->reference">Reject</x-button>
                                            </div>
                                        </form>
                                        @if($ownRefund)<small class="muted">{{ $soleReviewer ? 'You recorded this refund. You are the only finance reviewer, so you can approve it yourself.' : 'Awaiting another finance reviewer' }}</small>@endif
                                    @else
                                        <span class="muted">—</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4"><x-empty-state title="No refunds for this invoice">Refund records will appear here when a completed refund is recorded for review.</x-empty-state></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($refunds->hasPages())
                <div class="table-footer">{{ $refunds->links('components.directory-pagination') }}</div>
            @endif
        </x-card>
    </div>

    @can('manage', \App\Domain\Identity\Models\PlatformUser::class)
        @if(! $isCancelled && $refunded === 0 && ($pendingRefundMinor ?? 0) === 0)
            <x-drawer id="cancel-invoice-drawer" title="Cancel / void SaaS invoice" description="Voiding marks this invoice cancelled in the billing audit trail and excludes it from settled revenue totals." icon-close>
                <form id="cancel-invoice-form" method="post" action="{{ route('platform.saas-invoices.cancel', $invoice->number) }}" class="stack" data-submit-once>
                    @csrf
                    <input type="hidden" name="request_key" value="{{ $requestKey }}">
                    <label class="field">Cancellation reason *
                        <textarea name="cancel_reason" rows="3" minlength="5" maxlength="300" required placeholder="e.g. Duplicate manual entry recorded in error">{{ old('cancel_reason') }}</textarea>
                    </label>
                    <x-admin-password-confirm id="cancel-invoice-admin-password" compact always />
                </form>
                <x-slot:footer>
                    <x-button type="button" data-dialog-close>Keep invoice</x-button>
                    <x-button primary form="cancel-invoice-form"><x-icon name="ban" />Confirm cancellation</x-button>
                </x-slot:footer>
            </x-drawer>
        @endif
    @endcan
@endcomponent
