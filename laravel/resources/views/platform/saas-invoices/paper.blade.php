{{-- The subscription invoice as paper: SaaS Admin, the web page behind the emailed link, and the PDF where
     Chromium is available. Facts come ready from SaasInvoiceDocument::paper(). --}}
@php
    $brand = $paper['brand'];
    $seller = $paper['seller'];
    $buyer = $paper['buyer'];
    $contact = $paper['contact'];
@endphp
<article class="si-paper" data-paper="{{ $paper['colors']['theme'] }}" aria-label="Invoice {{ $paper['number'] }}">
    <header class="si-head">
        <div class="si-brand">
            @if($brand['logo'])
                <img class="si-logo" src="{{ $brand['logo'] }}" alt="{{ $brand['name'] }}">
            @else
                <span class="si-mark" aria-hidden="true">{{ $brand['mark'] }}</span>
                <div>
                    <strong class="si-brand-name">{{ $brand['name'] }}</strong>
                    <p>{{ $brand['tagline'] }}</p>
                </div>
            @endif
        </div>
        <div class="si-doc">
            <img class="si-art" src="{{ \App\Support\DocumentImage::drawing('room') }}" alt="">
            <div class="si-title" role="heading" aria-level="2">{{ $paper['title'] }}</div>
            <p class="si-number">{{ $paper['number'] }}</p>
            <span class="si-status is-{{ $paper['tone'] }}">{{ $paper['status'] }}</span>
        </div>
    </header>

    <div class="si-body">
        @if($paper['cancelled'])
            <p class="si-void"><b>Cancelled on {{ $paper['cancelled']['at'] }}</b>@if($paper['cancelled']['reason'] !== '') · {{ $paper['cancelled']['reason'] }}@endif</p>
        @endif

        <div class="si-parties">
            <section>
                <div class="si-label" role="heading" aria-level="3">Billed to</div>
                <strong class="si-name">{{ $buyer['name'] }}</strong>
                @if($buyer['contact'])<p>Attn: {{ $buyer['contact'] }}</p>@endif
                @if($buyer['address'] !== '')<p>{{ $buyer['address'] }}</p>@endif
                @foreach($buyer['reach'] as $reach)<p>{{ $reach }}</p>@endforeach
                @if($buyer['gstin'])<p>GSTIN <b>{{ $buyer['gstin'] }}</b></p>@endif
                @if($buyer['supply'])<p>Place of supply: {{ $buyer['supply'] }}</p>@endif
            </section>
            <section>
                <div class="si-label" role="heading" aria-level="3">From</div>
                <strong class="si-name">{{ $seller['name'] ?? $brand['name'] }}</strong>
                @foreach($contact as $kind => $value)
                    @if($kind !== 'site')<p>{{ $value }}</p>@endif
                @endforeach
                @if($seller)<p>GSTIN <b>{{ $seller['gstin'] }}</b> · {{ $seller['state'] }}</p>@endif
            </section>
            <section class="si-facts">
                <div class="si-label" role="heading" aria-level="3">Invoice details</div>
                <dl>
                    <div><dt>Invoice date</dt><dd>{{ $paper['issued'] }}</dd></div>
                    <div><dt>Billing cycle</dt><dd>{{ $paper['item']['cycle'] }}</dd></div>
                    <div><dt>Status</dt><dd>{{ $paper['status'] }}</dd></div>
                    <div class="si-facts-total"><dt>Net paid</dt><dd>{{ $paper['net'] }}</dd></div>
                </dl>
            </section>
        </div>

        <table class="si-items">
            <thead>
                <tr>
                    <th scope="col">Description</th>
                    <th scope="col">Billing cycle</th>
                    <th scope="col" class="si-num">Qty</th>
                    <th scope="col" class="si-num">Rate</th>
                    <th scope="col" class="si-num">Amount</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td data-label="Description"><strong>{{ $paper['item']['name'] }}</strong><small>{{ $paper['item']['note'] }}</small>@if($paper['item']['code'])<small>{{ $paper['item']['code'] }}</small>@endif</td>
                    <td data-label="Billing cycle">{{ $paper['item']['cycle'] }}</td>
                    <td data-label="Qty" class="si-num">1</td>
                    <td data-label="Rate" class="si-num">{{ $paper['item']['amount'] }}</td>
                    <td data-label="Amount" class="si-num"><b>{{ $paper['item']['amount'] }}</b></td>
                </tr>
            </tbody>
        </table>

        <div class="si-lower">
            <section class="si-payment is-{{ $paper['tone'] }}">
                <div class="si-label" role="heading" aria-level="3">Payment details</div>
                <dl>
                    @foreach($paper['payment'] as $label => $value)
                        <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                    @endforeach
                </dl>
            </section>
            <section class="si-totals" aria-label="Totals">
                <dl>
                    @foreach($paper['rows'] as [$label, $value])
                        <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                    @endforeach
                    <div class="si-net"><dt>Net paid</dt><dd>{{ $paper['net'] }}</dd></div>
                </dl>
                @if($paper['words'])<p class="si-words"><b>In words:</b> {{ $paper['words'] }}</p>@endif
            </section>
        </div>

        <div class="si-close">
            <div>
                <div class="si-label" role="heading" aria-level="3">Notes</div>
                @foreach($paper['notes'] as $note)
                    <p>{{ $note }}</p>
                @endforeach
            </div>
            <div class="si-sign">
                <span>For {{ $seller['name'] ?? $brand['name'] }}</span>
                @if($brand['signature'])<img src="{{ $brand['signature'] }}" alt="Signature">@endif
                <strong>Authorized signatory</strong>
            </div>
        </div>
    </div>

    <footer class="si-foot">
        <img class="si-art" src="{{ \App\Support\DocumentImage::drawing('dining') }}" alt="">
        <div class="si-foot-brand">
            <strong>{{ $brand['name'] }}</strong>
            <p>{{ $seller ? 'GSTIN '.$seller['gstin'] : 'Invoice ID '.$paper['number'] }}</p>
            <p>Thank you for your business.</p>
        </div>
        @if(isset($contact['address']))
            <div class="si-foot-address"><span>Address</span><p>{{ $contact['address'] }}</p></div>
        @endif
        @if(isset($contact['phone']) || isset($contact['email']) || isset($contact['site']))
            <div>
                <span>Contact</span>
                @foreach(['phone', 'email', 'site'] as $kind)
                    @if(isset($contact[$kind]))<p>{{ $contact[$kind] }}</p>@endif
                @endforeach
            </div>
        @endif
    </footer>
</article>
