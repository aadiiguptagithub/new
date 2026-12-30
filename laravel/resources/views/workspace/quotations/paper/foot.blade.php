@use('App\Domain\Boq\QuotationSheet')
<footer class="qa4-footer">
    <span>{{ $company['name'] }}</span>
    <span>{{ QuotationSheet::identity($snapshot) }}</span>
    <span>{{ $snapshot['number'] }} · V{{ $snapshot['edition'] }}</span>
</footer>
