{{-- The quotation as paper: a cover with the studio's banner, the items with the totals, and the terms with the
     signatures on the last page. The web link, the workspace and the Chromium PDF all show this one. --}}
@use('App\Domain\Boq\QuotationSheet')
@use('App\Domain\Boq\QuotationTemplates')
@use('App\Domain\Entitlements\PlanPrice')
@use('App\Domain\Tenancy\ClientTheme')
@use('App\Domain\Tenancy\PaperColors')
@use('Carbon\CarbonImmutable')
@php
    $tpl = QuotationTemplates::normalize($templateKey ?? null);
    $colors ??= PaperColors::of(ClientTheme::Ivory);
    $company = $snapshot['company'];
    $recipient = $snapshot['recipient'];
    $amounts = $snapshot['totals'];
    $money = fn (int $minor) => '₹'.PlanPrice::formatIndian($minor);
    $dateLabel = fn ($date) => CarbonImmutable::parse($date)->format('d M Y');
    $grandTotal = $money((int) $amounts['grand_total_minor']);
    $validUntil = filled($snapshot['quote_valid_until'] ?? null) ? $dateLabel($snapshot['quote_valid_until']) : null;
    $rooms = QuotationSheet::rooms($snapshot);
    $size = QuotationSheet::size($snapshot);
    $monogram = mb_strtoupper(mb_substr(trim((string) ($company['name'] ?? 'A')), 0, 1)).'.';
@endphp
<article class="quotation-document sales-quote-document qa4-book" data-quote-template="{{ $tpl }}" data-paper="{{ $colors['theme'] }}" @if($colors['custom']) data-paper-custom="{{ $colors['custom'] }}" @endif>
    @include('workspace.quotations.paper.cover')
    @include('workspace.quotations.paper.scope')
    @include('workspace.quotations.paper.closing')
</article>
