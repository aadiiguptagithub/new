{{-- The card around an enquiry form. drawShell() in js/widget/form.js draws the same for the popup. --}}
@props(['widget', 'heading' => 'h1', 'tag' => 'div'])
<div class="pw-frame">
    <{{ $tag }} {{ $attributes->class('public-widget pw-shell') }} data-widget-design="{{ $widget['design'] }}" data-widget-font="{{ $widget['font'] }}">
        <aside class="pw-rail" aria-label="Studio highlights">
            <span class="pw-art" aria-hidden="true"></span>
            <div>
                <span class="pw-rail-eyebrow">{{ $widget['promise']['eyebrow'] }}</span>
                <p class="pw-rail-title">{{ $widget['promise']['title'] }}</p>
                <ul class="pw-rail-list">
                    @foreach($widget['promise']['points'] as $point)
                        <li>{{ $point }}</li>
                    @endforeach
                </ul>
            </div>
            <span class="pw-rail-foot">{{ $widget['promise']['foot'] }}</span>
        </aside>
        <div class="pw-main">
            <header class="pw-head">
                <span class="pw-art" aria-hidden="true"></span>
                <span class="pw-badge">{{ $widget['badge'] }}</span>
                <{{ $heading }} class="pw-title">{{ $widget['title'] }}</{{ $heading }}>
                @if($widget['intro'] !== '')
                    <p class="pw-intro">{{ $widget['intro'] }}</p>
                @endif
            </header>
            <div class="pw-body">
                {{ $slot }}
            </div>
        </div>
    </{{ $tag }}>
</div>
