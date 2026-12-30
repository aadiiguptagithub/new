@use('App\Domain\Boq\QuotationSheet')
@use('App\Support\AmountInWords')
@use('Illuminate\Support\Str')
@php
    $companyContact = implode(' · ', array_filter([$company['phone'] ?? null, $company['email'] ?? null]));
    $recipientContact = implode(' · ', array_filter([$recipient['email'] ?? null, $recipient['phone'] ?? null]));
@endphp
<section class="qa4-sheet" data-quote-template="{{ $tpl }}" aria-label="Items and totals">
    <header class="qa4-header">
        <div class="qa4-studio">
            {{-- The studio's own logo when it has uploaded one (Appearance), otherwise its initial. --}}
            @if(filled($companyLogo ?? null))
                <img class="qa4-logo" src="{{ $companyLogo }}" alt="{{ $company['name'] }}">
            @else
                <span class="qa4-mark" aria-hidden="true">{{ $monogram }}</span>
            @endif
            <div>
                <strong class="qa4-studio-name">{{ $company['name'] }}</strong>
                @if(filled($company['tagline'] ?? null))
                    <p class="qa4-studio-tag">{{ $company['tagline'] }}</p>
                @endif
                @if(filled($company['address'] ?? null))
                    <p class="qa4-studio-meta">{{ $company['address'] }}</p>
                @endif
                @if($companyContact)
                    <p class="qa4-studio-meta">{{ $companyContact }}</p>
                @endif
                @if(filled($company['gstin'] ?? null))
                    <p class="qa4-studio-meta">GSTIN {{ $company['gstin'] }}</p>
                @endif
            </div>
        </div>
        <div class="qa4-doc-badge">
            <div class="qa4-hero-heading">
                <span class="qa4-eyebrow">INTERIOR PROPOSAL &amp; QUOTATION</span>
                <h2 class="qa4-title">Quotation</h2>
            </div>
            <div class="qa4-ref-block">
                <strong class="qa4-number">{{ $snapshot['number'] }}</strong>
                <div class="qa4-meta-lines">
                    <span>Issued {{ $dateLabel($snapshot['date']) }}</span>
                    <span>V{{ $snapshot['edition'] }}</span>
                    @if($validUntil)
                        <span>Valid until {{ $validUntil }}</span>
                    @endif
                </div>
            </div>
        </div>
        <div class="qa4-hero-total" aria-label="Quotation grand total">
            <span class="qa4-hero-total-label">Grand total</span>
            <strong class="qa4-hero-total-value">{{ $grandTotal }}</strong>
        </div>
    </header>

    <section class="qa4-parties" aria-label="Client and project overview">
        <div class="qa4-party-card">
            <span class="qa4-label">Prepared for</span>
            <strong class="qa4-party-name">{{ $recipient['name'] }}</strong>
            @if($recipientContact)<p class="qa4-party-sub">{{ $recipientContact }}</p>@endif
        </div>
        <div class="qa4-party-card">
            <span class="qa4-label">Project scope</span>
            <strong class="qa4-party-name">{{ $snapshot['title'] }}</strong>
            <p class="qa4-party-sub">{{ $size }}</p>
        </div>
        <div class="qa4-party-card qa4-party-status">
            <span class="qa4-label">Proposal status</span>
            <strong class="qa4-party-name">{{ $statusLabel ?? 'Quotation' }}</strong>
            <p class="qa4-party-sub">Grand total {{ $grandTotal }}</p>
        </div>
    </section>

    <div class="qa4-total-banner" aria-label="Proposal total summary">
        <span class="qa4-total-banner-label">Grand total</span>
        <strong class="qa4-total-banner-value">{{ $grandTotal }}</strong>
    </div>

    <div class="qa4-table-wrap">
        <table class="qa4-table">
            <thead>
                <tr>
                    <th scope="col" class="qa4-col-num">#</th>
                    <th scope="col" class="qa4-col-desc">Scope &amp; specification</th>
                    <th scope="col" class="qa4-col-unit">Unit</th>
                    <th scope="col" class="qa4-col-qty">Qty</th>
                    <th scope="col" class="qa4-col-rate">Rate</th>
                    <th scope="col" class="qa4-col-amt">Amount</th>
                </tr>
            </thead>
            <tbody>
                @foreach($rooms as $room)
                    <tr class="qa4-room-row">
                        <td colspan="5">
                            <span class="qa4-room-pill">{{ $room['name'] }}</span>
                            <span class="qa4-room-count">{{ count($room['lines']) }} {{ Str::plural('item', count($room['lines'])) }}</span>
                        </td>
                        <td class="qa4-num qa4-room-total">{{ $money($room['total_minor']) }}</td>
                    </tr>
                    @foreach($room['lines'] as $line)
                        <tr class="qa4-item-row">
                            <td class="qa4-col-num">{{ $line['number'] }}</td>
                            <th scope="row" class="qa4-col-desc">
                                @if($line['image'])
                                    <div class="qa4-desc-media">
                                        <img class="qa4-line-thumb" src="{{ $line['image'] }}" alt="{{ $line['name'] }}" width="42" height="42" loading="lazy">
                                        <div class="qa4-desc-copy">
                                            <strong>{{ $line['name'] }}</strong>
                                            @if($line['specification'])
                                                <small>{{ $line['specification'] }}</small>
                                            @endif
                                        </div>
                                    </div>
                                @else
                                    <strong>{{ $line['name'] }}</strong>
                                    @if($line['specification'])
                                        <small>{{ $line['specification'] }}</small>
                                    @endif
                                @endif
                            </th>
                            <td class="qa4-col-unit" data-label="Unit">{{ $line['unit'] }}</td>
                            <td class="qa4-num qa4-col-qty" data-label="Qty">{{ $line['quantity'] }}</td>
                            <td class="qa4-num qa4-col-rate" data-label="Rate">{{ $line['rate_minor'] === null ? '—' : $money($line['rate_minor']) }}</td>
                            <td class="qa4-num qa4-col-amt" data-label="Amount">{{ $money($line['amount_minor']) }}</td>
                        </tr>
                    @endforeach
                @endforeach
            </tbody>
        </table>
    </div>

    @if(!empty($snapshot['payment_schedule']) && is_array($snapshot['payment_schedule']))
        <section class="qa4-milestones" aria-label="Payment milestones">
            <span class="qa4-label">Payment schedule &amp; milestones</span>
            <div class="qa4-milestone-grid">
                @foreach($snapshot['payment_schedule'] as $mIdx => $milestone)
                    <div class="qa4-milestone-card">
                        <div class="qa4-milestone-top">
                            <span class="qa4-milestone-step">Stage {{ $mIdx + 1 }}</span>
                            <span class="qa4-milestone-pct">{{ $milestone['percent'] }}%</span>
                        </div>
                        <strong class="qa4-milestone-name">{{ $milestone['label'] }}</strong>
                        <span class="qa4-milestone-amt">{{ $money((int) ($milestone['amount_minor'] ?? 0)) }}</span>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    <section class="qa4-summary-grid" aria-label="Commercial summary">
        <div class="qa4-spaces">
            <span class="qa4-label">Summary by space</span>
            <dl>
                @foreach($rooms as $room)
                    <div><dt>{{ $room['name'] }}</dt><dd>{{ $money($room['total_minor']) }}</dd></div>
                @endforeach
            </dl>
            <p class="qa4-words"><span>Amount in words</span>{{ AmountInWords::rupees((int) $amounts['grand_total_minor']) }}</p>
        </div>
        <dl class="qa4-totals">
            @foreach(QuotationSheet::totals($snapshot, $money) as [$label, $amount])
                <div><dt>{{ $label }}</dt><dd>{{ $amount }}</dd></div>
            @endforeach
            <div class="qa4-grand-total"><dt>Grand total</dt><dd>{{ $grandTotal }}</dd></div>
        </dl>
    </section>

    @include('workspace.quotations.paper.foot')
</section>
