{{-- The same invoice for the PHP PDF writer, used where the server has no Chromium (shared hosting).
     Plain tables only: that writer has no flex or grid. The ₹ sign comes from the small "rupee" font. --}}
@php
    $brand = $paper['brand'];
    $seller = $paper['seller'];
    $buyer = $paper['buyer'];
    $contact = $paper['contact'];
    ['main' => $main, 'deep' => $deep, 'light' => $light] = $paper['colors'];
    $tone = ['paid' => ['#22c55e', '#052e16', '#16a34a'], 'void' => ['#fecaca', '#7f1d1d', '#dc2626'], 'refund' => ['#fbbf24', '#451a03', '#d97706']][$paper['tone']];
    // The PHP writer reads PNG, JPEG and GIF; without GD the name stands alone.
    $logo = is_string($brand['logo']) && extension_loaded('gd') && preg_match('#\Adata:image/(?:png|jpe?g|gif);base64,#', $brand['logo']) === 1 ? $brand['logo'] : null;
    $reach = array_intersect_key($contact, ['phone' => 1, 'email' => 1, 'site' => 1]);
@endphp
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>{{ $paper['number'] }} · {{ $brand['name'] }}</title>
<style>
@page { margin: 0 0 104px; }
body { margin: 0; font-family: outfit, rupee, "DejaVu Sans"; font-size: 10px; line-height: 1.35; color: #1e293b; }
table { width: 100%; border-collapse: collapse; }
td, th { padding: 0; vertical-align: top; text-align: left; }
.muted { color: #55607a; }
.right { text-align: right; }
.b { font-weight: 600; color: #0f172a; }
.label { font-size: 8px; font-weight: 600; letter-spacing: .8px; text-transform: uppercase; color: {{ $main }}; }
.head { border-top: 5px solid {{ $main }}; }
.head .brand { padding: 0 20px 0 38px; vertical-align: middle; }
.logo { max-height: 46px; max-width: 210px; }
.brand-name { font-size: 18px; font-weight: bold; color: #0f172a; }
.doc { width: 278px; background: {{ $deep }}; border-bottom-left-radius: 22px; padding: 20px 38px 22px 20px; text-align: right; color: #ffffff; }
.room { position: absolute; top: 5px; right: 171px; width: 158px; height: 125px; }
.dining { position: absolute; right: 38px; bottom: 0; width: 84px; height: 93px; }
.title { font-size: 27px; font-weight: bold; line-height: 1; }
.number { font-size: 12px; padding: 6px 0 10px; color: #cbd5e1; }
.status { font-size: 9px; font-weight: bold; padding: 3px 12px 4px; border-radius: 9px; background: {{ $tone[0] }}; color: {{ $tone[1] }}; }
.body { padding: 28px 38px 0; }
.void { margin-bottom: 22px; padding: 9px 13px; border-left: 3px solid #dc2626; background: #fef2f2; color: #991b1b; }
.name { font-size: 12.5px; font-weight: bold; padding: 5px 0 2px; color: #0f172a; }
.facts td { padding: 4px 0 5px; border-bottom: 1px solid #e2e6ee; }
.facts .last td { border: 0; padding-top: 6px; }
.facts .last .right { font-size: 13.5px; font-weight: bold; color: {{ $main }}; }
.band { margin-top: 28px; border-radius: 7px; background: {{ $deep }}; color: #ffffff; }
.band th { padding: 8px 11px 10px; font-size: 9.5px; font-weight: 600; }
.items td { padding: 14px 11px 16px; border-bottom: 1px solid #e2e6ee; }
.items .plan { font-size: 12px; font-weight: 600; color: #0f172a; padding-bottom: 1px; }
.lower { margin-top: 26px; }
.pay { padding: 12px 15px 10px; border-left: 3px solid {{ $tone[2] }}; background: #f6f7fa; }
.pay td { padding: 4px 0; }
.totals td { padding: 5px 13px 6px; }
.net { margin-top: 7px; border-radius: 8px; background: {{ $main }}; color: #ffffff; }
.net td { padding: 10px 13px 12px; font-size: 16px; font-weight: bold; }
.net .cap { font-size: 11px; font-weight: 600; padding-top: 14px; }
.words { padding: 8px 13px 0; font-size: 9.5px; text-align: right; color: #55607a; }
.close { margin-top: 34px; }
.close td { vertical-align: bottom; }
.sign { width: 160px; text-align: center; }
.sign .space { height: 44px; padding-top: 4px; }
.sign .space img { max-width: 130px; max-height: 40px; }
.sign .line { padding-top: 5px; border-top: 1px solid #94a3b8; font-weight: 600; color: #0f172a; }
.foot { position: fixed; left: 0; right: 0; bottom: -104px; height: 100px; border-top: 4px solid {{ $main }}; background: {{ $deep }}; color: #d5dbe6; font-size: 9.5px; }
.foot table { margin: 17px 38px 0; width: auto; }
.foot td { padding-right: 24px; }
.foot .from { font-size: 12.5px; font-weight: bold; color: #ffffff; padding-bottom: 1px; }
.foot .cap { font-weight: 600; color: {{ $light }}; padding-bottom: 1px; }
</style>
</head>
<body>
<div class="foot">
    <img class="dining" src="{{ \App\Support\DocumentImage::drawing('dining') }}" alt="">
    <table>
        <tr>
            <td style="width: 152px;"><div class="from">{{ $brand['name'] }}</div><div>{{ $seller ? 'GSTIN '.$seller['gstin'] : 'Invoice ID '.$paper['number'] }}</div><div>Thank you for your business.</div></td>
            @if(isset($contact['address']))
                <td style="width: 205px;"><div class="cap">Address</div><div>{{ $contact['address'] }}</div></td>
            @endif
            @if($reach !== [])
                <td><div class="cap">Contact</div>@foreach($reach as $value)<div>{{ $value }}</div>@endforeach</td>
            @endif
        </tr>
    </table>
</div>

<table class="head">
    <tr>
        <td class="brand">
            @if($logo)
                <img class="logo" src="{{ $logo }}" alt="">
            @else
                <div class="brand-name">{{ $brand['name'] }}</div>
                <div class="muted">{{ $brand['tagline'] }}</div>
            @endif
        </td>
        <td class="doc">
            <img class="room" src="{{ \App\Support\DocumentImage::drawing('room') }}" alt="">
            <div class="title">{{ $paper['title'] }}</div>
            <div class="number">{{ $paper['number'] }}</div>
            <span class="status">{{ $paper['status'] }}</span>
        </td>
    </tr>
</table>

<div class="body">
    @if($paper['cancelled'])
        <div class="void"><b>Cancelled on {{ $paper['cancelled']['at'] }}</b>@if($paper['cancelled']['reason'] !== '') · {{ $paper['cancelled']['reason'] }}@endif</div>
    @endif

    <table>
        <tr>
            <td style="width: 34%; padding-right: 24px;">
                <div class="label">Billed to</div>
                <div class="name">{{ $buyer['name'] }}</div>
                @if($buyer['contact'])<div class="muted">Attn: {{ $buyer['contact'] }}</div>@endif
                @if($buyer['address'] !== '')<div class="muted">{{ $buyer['address'] }}</div>@endif
                @foreach($buyer['reach'] as $value)<div class="muted">{{ $value }}</div>@endforeach
                @if($buyer['gstin'])<div class="muted">GSTIN <span class="b">{{ $buyer['gstin'] }}</span></div>@endif
                @if($buyer['supply'])<div class="muted">Place of supply: {{ $buyer['supply'] }}</div>@endif
            </td>
            <td style="padding-right: 24px;">
                <div class="label">From</div>
                <div class="name">{{ $seller['name'] ?? $brand['name'] }}</div>
                @foreach(array_diff_key($contact, ['site' => 1]) as $value)<div class="muted">{{ $value }}</div>@endforeach
                @if($seller)<div class="muted">GSTIN <span class="b">{{ $seller['gstin'] }}</span> · {{ $seller['state'] }}</div>@endif
            </td>
            <td style="width: 30%;">
                <div class="label" style="padding-bottom: 3px;">Invoice details</div>
                <table class="facts">
                    <tr><td class="muted">Invoice date</td><td class="right b">{{ $paper['issued'] }}</td></tr>
                    <tr><td class="muted">Billing cycle</td><td class="right b">{{ $paper['item']['cycle'] }}</td></tr>
                    <tr><td class="muted">Status</td><td class="right b">{{ $paper['status'] }}</td></tr>
                    <tr class="last"><td class="muted" style="padding-top: 9px;">Net paid</td><td class="right">{{ $paper['net'] }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    <div class="band">
        <table>
            <tr>
                <th>Description</th>
                <th style="width: 15%;">Billing cycle</th>
                <th class="right" style="width: 6%;">Qty</th>
                <th class="right" style="width: 17%;">Rate</th>
                <th class="right" style="width: 17%;">Amount</th>
            </tr>
        </table>
    </div>
    <table class="items">
        <tbody>
            <tr>
                <td>
                    <div class="plan">{{ $paper['item']['name'] }}</div>
                    <div class="muted">{{ $paper['item']['note'] }}</div>
                    @if($paper['item']['code'])<div class="muted">{{ $paper['item']['code'] }}</div>@endif
                </td>
                <td style="width: 15%;">{{ $paper['item']['cycle'] }}</td>
                <td class="right" style="width: 6%;">1</td>
                <td class="right" style="width: 17%;">{{ $paper['item']['amount'] }}</td>
                <td class="right b" style="width: 17%;">{{ $paper['item']['amount'] }}</td>
            </tr>
        </tbody>
    </table>

    <table class="lower">
        <tr>
            <td style="padding-right: 28px;">
                <div class="pay">
                    <div class="label" style="padding-bottom: 4px;">Payment details</div>
                    <table>
                        @foreach($paper['payment'] as $label => $value)
                            <tr><td class="muted" style="width: 32%;">{{ $label }}</td><td class="right b">{{ $value }}</td></tr>
                        @endforeach
                    </table>
                </div>
            </td>
            <td style="width: 42%;">
                <table class="totals">
                    @foreach($paper['rows'] as [$label, $value])
                        <tr><td class="muted">{{ $label }}</td><td class="right b">{{ $value }}</td></tr>
                    @endforeach
                </table>
                <div class="net"><table><tr><td class="cap">Net paid</td><td class="right">{{ $paper['net'] }}</td></tr></table></div>
                @if($paper['words'])<div class="words"><span class="b">In words:</span> {{ $paper['words'] }}</div>@endif
            </td>
        </tr>
    </table>

    <table class="close">
        <tr>
            <td class="muted">
                <div class="label" style="padding-bottom: 3px;">Notes</div>
                @foreach($paper['notes'] as $note)
                    <div>{{ $note }}</div>
                @endforeach
            </td>
            <td class="sign">
                <div class="muted">For {{ $seller['name'] ?? $brand['name'] }}</div>
                <div class="space">@if($brand['signature'] && extension_loaded('gd'))<img src="{{ $brand['signature'] }}" alt="">@endif</div>
                <div class="line">Authorized signatory</div>
            </td>
        </tr>
    </table>
</div>
</body>
</html>
