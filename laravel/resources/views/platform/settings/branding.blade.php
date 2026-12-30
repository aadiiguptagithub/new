@php
    $v = $settings['values'];
    $brandName = (string) ($v['brand_name'] ?? 'Atelier BOQ');
    $titleSuffix = (string) ($v['title_suffix'] ?? '');
    $brandMark = (string) ($v['brand_mark'] ?? '');
    $brandTheme = \App\Domain\Tenancy\ClientTheme::fromStored((string) ($v['brand_theme'] ?? ''))->value;
    $tagline = (string) ($v['tagline'] ?? '');
    $supportUrl = (string) ($v['support_url'] ?? '');
    $legalUrl = (string) ($v['legal_url'] ?? '');
    $privacyUrl = (string) ($v['privacy_url'] ?? '');
    $hasLogo = ! empty($v['logo_path']);
    $hasFavicon = ! empty($v['favicon_path']);
    $signature = app(\App\Domain\Billing\SaasInvoiceDocument::class)->signature($v);
@endphp

<div class="ps-two-col platform-identity">
    <x-card title="Platform branding & legal" description="Control your platform name, uploaded logo & favicon, browser title suffix, and customer-facing legal links.">
        <form class="stack" method="post" action="{{ route('platform.settings.update', 'branding') }}" enctype="multipart/form-data" data-submit-once>
            @method('PATCH')
            <x-plan-mutation-fields form="platform-settings" :revision="$settings['revision']" />

            <div class="ps-section-group">
                <div class="ps-section-label">Identity &amp; naming</div>
                <div class="form-grid smtp-fields">
                    <x-input name="brand_name" label="Platform name *" :value="$brandName" required maxlength="28" />
                    <x-input name="title_suffix" label="Browser title suffix" :value="$titleSuffix" maxlength="48" placeholder="Atelier BOQ" />
                    <x-input name="brand_mark" label="Monogram fallback (1–3 chars)" :value="$brandMark" maxlength="3" placeholder="a" />
                    <label class="field">SaaS Admin palette
                        <select name="brand_theme">
                            @foreach(($brandThemes ?? App\Domain\Tenancy\ClientTheme::labels()) as $themeKey => $themeLabel)
                                <option value="{{ $themeKey }}" @selected(old('brand_theme', $brandTheme) === $themeKey)>{{ $themeLabel }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
                <x-input name="tagline" label="Platform tagline" :value="$tagline" maxlength="180" placeholder="Interior estimation, BOQ & client studio platform" />
            </div>

            <div class="ps-section-group">
                <div class="ps-section-label">Logo, browser favicon &amp; signature</div>
                <div class="form-grid smtp-fields">
                    <div class="field ps-upload-box">
                        <label for="logo_file">Platform logo (PNG/JPG/WEBP, max 2 MB · full sidebar banner)</label>
                        <input id="logo_file" name="logo_file" type="file" accept="image/png,image/jpeg,image/webp">
                        @error('logo_file')<span class="field-error">{{ $message }}</span>@enderror
                        <div class="row brand-asset-preview">
                            <img src="{{ $hasLogo ? route('platform.brand.asset', 'logo').'?v='.($v['asset_v'] ?? 1) : asset('images/atelier-brand-logo.jpg') }}" alt="Current platform logo" class="brand-preview-img">
                            @if($hasLogo)
                                <label><input type="checkbox" name="remove_logo" value="1"> Remove logo</label>
                            @else
                                <span class="muted">Default logo active</span>
                            @endif
                        </div>
                    </div>
                    <div class="field ps-upload-box">
                        <label for="favicon_file">Favicon (PNG/ICO/JPG/WEBP, max 512 KB)</label>
                        <input id="favicon_file" name="favicon_file" type="file" accept="image/png,image/x-icon,image/jpeg,image/webp,.ico">
                        @error('favicon_file')<span class="field-error">{{ $message }}</span>@enderror
                        <div class="row brand-asset-preview">
                            <img src="{{ $hasFavicon ? route('platform.brand.asset', 'favicon').'?v='.($v['asset_v'] ?? 1) : asset('favicon.png') }}" alt="Current favicon" class="brand-preview-favicon">
                            @if($hasFavicon)
                                <label><input type="checkbox" name="remove_favicon" value="1"> Remove favicon</label>
                            @else
                                <span class="muted">Default favicon active</span>
                            @endif
                        </div>
                    </div>
                    <div class="field ps-upload-box">
                        <label for="signature_file">Signature for invoices (PNG/JPG/WEBP, best 600 × 200 px, max 2 MB)</label>
                        <input id="signature_file" name="signature_file" type="file" accept="image/png,image/jpeg,image/webp">
                        @error('signature_file')<span class="field-error">{{ $message }}</span>@enderror
                        <div class="row brand-asset-preview">
                            @if($signature)
                                <img src="{{ $signature }}" alt="Current signature" class="brand-preview-img">
                                <label><input type="checkbox" name="remove_signature" value="1"> Remove signature</label>
                            @else
                                <span class="muted">No signature yet. A photo of dark ink on white paper is fine: the paper is removed for you.</span>
                            @endif
                        </div>
                    </div>
                </div>
            </div>

            <div class="ps-section-group">
                <div class="ps-section-label">Customer-facing legal &amp; support links</div>
                <div class="stack">
                    <x-input name="support_url" label="Support URL (HTTPS)" type="url" :value="$supportUrl" placeholder="https://support.yourdomain.com" />
                    <x-input name="legal_url" label="Terms of Service URL (HTTPS)" type="url" :value="$legalUrl" placeholder="https://yourdomain.com/terms" />
                    <x-input name="privacy_url" label="Privacy Policy URL (HTTPS)" type="url" :value="$privacyUrl" placeholder="https://yourdomain.com/privacy" />
                </div>
            </div>

            <x-admin-password-confirm id="branding-admin-password" />

            <div class="platform-save-actions">
                <x-button primary><x-icon name="check" />Save branding</x-button>
            </div>
        </form>
    </x-card>

    <div class="stack">
        <x-card title="Saved identity" description="The same logo and browser icon appear on both sign-in pages and in SaaS Admin.">
            <div class="ps-brand-card">
                <div class="ps-brand-mark">
                    @if($hasLogo)
                        <img src="{{ route('platform.brand.asset', 'logo') }}?v={{ $v['asset_v'] ?? 1 }}" alt="{{ $brandName }} logo">
                    @else
                        <span>{{ $brandMark !== '' ? $brandMark : mb_substr($brandName, 0, 1) }}</span>
                    @endif
                </div>
                <div>
                    <strong>{{ $brandName }}</strong>
                    <small class="muted">{{ $tagline !== '' ? $tagline : 'Interior BOQ & Studio SaaS Platform' }}</small>
                </div>
            </div>

            <div class="ps-preview-list">
                <div class="ps-preview-row">
                    <span>Browser title suffix</span>
                    <strong>{{ $titleSuffix !== '' ? $titleSuffix : $brandName }}</strong>
                </div>
                <div class="ps-preview-row">
                    <span>Logo &amp; Favicon</span>
                    <strong>{{ $hasLogo ? 'Custom logo' : 'Monogram' }} · {{ $hasFavicon ? 'Custom icon' : 'Default' }}</strong>
                </div>
                <div class="ps-preview-row">
                    <span>Active color palette</span>
                    <strong>{{ ($brandThemes ?? App\Domain\Tenancy\ClientTheme::labels())[$brandTheme] ?? ucfirst($brandTheme) }}</strong>
                </div>
            </div>

            <a class="button" href="{{ route('platform.settings.show', 'theme') }}">
                <x-icon name="palette" />Open 15-Palette Theme Picker
            </a>
        </x-card>
    </div>
</div>
