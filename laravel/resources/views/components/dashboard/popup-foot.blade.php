@props(['shown', 'total', 'of'])
<footer class="wd-popup-foot">
    <p>{{ $shown < $total ? 'Showing '.$shown.' of '.number_format($total) : number_format($total) }} {{ Str::plural($of, $total) }}</p>
    {{ $slot }}
    <button type="button" class="button" data-dialog-close>Close</button>
</footer>
