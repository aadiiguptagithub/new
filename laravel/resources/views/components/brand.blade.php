@props(['subtitle' => 'Company workspace', 'workspace' => false, 'logoUrl' => null, 'darkMenu' => false])
{{-- A transparent logo stands on a dark menu without a white plate, its black lettering drawn light. --}}
@php($logoUrl = $darkMenu && str_contains((string) $logoUrl, 'transparent=1') ? $logoUrl.'&tone=light' : $logoUrl)
@php($brandName = $platformBrand ?? 'atelier boq')
@php($brandMark = ($branding['brand_mark'] ?? '') !== '' ? $branding['brand_mark'] : mb_substr($brandName, 0, 1))
@php($brandName = $workspace && $brandName === 'atelier boq' ? 'atelier.boq' : $brandName)
@php($brandArea = \App\Http\PanelResolver::area(request()))
<a class="brand {{ ! empty($logoUrl) ? 'brand-has-photo' : '' }}" href="{{ route(in_array($brandArea, ['workspace', 'platform'], true) ? $brandArea.'.home' : 'website.home') }}">
    @if(! empty($logoUrl))
        <img class="brand-full-logo" src="{{ $logoUrl }}" alt="{{ $brandName }}">
    @else
        <span class="brand-mark" aria-hidden="true">
            @if(! empty($branding['logo_path']))
                <img class="brand-logo" src="/brand-asset/logo?v={{ $branding['asset_v'] ?? 1 }}" alt="">
            @elseif($workspace && empty($branding['brand_mark']))
                <x-icon name="layers" />
            @else
                {{ $brandMark }}
            @endif
        </span>
        <span class="brand-copy">
            <span class="brand-name">{{ $brandName }}</span>
            <small>{{ $subtitle }}</small>
        </span>
    @endif
</a>
