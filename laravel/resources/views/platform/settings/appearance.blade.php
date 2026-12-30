<x-card title="SaaS Admin colour" description="Ready-made light and dark themes for this panel. Click a theme to preview it, then save it.">
    <form
        class="stack"
        method="post"
        action="{{ route('platform.settings.update', 'theme') }}"
        data-appearance-form
        data-saved-theme="{{ $currentTheme->value }}"
        data-submit-once
    >
        @method('PATCH')
        <x-plan-mutation-fields form="platform-appearance" :revision="$settings['revision']" />

        <fieldset class="theme-picker">
            <legend>Choose your SaaS Admin theme</legend>
            <div class="theme-grid">
                @foreach($themes as $theme)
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

        <x-admin-password-confirm id="theme-admin-password" />

        <div class="appearance-save-bar">
            <div class="row">
                <x-button type="submit" primary>Save theme</x-button>
                <x-button type="button" data-appearance-reset>Reset preview</x-button>
            </div>
            <span class="muted">Live preview updates your SaaS Admin sidebar, buttons, text, and icons immediately. Click Save theme to apply permanently.</span>
        </div>
    </form>
</x-card>
