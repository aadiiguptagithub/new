@use('App\Domain\Boq\QuotationSheet')
@use('App\Support\DocumentImage')
<section class="qa4-sheet qa4-closing" data-quote-template="{{ $tpl }}" aria-label="Terms and acceptance">
    <header class="qa4-closing-head">
        <div>
            <span class="qa4-eyebrow">{{ $company['name'] }}</span>
            <div class="qa4-closing-title" role="heading" aria-level="2">Terms &amp; Conditions</div>
        </div>
        <p>{{ $snapshot['number'] }}<br>{{ $recipient['name'] }}</p>
    </header>

    <ol class="qa4-terms-list">
        @foreach(QuotationSheet::terms($snapshot, $dateLabel) as $term)
            <li>{{ $term }}</li>
        @endforeach
    </ol>

    <section class="qa4-accept" aria-label="Approval signatures">
        <div class="qa4-accept-lead">
            <span class="qa4-label">Acceptance</span>
            <p>By signing below the client accepts this quotation of <strong>{{ $grandTotal }}</strong> and the terms above.</p>
        </div>
        <div class="qa4-signatures">
            <div class="qa4-sig-box">
                <span class="qa4-sig-line">@if($signature ?? null)<img src="{{ $signature }}" alt="Signature of {{ $company['name'] }}">@endif</span>
                <strong>{{ $company['name'] }}</strong>
                <small>Authorized Studio Signatory</small>
            </div>
            <div class="qa4-sig-box">
                <span class="qa4-sig-line"></span>
                <strong>{{ $recipient['name'] }}</strong>
                <small>Client Acceptance &amp; Date</small>
            </div>
        </div>
    </section>

    <section class="qa4-contact" aria-label="Contact">
        <div>
            <strong>{{ $company['name'] }}</strong>
            @if(filled($company['tagline'] ?? null))<p>{{ $company['tagline'] }}</p>@endif
            @if(filled($company['address'] ?? null))<p>{{ $company['address'] }}</p>@endif
        </div>
        @if(filled($company['phone'] ?? null) || filled($company['email'] ?? null))
            <div>
                <span>Questions about this quotation?</span>
                @foreach(array_filter([$preparedBy ?? null, $company['phone'] ?? null, $company['email'] ?? null]) as $line)<p>{{ $line }}</p>@endforeach
            </div>
        @endif
        <img src="{{ DocumentImage::drawing('dining') }}" alt="">
    </section>

    @include('workspace.quotations.paper.foot')
</section>
