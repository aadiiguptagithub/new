@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Theme & Appearance', 'description' => 'Upload your studio brand logo and customize your workspace color palette.'])
    <x-card title="Workspace colour" description="Ready-made light and dark themes, and one custom colour. Click a theme to preview it across the workspace, then save it for your whole studio.">
        <form
            class="stack"
            method="post"
            action="{{ route('workspace.appearance.update') }}"
            data-appearance-form
            data-saved-theme="{{ $currentTheme->value }}"
            data-saved-color="{{ $customColor }}"
            data-submit-once
        >
            @csrf
            @method('PATCH')

            <fieldset class="theme-picker">
                <legend>Choose your studio theme</legend>
                <div class="theme-grid">
                    @foreach($themes as $theme)
                        @php($isCustom = $theme === \App\Domain\Tenancy\ClientTheme::Custom)
                        <label class="theme-choice" data-theme-preset="{{ $theme->value }}">
                            <input type="radio" name="theme" value="{{ $theme->value }}" @checked(old('theme', $currentTheme->value) === $theme->value) required>
                            <span class="theme-preview" aria-hidden="true">
                                <span class="theme-preview-sidebar">
                                    <span class="tp-brand"></span>
                                    <span class="tp-active"></span>
                                    <span></span>
                                    <span></span>
                                </span>
                                <span class="theme-preview-main">
                                    <span class="theme-preview-top">
                                        <span class="theme-preview-header"></span>
                                        <span class="theme-preview-cta"></span>
                                    </span>
                                    <span class="theme-preview-cards">
                                        <i><b class="tp-icon"></b></i>
                                        <i><b class="tp-icon"></b></i>
                                    </span>
                                    <span class="theme-preview-table"></span>
                                </span>
                            </span>
                            <span class="theme-choice-heading">
                                <strong>{{ $theme->label() }}</strong>
                            </span>
                            <span class="theme-choice-description">{{ $theme->subtitle() }}</span>
                            @if($isCustom)
                                <span class="theme-custom-row">
                                    <input type="color" name="custom_color" value="{{ old('custom_color', $customColor) }}" aria-label="Pick your custom colour" data-custom-color>
                                    <code data-custom-color-hex>{{ strtoupper(old('custom_color', $customColor)) }}</code>
                                </span>
                            @endif
                            <span class="theme-swatch-row">
                                <span class="theme-swatches" title="Sidebar · Button · Icon · Text" aria-hidden="true">
                                    <span class="theme-swatch-dot theme-swatch-primary"></span>
                                    <span class="theme-swatch-dot theme-swatch-btn"></span>
                                    <span class="theme-swatch-dot theme-swatch-icon"></span>
                                    <span class="theme-swatch-dot theme-swatch-ink"></span>
                                </span>
                                <span class="theme-selected-label">Selected</span>
                                @if($currentTheme === $theme)<span class="theme-current-label">Active</span>@endif
                            </span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
            @error('theme')<p class="field-error" role="alert">{{ $message }}</p>@enderror
            @error('custom_color')<p class="field-error" role="alert">{{ $message }}</p>@enderror

            <div class="appearance-save-bar">
                <div class="row">
                    <x-button type="submit" primary>Save theme</x-button>
                    <x-button type="button" data-appearance-reset>Reset preview</x-button>
                </div>
                <span class="muted">The preview changes your buttons, icons and highlights straight away. Click Save theme to apply it for your whole studio. A very light custom colour is darkened a little so white button text stays readable.</span>
            </div>
        </form>
    </x-card>

    <div class="field-grid field-grid-320">
    <x-card title="Studio brand logo" description="Upload your own brand logo photo to display at the top of the sidebar for you and all team members.">
        <div class="brand-logo-upload-card">
            <div class="brand-logo-preview-box">
                <img class="brand-logo-preview-img" src="{{ $logoUrl }}" alt="Current studio brand logo">
            </div>
            <div class="brand-logo-upload-controls">
                <form id="logo-upload-form" method="post" action="{{ route('workspace.appearance.logo.upload') }}" enctype="multipart/form-data" class="brand-logo-upload-form" data-submit-once>
                    @csrf
                    <label class="field">
                        <span>Choose logo image (PNG, JPG, WebP · max 2 MB)</span>
                        <input type="file" name="logo" accept="image/png,image/jpeg,image/webp" required>
                    </label>
                    @error('logo')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                    <div class="row row-wrap">
                        <x-button type="submit" primary>Upload logo</x-button>
                        @if($hasCustomLogo)
                            <x-button type="submit" form="logo-remove-form">Remove custom logo</x-button>
                        @endif
                    </div>
                </form>
                @if($hasCustomLogo)
                    <form id="logo-remove-form" method="post" action="{{ route('workspace.appearance.logo.remove') }}" data-submit-once data-confirm="Remove the studio logo?" hidden>
                        @csrf
                        @method('DELETE')
                    </form>
                @endif
                <small class="muted">Recommended: horizontal logo (around 600 × 180 px). Replaces the default top-left sidebar logo across your entire workspace.</small>
            </div>
        </div>
    </x-card>

    <x-card title="Browser favicon & tab title" description="Customize the browser tab icon (favicon) and title shown across your workspace for you and your team.">
        <div class="brand-logo-upload-card">
            <div class="brand-logo-preview-box">
                @if($hasCustomFavicon && $faviconUrl)
                    <img class="brand-preview-favicon" src="{{ $faviconUrl }}" alt="Current workspace favicon">
                @elseif(! empty($branding['favicon_path']))
                    <img class="brand-preview-favicon" src="{{ route('workspace.brand.asset', 'favicon') }}?v={{ $branding['asset_v'] ?? 1 }}" alt="Default platform favicon">
                @else
                    <img class="brand-preview-favicon" src="{{ asset('favicon.png') }}" alt="Default Atelier favicon">
                @endif
            </div>
            <div class="brand-logo-upload-controls">
                <form id="favicon-upload-form" method="post" action="{{ route('workspace.appearance.favicon.upload') }}" enctype="multipart/form-data" class="brand-logo-upload-form" data-submit-once>
                    @csrf
                    <label class="field">
                        <span>Choose favicon icon (PNG, ICO, JPG, WebP · max 512 KB)</span>
                        <input type="file" name="favicon" accept="image/png,image/x-icon,image/jpeg,image/webp,.ico" required>
                    </label>
                    @error('favicon')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                    <div class="row row-wrap">
                        <x-button type="submit" primary>Upload favicon</x-button>
                        @if($hasCustomFavicon)
                            <x-button type="submit" form="favicon-remove-form">Remove custom favicon</x-button>
                        @endif
                    </div>
                </form>
                @if($hasCustomFavicon)
                    <form id="favicon-remove-form" method="post" action="{{ route('workspace.appearance.favicon.remove') }}" data-submit-once data-confirm="Remove the browser tab icon?" hidden>
                        @csrf
                        @method('DELETE')
                    </form>
                @endif
                <small class="muted">Recommended: square 32 × 32 px or 64 × 64 px PNG/ICO icon.</small>
            </div>
        </div>

        <form method="post" action="{{ route('workspace.appearance.title.update') }}" class="stack stack-next" data-submit-once>
            @csrf
            @method('PATCH')
            <div class="inline-form-row">
                <div class="inline-form-grow">
                    <x-input name="browser_title" label="Browser tab title" :value="$browserTitle" maxlength="60" placeholder="e.g. Ankit Interiors Studio (leave blank for default)" />
                </div>
                <x-button type="submit" primary>Save browser title</x-button>
            </div>
            <small class="muted">Tab preview: <strong>Dashboard · {{ $browserTitle !== '' ? $browserTitle : (($branding['title_suffix'] ?? '') !== '' ? $branding['title_suffix'] : ($platformBrand ?? 'Atelier BOQ')) }}</strong></small>
        </form>
    </x-card>
    </div>

    <div class="field-grid field-grid-320">
    @foreach($documentImages as $kind => $about)
        <x-card :id="$kind" :title="$about['label']" :description="$kind === 'signature' ? 'Printed above “Authorised signatory” on every quotation, on the web link and in the PDF.' : 'The large picture on the first page of every quotation. Without your own picture a designed banner in the colour of the template is shown.'">
            <div class="brand-logo-upload-card">
                <div class="brand-logo-preview-box document-image-preview {{ $kind === 'signature' ? '' : 'is-banner' }}">
                    @if($about['image'])
                        <img src="{{ $about['image'] }}" alt="Current {{ Str::lower($about['label']) }}">
                    @else
                        <span class="muted">{{ $kind === 'signature' ? 'No signature yet' : 'Designed banner is used' }}</span>
                    @endif
                </div>
                <div class="brand-logo-upload-controls">
                    <form method="post" action="{{ route('workspace.appearance.document.upload', $kind) }}" enctype="multipart/form-data" class="brand-logo-upload-form" data-submit-once>
                        @csrf
                        <label class="field">
                            <span>{{ $about['size'] }}</span>
                            <input type="file" name="{{ $kind }}" accept="image/png,image/jpeg,image/webp" required>
                        </label>
                        @error($kind)<p class="field-error" role="alert">{{ $message }}</p>@enderror
                        <div class="row row-wrap">
                            <x-button type="submit" primary>Upload {{ $kind === 'signature' ? 'signature' : 'banner' }}</x-button>
                            @if($about['image'])
                                <x-button type="submit" form="{{ $kind }}-remove-form">Remove {{ $kind === 'signature' ? 'signature' : 'banner' }}</x-button>
                            @endif
                        </div>
                    </form>
                    @if($about['image'])
                        <form id="{{ $kind }}-remove-form" method="post" action="{{ route('workspace.appearance.document.remove', $kind) }}" data-submit-once data-confirm="Remove the {{ Str::lower($about['label']) }}?" hidden>
                            @csrf
                            @method('DELETE')
                        </form>
                    @endif
                    <small class="muted">{{ $about['hint'] }}</small>
                </div>
            </div>
        </x-card>
    @endforeach
    </div>
@endcomponent
