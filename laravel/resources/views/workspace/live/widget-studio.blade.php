@use('App\Domain\Crm\WidgetDesigns')
@php
    $allDesigns = $designs ?? WidgetDesigns::all();
    $selectedDesign = $designKey ?? WidgetDesigns::DEFAULT;
    $activeMeta = $allDesigns[$selectedDesign] ?? $allDesigns[WidgetDesigns::DEFAULT];
    $slotsMap = $colorSlots ?? WidgetDesigns::colorSlots();
    $palettesMap = $resolvedPalettes ?? WidgetDesigns::resolvedPalettes($savedPalettes ?? []);
    $activeSlots = $slotsMap[$selectedDesign] ?? [];
    $activeColors = $palettesMap[$selectedDesign] ?? [];
    $previewType = $widget['steps'] === [] ? 'single' : 'wizard';
@endphp
@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => 'Popup Form Designs',
    'description' => 'Preview all 10 website popup styles, customize each design’s colors, and save.',
])
    @slot('pageActions')
        <a class="button" href="{{ route('workspace.lead-forms.index') }}"><x-icon name="back" />Lead forms</a>
        <a class="button button-primary" href="{{ route('workspace.lead-forms.index', ['create' => 1]) }}"><x-icon name="add" />Create lead form</a>
    @endslot

    <link rel="stylesheet" href="{{ route('workspace.widget-studio.palettes-css') }}" data-ws-palette-link>

    <div class="ws-studio-layout" data-ws-studio data-ws-widgets="{{ json_encode($previewTypes) }}">
        <x-card title="10 Popup Designs" description="Click any design to preview it and customize all of its colors below.">
            <div class="stack">
                <div class="ws-design-grid" role="radiogroup" aria-label="10 Popup Widget Designs">
                    @foreach($allDesigns as $dKey => $dMeta)
                        <label class="ws-design-card">
                            <x-widget-thumb :design="$dKey" />
                            <input
                                type="radio"
                                name="preview_design"
                                value="{{ $dKey }}"
                                data-ws-design-radio
                                data-ws-badge="{{ $dMeta['badge'] }}"
                                data-ws-title="{{ $dMeta['name'] }}"
                                @checked($selectedDesign === $dKey)
                            >
                            <span class="ws-design-swatch" data-ws-swatch="{{ $dKey }}" aria-hidden="true"></span>
                            <span class="ws-design-name">{{ $dMeta['name'] }}</span>
                        </label>
                    @endforeach
                </div>

                <form
                    method="post"
                    action="{{ route('workspace.widget-studio.colors') }}"
                    class="ws-color-box"
                    data-ws-color-form
                    data-ws-slots="{{ json_encode($slotsMap) }}"
                    data-ws-palettes="{{ json_encode($palettesMap) }}"
                >
                    @csrf
                    <input type="hidden" name="design" value="{{ $selectedDesign }}" data-ws-color-design>

                    <div class="ws-color-head">
                        <strong class="ws-color-title">Colors — <span data-ws-active-name>{{ $activeMeta['name'] }}</span></strong>
                        <small class="muted" data-ws-slot-count>{{ count($activeSlots) }} color pickers</small>
                    </div>

                    <div class="ws-color-grid" data-ws-color-grid>
                        @foreach($activeSlots as $slot)
                            @php($hexValue = $activeColors[$slot['key']] ?? $slot['default'])
                            <label class="ws-color-item">
                                <input
                                    type="color"
                                    class="ws-color-well"
                                    name="colors[{{ $slot['key'] }}]"
                                    value="{{ $hexValue }}"
                                    data-ws-color-key="{{ $slot['key'] }}"
                                    aria-label="{{ $slot['label'] }}"
                                >
                                <span class="ws-color-meta">
                                    <span class="ws-color-label">{{ $slot['label'] }}</span>
                                    <span class="ws-color-hex" data-ws-color-hex>{{ strtoupper($hexValue) }}</span>
                                </span>
                            </label>
                        @endforeach
                    </div>

                    <div class="ws-color-actions">
                        <div class="row">
                            <x-button primary type="submit" data-ws-color-save><x-icon name="check" />Save colors</x-button>
                            <x-button type="submit" name="reset" value="1" data-ws-color-reset>Reset default</x-button>
                        </div>
                        <span class="ws-color-status" data-ws-color-status role="status" aria-live="polite"></span>
                    </div>
                </form>

                <p class="muted">Saved colors apply automatically to every Lead Form using that design.</p>
            </div>
        </x-card>

        <x-card title="Live Website Popup Preview" description="Click the website header button below to test the live modal popup overlay.">
            <div class="segmented ws-type-switch" role="radiogroup" aria-label="Form type in the preview">
                <label><input type="radio" name="preview_type" value="single" data-ws-type @checked($previewType === 'single')><span>Single page</span></label>
                <label><input type="radio" name="preview_type" value="wizard" data-ws-type @checked($previewType === 'wizard')><span>Step by step</span></label>
            </div>
            <div class="ws-browser-stage" data-ws-browser-stage data-widget-design="{{ $selectedDesign }}">
                <div class="ws-site-header">
                    <div class="ws-site-brand">
                        <span>Your Interior Website</span>
                    </div>
                    <div class="ws-site-nav">
                        <span>Portfolio</span>
                        <span>Services</span>
                        <span>About</span>
                        <button type="button" class="ws-site-cta" data-dialog-open="ws-live-popup-modal" data-ws-header-cta>{{ $widget['button'] }}</button>
                    </div>
                </div>

                <div class="ws-canvas-pad">
                    <x-widget-shell :$widget heading="h3" data-ws-preview-card>
                        <x-widget-fields :$widget preview />
                    </x-widget-shell>
                </div>
            </div>
        </x-card>
    </div>

    <dialog id="ws-live-popup-modal" class="pw-dialog" aria-label="Live website popup simulation" closedby="any">
        <button type="button" class="pw-close" data-dialog-close aria-label="Close popup preview">×</button>
        <div class="pw-scroll">
            <x-widget-shell :$widget heading="h3" data-ws-preview-card>
                <x-widget-fields :$widget preview="dialog" />
            </x-widget-shell>
        </div>
    </dialog>
@endcomponent
