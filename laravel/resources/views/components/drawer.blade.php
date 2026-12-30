@props(['id', 'title', 'description' => null, 'iconClose' => false, 'initialOpen' => false, 'wide' => false])
@php
    $clientPanel = \App\Http\PanelResolver::area(request()) === 'workspace';
    $openBeforeScript = $initialOpen && ! request()->attributes->has('atelier.initial_drawer');
    if ($openBeforeScript) {
        request()->attributes->set('atelier.initial_drawer', true);
    }
@endphp
<dialog {{ $attributes->class(['drawer', 'drawer-wide' => $wide]) }} id="{{ $id }}" aria-labelledby="{{ $id }}-title" @if($description) aria-describedby="{{ $id }}-description" @endif closedby="any" @if($openBeforeScript) open data-initial-dialog @endif>
    <div class="drawer-content"><header class="drawer-heading"><div>@isset($eyebrow){{ $eyebrow }}@endisset<h2 id="{{ $id }}-title">{{ $title }}</h2>
        @if($description)<p id="{{ $id }}-description" class="muted">{{ $description }}</p>@endif</div>
        <x-button type="button" class="button-icon" data-dialog-close aria-label="Close {{ $title }}"><x-icon name="close" /></x-button>
    </header><div class="drawer-body stack">{{ $slot }}</div>
    @isset($footer)<footer class="drawer-footer">{{ $footer }}</footer>@endisset</div>
</dialog>
