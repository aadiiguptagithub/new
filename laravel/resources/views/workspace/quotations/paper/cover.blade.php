@use('App\Domain\Boq\QuotationSheet')
@use('App\Support\DocumentImage')
<section class="qa4-sheet qa4-cover" data-quote-template="{{ $tpl }}" aria-label="Cover">
    <header class="qa4-cover-head">
        @if(filled($companyLogo ?? null))
            <img class="qa4-cover-logo" src="{{ $companyLogo }}" alt="">
        @else
            <span class="qa4-cover-mark" aria-hidden="true">{{ $monogram }}</span>
        @endif
        <div class="qa4-cover-studio">
            <strong>{{ $company['name'] }}</strong>
            @if(filled($company['tagline'] ?? null))<span>{{ $company['tagline'] }}</span>@endif
        </div>
    </header>

    {{-- The studio's own picture (Settings, Theme & Appearance), or a drawn room in the colour of the design. --}}
    <div class="qa4-cover-banner">
        <img src="{{ $banner ?? DocumentImage::drawing('interior') }}" alt="">
    </div>

    <div class="qa4-cover-band">
        <div class="qa4-cover-title">
            <span class="qa4-cover-eyebrow">Interior proposal &amp; quotation</span>
            <div @class(['qa4-cover-name', 'is-long' => mb_strlen($snapshot['title']) > 60]) role="heading" aria-level="2">{{ $snapshot['title'] }}</div>
            <span class="qa4-cover-size">{{ $size }}</span>
        </div>
        <div class="qa4-cover-total">
            <span>Grand total</span>
            <strong>{{ $grandTotal }}</strong>
            @if((int) $amounts['tax_minor'] + (int) $amounts['charge_tax_minor'] > 0)<span>Including GST</span>@endif
        </div>
    </div>

    <div class="qa4-cover-people">
        <div>
            <span class="qa4-cover-label">Prepared for</span>
            <strong>{{ $recipient['name'] }}</strong>
            @foreach(array_filter([$recipient['phone'] ?? null, $recipient['email'] ?? null]) as $line)<p>{{ $line }}</p>@endforeach
        </div>
        <div>
            <span class="qa4-cover-label">Prepared by</span>
            <strong>{{ $preparedBy ?? $company['name'] }}</strong>
            @foreach(array_filter([($preparedBy ?? null) === null || $preparedBy === $company['name'] ? null : $company['name'], $company['phone'] ?? null, $company['email'] ?? null]) as $line)<p>{{ $line }}</p>@endforeach
        </div>
    </div>

    <dl class="qa4-cover-facts">
        <div><dt>Quotation no.</dt><dd>{{ $snapshot['number'] }}</dd></div>
        <div><dt>Version</dt><dd>V{{ $snapshot['edition'] }}</dd></div>
        <div><dt>Issued on</dt><dd>{{ $dateLabel($snapshot['date']) }}</dd></div>
        @if($validUntil)<div><dt>Valid until</dt><dd>{{ $validUntil }}</dd></div>@endif
    </dl>

    <footer class="qa4-cover-foot">
        <span>{{ $company['address'] ?? '' }}</span>
        <span>{{ QuotationSheet::identity($snapshot) }}</span>
    </footer>
</section>
