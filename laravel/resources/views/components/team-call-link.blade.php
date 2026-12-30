@props(['phone', 'log' => null])
{{-- Dials a client. With "log", the address of the short "Log call" of the BOQ and site visit team, that panel opens as well. --}}
<a {{ $attributes }} href="tel:{{ preg_replace('/[^0-9+]/', '', (string) $phone) }}" @if($log !== null) data-dialog-open="log-call-drawer" data-drawer-url="{{ $log }}" data-drawer-title="Log call"
    data-drawer-note="Picked or not, how the call went, and a remark." data-dial-phone="{{ $phone }}" @endif>{{ $slot }}</a>
