{{-- A form design in small, drawn with its own stylesheet, so the studio's saved colours show too. --}}
@props(['design'])
<span class="ws-design-thumb" aria-hidden="true">
    <span class="pw-frame">
        <span class="public-widget pw-shell" data-widget-design="{{ $design }}">
            <span class="pw-rail"><span class="pw-art"></span></span>
            <span class="pw-main">
                <span class="pw-head"><span class="pw-art"></span><span class="pw-badge">Interior studio</span><span class="pw-title">Design your home</span></span>
                <span class="pw-body"><span class="pw-control"></span><span class="pw-control"></span><span class="pw-submit"></span></span>
            </span>
        </span>
    </span>
</span>
