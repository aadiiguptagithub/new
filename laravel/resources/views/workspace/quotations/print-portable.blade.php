{{-- The quotation for the PHP PDF writer, used where the server cannot run Chromium (shared hosting): the same pages
     as document.blade.php with the same numbers (QuotationSheet), on plain tables, for that writer has no flex or grid.
     The ₹ sign comes from the small "rupee" font. PhpPdf writes the page numbers. --}}
@use('App\Domain\Boq\QuotationSheet')
@use('App\Domain\Boq\QuotationTemplates')
@use('App\Domain\Entitlements\PlanPrice')
@use('App\Domain\Tenancy\ClientTheme')
@use('App\Domain\Tenancy\PaperColors')
@use('App\Support\AmountInWords')
@use('App\Support\DocumentImage')
@use('Carbon\CarbonImmutable')
@php
    $company = $snapshot['company'];
    $recipient = $snapshot['recipient'];
    $amounts = $snapshot['totals'];
    $money = fn (int $minor) => '₹'.PlanPrice::formatIndian($minor);
    $dateLabel = fn ($date) => CarbonImmutable::parse($date)->format('d M Y');
    $grandTotal = $money((int) $amounts['grand_total_minor']);
    $validUntil = filled($snapshot['quote_valid_until'] ?? null) ? $dateLabel($snapshot['quote_valid_until']) : null;
    $rooms = QuotationSheet::rooms($snapshot);
    $size = QuotationSheet::size($snapshot);
    $preparedBy ??= null;
    $design = QuotationTemplates::all()[QuotationTemplates::normalize($templateKey ?? null)];
    $dark = $design['head'] === 'dark';
    $colors ??= PaperColors::of(ClientTheme::Ivory);
    ['main' => $main, 'deep' => $deep, 'soft' => $soft, 'line' => $rule] = $colors;
    // The PHP writer reads PNG, JPEG and GIF; any other format is left out and the name stands alone.
    $readable = fn (?string $picture): ?string => is_string($picture) && extension_loaded('gd') && preg_match('#\Adata:image/(?:png|jpe?g|gif);base64,#', $picture) === 1 ? $picture : null;
    $logo = $readable($companyLogo ?? null);
    $sign = $readable($signature ?? null);
    $facts = array_filter(['Quotation no.' => $snapshot['number'], 'Version' => 'V'.$snapshot['edition'], 'Issued on' => $dateLabel($snapshot['date']), 'Valid until' => $validUntil]);
    $terms = QuotationSheet::terms($snapshot, $dateLabel);
    // Few terms: the signatures stand at the foot of the page. Many: they follow the terms, on the next page if need be.
    $short = array_sum(array_map(fn (string $term): int => 21 + 18 * (int) ceil(mb_strlen($term) / 88), $terms)) < 520;
    $long = mb_strlen($snapshot['title']) > 60;
@endphp
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>{{ $snapshot['number'] }}</title>
<style>
@page { margin: 46px 45px 62px; }
@page :first { margin: 0; }
body { margin: 0; font-family: outfit, rupee, "DejaVu Sans"; font-size: 10.5px; line-height: 1.35; color: #1e2433; }
table { width: 100%; border-collapse: collapse; }
td, th { padding: 0; vertical-align: top; text-align: left; }
p { margin: 0; }
.muted { color: #5a6475; }
.num { text-align: right; white-space: nowrap; }
.b { font-weight: 600; }
.label { font-size: 9.5px; color: #5a6475; padding-bottom: 2px; }

.cover { position: relative; width: 794px; height: 1121px; page-break-after: always; }
.cover .rail { position: absolute; left: 0; top: 0; width: 12px; height: 1121px; background: {{ $main }}; }
.cover .rule { height: 7px; background: {{ $main }}; }
.cover-head { height: 118px; padding: 0 45px; }
.cover-head td { height: 118px; vertical-align: middle; }
.cover-head img { max-width: 220px; max-height: 70px; }
.cover-head .mark { width: 54px; height: 40px; padding: 7px 0; border-radius: 13px; background: {{ $main }}; color: #ffffff; font-size: 25px; font-weight: bold; line-height: 1; text-align: center; }
.cover-head .name { font-size: 20px; font-weight: 600; line-height: 1.1; }
.cover-banner { width: 794px; height: 447px; background: {{ $deep }}; }
.cover-banner img { width: 794px; height: 447px; }
.cover-band { background: {{ $deep }}; color: #ffffff; }
.cover-band td { height: 160px; vertical-align: middle; }
.cover-band .title { padding: 0 26px 6px 45px; }
.cover-band .name { font-size: {{ $long ? '18px' : '27px' }}; font-weight: 600; line-height: 1.12; padding: 5px 0 8px; }
.cover-band .total { width: 218px; padding: 0 22px 6px 26px; background: {{ $main }}; }
.cover-band .total .sum { font-size: 23px; font-weight: 600; line-height: 1.1; padding: 3px 0 5px; }
.people { margin: 32px 45px 26px; width: 704px; }
.people td { width: 50%; height: 88px; }
.people .in { border-left: 3px solid {{ $main }}; padding: 0 20px 4px 15px; }
.people .who { font-size: 15.5px; font-weight: 600; line-height: 1.2; padding-bottom: 3px; }
.facts { margin: 0 45px; width: 704px; border-top: 1px solid {{ $rule }}; border-bottom: 1px solid {{ $rule }}; }
.facts td { padding: 11px 14px 13px 0; }
.facts .value { font-size: 13px; font-weight: 600; }
.cover-foot { position: absolute; left: 45px; bottom: 24px; width: 704px; }
.cover-foot td { vertical-align: bottom; }

.head { border-bottom: 2px solid {{ $main }}; }
.head td { padding-bottom: 14px; }
.head img { max-width: 150px; max-height: 44px; margin-bottom: 6px; }
.head .studio { font-size: 15px; font-weight: 600; }
.head .doc { font-size: 23px; font-weight: 600; line-height: 1; text-align: right; }
.parties { margin-top: 16px; background: {{ $soft }}; border-radius: 8px; }
.parties td { width: 33.33%; padding: 11px 13px 13px; }
.parties .who { font-size: 12px; font-weight: 600; }
.items { margin-top: 18px; }
.items th { padding: 6px 8px 9px; font-size: 10px; font-weight: 600; background: {{ $dark ? $deep : $soft }}; color: {{ $dark ? '#ffffff' : '#1e2433' }}; }
.items td { padding: 7px 8px 9px; border-bottom: 1px solid {{ $rule }}; }
.items .room td { padding: 9px 8px 10px; font-size: 11.5px; font-weight: 600; color: {{ $main }}; border-bottom: 1px solid {{ $main }}; }
.items .room .count { font-size: 10px; font-weight: 400; color: #5a6475; }
.items .name { font-weight: 600; }
.items .spec { font-size: 9.5px; color: #5a6475; }
.col-n { width: 4%; } .col-u { width: 9%; } .col-q { width: 9%; } .col-r { width: 14%; } .col-a { width: 16%; }
.stages { margin-top: 20px; page-break-inside: avoid; }
.stages th { padding: 6px 8px 8px; font-weight: 600; border-bottom: 1px solid {{ $main }}; }
.stages td { padding: 6px 8px 8px; border-bottom: 1px solid {{ $rule }}; }
.lower { margin-top: 22px; page-break-inside: avoid; }
.lower .left { width: 52%; padding-right: 26px; }
.sums td { padding: 4px 0 6px; border-bottom: 1px solid {{ $rule }}; }
.net { margin-top: 9px; border-radius: 8px; background: {{ $main }}; color: #ffffff; }
.net td { padding: 9px 13px 12px; font-size: 16px; font-weight: bold; line-height: 1.1; }
.net .cap { font-size: 11.5px; font-weight: 600; padding-top: 12px; }

.closing { position: relative; page-break-before: always; @if($short) height: 990px; @endif }
.terms { margin-top: 10px; }
.terms td { padding: 8px 0 11px; border-bottom: 1px solid {{ $rule }}; font-size: 11.5px; line-height: 1.45; }
.terms .n { width: 38px; font-size: 13px; font-weight: 600; line-height: 1.2; color: {{ $main }}; }
tr { page-break-inside: avoid; }
.end { page-break-inside: avoid; @if($short) position: absolute; left: 0; bottom: 0; width: 100%; @else margin-top: 30px; @endif }
.accept { padding: 14px 20px 18px; border-radius: 9px; background: {{ $soft }}; }
.accept .space { height: 58px; vertical-align: bottom; }
.accept .space img { max-width: 180px; max-height: 54px; }
.accept .line { border-top: 1px solid #5a6475; padding-top: 5px; }
.contact { position: relative; height: 98px; margin-top: 16px; padding: 14px 20px 0; border-radius: 9px; background: {{ $deep }}; color: #dfe3e8; }
.contact .from { font-size: 14px; font-weight: 600; color: #ffffff; }
.contact img { position: absolute; right: 22px; bottom: 0; width: 88px; height: 98px; }
</style>
</head>
<body>
<div class="cover">
    @if(in_array($design['edge'], ['top', 'band', 'frame'], true))<div class="rule"></div>@endif
    <div class="cover-head">
        <table>
            <tr>
                <td>@if($logo)<img src="{{ $logo }}" alt="">@else<div class="mark">{{ mb_strtoupper(mb_substr(trim((string) $company['name']), 0, 1)) }}</div>@endif</td>
                <td style="text-align: right;"><div class="name">{{ $company['name'] }}</div>@if(filled($company['tagline'] ?? null))<div class="muted">{{ $company['tagline'] }}</div>@endif</td>
            </tr>
        </table>
    </div>
    <div class="cover-banner"><img src="{{ $readable($banner ?? null) ?? DocumentImage::drawing('interior') }}" alt=""></div>
    <div class="cover-band">
        <table>
            <tr>
                <td class="title"><div>Interior proposal &amp; quotation</div><div class="name">{{ $snapshot['title'] }}</div><div>{{ $size }}</div></td>
                <td class="total"><div>Grand total</div><div class="sum">{{ $grandTotal }}</div>@if((int) $amounts['tax_minor'] + (int) $amounts['charge_tax_minor'] > 0)<div>Including GST</div>@endif</td>
            </tr>
        </table>
    </div>
    <table class="people">
        <tr>
            <td><div class="in"><div class="label">Prepared for</div><div class="who">{{ $recipient['name'] }}</div>
                @foreach(array_filter([$recipient['phone'] ?? null, $recipient['email'] ?? null]) as $line)<div class="muted">{{ $line }}</div>@endforeach</div></td>
            <td><div class="in"><div class="label">Prepared by</div><div class="who">{{ $preparedBy ?? $company['name'] }}</div>
                @foreach(array_filter([$preparedBy === null || $preparedBy === $company['name'] ? null : $company['name'], $company['phone'] ?? null, $company['email'] ?? null]) as $line)<div class="muted">{{ $line }}</div>@endforeach</div></td>
        </tr>
    </table>
    <table class="facts">
        <tr>
            @foreach($facts as $label => $value)<td style="width: {{ round(100 / count($facts), 2) }}%;"><div class="label">{{ $label }}</div><div class="value">{{ $value }}</div></td>@endforeach
        </tr>
    </table>
    <table class="cover-foot">
        <tr><td class="muted" style="padding-right: 30px;">{{ $company['address'] ?? '' }}</td><td class="num b">{{ QuotationSheet::identity($snapshot) }}</td></tr>
    </table>
    @if($design['edge'] === 'rail')<div class="rail"></div>@endif
</div>

<table class="head">
    <tr>
        <td style="width: 62%;">
            @if($logo)<img class="logo" src="{{ $logo }}" alt=""><br>@endif
            <span class="studio">{{ $company['name'] }}</span>
            @foreach(array_filter([$company['address'] ?? null, implode(' · ', array_filter([$company['phone'] ?? null, $company['email'] ?? null])), filled($company['gstin'] ?? null) ? 'GSTIN '.$company['gstin'] : null]) as $line)<br><span class="muted">{{ $line }}</span>@endforeach
        </td>
        <td class="num">
            <div class="doc">Quotation</div>
            <div class="b" style="padding: 7px 0 2px;">{{ $snapshot['number'] }} · V{{ $snapshot['edition'] }}</div>
            <div class="muted">Issued {{ $dateLabel($snapshot['date']) }}</div>
            @if($validUntil)<div class="muted">Valid until {{ $validUntil }}</div>@endif
        </td>
    </tr>
</table>

<div class="parties">
    <table>
        <tr>
            <td><div class="label">Prepared for</div><div class="who">{{ $recipient['name'] }}</div><div class="muted">{{ implode(' · ', array_filter([$recipient['email'] ?? null, $recipient['phone'] ?? null])) }}</div></td>
            <td><div class="label">Project scope</div><div class="who">{{ $snapshot['title'] }}</div><div class="muted">{{ $size }}</div></td>
            <td><div class="label">Grand total</div><div class="who">{{ $grandTotal }}</div><div class="muted">{{ $statusLabel ?? 'Quotation' }}</div></td>
        </tr>
    </table>
</div>

<table class="items">
    <thead>
        <tr>
            <th class="col-n">#</th>
            <th>Scope &amp; specification</th>
            <th class="col-u">Unit</th>
            <th class="col-q num">Qty</th>
            <th class="col-r num">Rate</th>
            <th class="col-a num">Amount</th>
        </tr>
    </thead>
    <tbody>
        @foreach($rooms as $room)
            <tr class="room">
                <td colspan="5">{{ $room['name'] }} <span class="count">· {{ count($room['lines']) }} {{ \Illuminate\Support\Str::plural('item', count($room['lines'])) }}</span></td>
                <td class="num">{{ $money($room['total_minor']) }}</td>
            </tr>
            @foreach($room['lines'] as $line)
                <tr>
                    <td class="muted">{{ $line['number'] }}</td>
                    <td><span class="name">{{ $line['name'] }}</span>@if($line['specification'])<br><span class="spec">{{ $line['specification'] }}</span>@endif</td>
                    <td>{{ $line['unit'] }}</td>
                    <td class="num">{{ $line['quantity'] }}</td>
                    <td class="num">{{ $line['rate_minor'] === null ? '—' : $money($line['rate_minor']) }}</td>
                    <td class="num b">{{ $money($line['amount_minor']) }}</td>
                </tr>
            @endforeach
        @endforeach
    </tbody>
</table>

@if(! empty($snapshot['payment_schedule']) && is_array($snapshot['payment_schedule']))
    <table class="stages">
        <thead><tr><th style="width: 13%;">Stage</th><th>Payment schedule &amp; milestones</th><th class="num" style="width: 14%;">Share</th><th class="num" style="width: 20%;">Amount</th></tr></thead>
        <tbody>
            @foreach($snapshot['payment_schedule'] as $index => $milestone)
                <tr>
                    <td class="muted">Stage {{ $index + 1 }}</td>
                    <td class="b">{{ $milestone['label'] }}</td>
                    <td class="num">{{ $milestone['percent'] }}%</td>
                    <td class="num b">{{ $money((int) ($milestone['amount_minor'] ?? 0)) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif

<table class="lower">
    <tr>
        <td class="left">
            <div class="label">Summary by space</div>
            <table class="sums">
                @foreach($rooms as $room)<tr><td class="muted">{{ $room['name'] }}</td><td class="num b">{{ $money($room['total_minor']) }}</td></tr>@endforeach
            </table>
            <div class="label" style="padding-top: 9px;">Amount in words</div>
            <div class="b">{{ AmountInWords::rupees((int) $amounts['grand_total_minor']) }}</div>
        </td>
        <td>
            <table class="sums" style="margin-top: 14px;">
                @foreach(QuotationSheet::totals($snapshot, $money) as [$label, $amount])<tr><td class="muted">{{ $label }}</td><td class="num b">{{ $amount }}</td></tr>@endforeach
            </table>
            <div class="net"><table><tr><td class="cap">Grand total</td><td class="num">{{ $grandTotal }}</td></tr></table></div>
        </td>
    </tr>
</table>

<div class="closing">
    <table class="head">
        <tr>
            <td><div class="muted">{{ $company['name'] }}</div><div class="doc" style="text-align: left; padding-top: 3px;">Terms &amp; Conditions</div></td>
            <td class="num muted" style="vertical-align: bottom;">{{ $snapshot['number'] }}<br>{{ $recipient['name'] }}</td>
        </tr>
    </table>
    <table class="terms">
        @foreach($terms as $index => $term)<tr><td class="n">{{ sprintf('%02d', $index + 1) }}</td><td>{{ $term }}</td></tr>@endforeach
    </table>
    <div class="end">
        <div class="accept">
            <div class="label">Acceptance</div>
            <div>By signing below the client accepts this quotation of <span class="b">{{ $grandTotal }}</span> and the terms above.</div>
            <table>
                <tr>
                    <td class="space" style="width: 46%;">@if($sign)<img src="{{ $sign }}" alt="">@endif</td>
                    <td style="width: 8%;"></td>
                    <td class="space"></td>
                </tr>
                <tr>
                    <td class="line"><span class="b">{{ $company['name'] }}</span><br><span class="muted">Authorized Studio Signatory</span></td>
                    <td></td>
                    <td class="line"><span class="b">{{ $recipient['name'] }}</span><br><span class="muted">Client Acceptance &amp; Date</span></td>
                </tr>
            </table>
        </div>
        <div class="contact">
            <img src="{{ DocumentImage::drawing('dining') }}" alt="">
            <table style="width: 520px;">
                <tr>
                    <td style="width: 300px; padding-right: 24px;"><div class="from">{{ $company['name'] }}</div>@foreach(array_filter([$company['tagline'] ?? null, $company['address'] ?? null]) as $line)<div>{{ $line }}</div>@endforeach</td>
                    <td>@if(filled($company['phone'] ?? null) || filled($company['email'] ?? null))<div class="b" style="color: #ffffff; padding: 2px 0 1px;">Questions about this quotation?</div>@foreach(array_filter([$preparedBy, $company['phone'] ?? null, $company['email'] ?? null]) as $line)<div>{{ $line }}</div>@endforeach @endif</td>
                </tr>
            </table>
        </div>
    </div>
</div>
</body>
</html>
