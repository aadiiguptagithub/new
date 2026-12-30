{{-- One question for the whole page. A button with data-dialog-open="wa-confirm" and data-wa-ask-* fills it. --}}
<x-wa.dialog id="wa-confirm" title="Please confirm">
    <p data-wa-ask-text></p>
    <x-slot:footer><x-wa.button data-dialog-close data-wa-ask-no>Cancel</x-wa.button><x-wa.button variant="danger" data-wa-ask-yes>Confirm</x-wa.button></x-slot>
</x-wa.dialog>
