@use('App\Domain\Entitlements\PlanPrice')
@use('App\Support\FriendlyUrl')
@use('App\Support\ReadableId')

@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Refund review', 'description' => 'Review recorded subscription refunds by invoice.'])
    @slot('pageActions')
        @if(request('from') === 'payments')<a class="button" href="{{ route('platform.saas-payments.index') }}">All payments</a>@else<a class="button" href="{{ route('platform.saas-invoices.index') }}"><x-icon name="back" />All invoices</a>@endif
    @endslot

    <section class="card">
        <header class="table-toolbar">
            <div>
                <h2>Refund records</h2>
                <p class="muted">Every refund requires approval by a second finance reviewer.</p>
            </div>
        </header>
        <div class="table-scroll" role="region" aria-label="Subscription refunds" tabindex="0">
            <table class="directory-table">
                <thead>
                    <tr>
                        <th scope="col">Invoice</th>
                        <th scope="col">Company</th>
                        <th scope="col">Amount</th>
                        <th scope="col">Recorded</th>
                        <th scope="col">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($refunds as $refund)
                        @php
                            $companySlug = FriendlyUrl::slug($refund->company_name);
                            $routeKey = $companySlug !== '' ? $refund->number.'-'.$companySlug : $refund->number;
                            $readableInv = ReadableId::invoice($refund->number, $refund->issued_at, (int) $refund->invoice_id);
                        @endphp
                        <tr>
                            <th scope="row">
                                <a class="table-link-clean" href="{{ route('platform.saas-invoices.show', $routeKey) }}"><strong>{{ $readableInv }}</strong></a>
                                <span class="company-identifier muted">{{ $refund->number }}</span>
                            </th>
                            <td><strong>{{ $refund->company_name }}</strong></td>
                            <td><strong>{{ $refund->currency === 'INR' ? '₹' : $refund->currency.' ' }}{{ PlanPrice::formatIndian((int) $refund->amount_minor) }}</strong></td>
                            <td>{{ \Illuminate\Support\Carbon::parse($refund->created_at)->format('d M Y, H:i') }} UTC</td>
                            <td><x-badge :tone="$refund->state === 'approved' ? 'success' : 'neutral'">{{ ucfirst($refund->state) }}</x-badge></td>
                        </tr>
                    @empty
                        <tr><td colspan="5"><x-empty-state title="No subscription refunds recorded.">Recorded invoice refunds appear here for review.</x-empty-state></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($refunds->total() > 0)
            <footer class="table-footer">{{ $refunds->links('components.directory-pagination') }}</footer>
        @endif
    </section>
@endcomponent
