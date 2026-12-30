@props(['branding'])
@php($links = array_filter(['Terms' => $branding['legal_url'] ?? null, 'Privacy' => $branding['privacy_url'] ?? null, 'Support' => $branding['support_url'] ?? null]))
@if($links !== [])
    <nav class="row" aria-label="Legal and support">
        @foreach($links as $label => $url)<a href="{{ $url }}">{{ $label }}</a>@endforeach
    </nav>
@endif
