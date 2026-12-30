@use('App\Domain\Crm\LeadFormSchema')
@use('App\Domain\Crm\WidgetDesigns')
@php
    $app = $record?->appearance ? (is_array($record->appearance) ? $record->appearance : (json_decode((string) $record->appearance, true) ?: [])) : [];
    $formDomId = $formId ?? ($record ? 'lead-form-edit-'.$record->public_id : 'lead-form-create');
    $currentDesign = old('design', WidgetDesigns::resolve($app['design'] ?? null, $app['layout'] ?? null, $app['accent'] ?? null, $record?->theme ?? null));
    $designList = WidgetDesigns::all();
    $formType = old('form_type', $app['type'] ?? 'single');
@endphp
<form id="{{ $formDomId }}" action="{{ route('workspace.lead-forms.publish', ['form' => $record?->public_id]) }}" method="post" class="stack" data-submit-once>
    @csrf
    <input type="hidden" name="revision" value="{{ $record?->revision ?? 0 }}">
    <input type="hidden" name="kind" value="{{ $kind }}">
    <input type="hidden" name="theme" value="{{ old('theme', $record?->theme ?? 'orange') }}">
    @if($fromDirectory ?? false)<input type="hidden" name="from_directory" value="1">@endif

    <x-ai-autofill
        context="lead_form"
        placeholder="e.g. Luxury Villa & Penthouse Turnkey Consultation popup with property size, city & budget dropdowns…"
    />

    @if($kind === 'lead')
        <section class="stack lf-editor-section">
            <div class="lf-editor-head">
                <span class="lf-step-title"><span class="lf-step-badge">1</span>Form type</span>
            </div>
            <div class="lf-type-grid" role="radiogroup" aria-label="Form type">
                <label class="lf-type-card">
                    <input type="radio" name="form_type" value="single" @checked($formType === 'single')>
                    <svg viewBox="0 0 72 52" aria-hidden="true"><rect x="1" y="1" width="70" height="50" rx="6"/><path d="M10 11h30M10 20h52M10 28h52M10 36h52"/><path class="lf-type-accent" d="M10 44h22"/></svg>
                    <span><strong>Single page</strong><small class="muted">All questions together. Good for short forms.</small></span>
                </label>
                <label class="lf-type-card">
                    <input type="radio" name="form_type" value="wizard" @checked($formType === 'wizard')>
                    <svg viewBox="0 0 72 52" aria-hidden="true"><rect x="1" y="1" width="70" height="50" rx="6"/><path class="lf-type-accent" d="M10 11h14"/><path d="M29 11h14M48 11h14"/><path d="M11 21h22v10H11zM39 21h22v10H39z"/><path class="lf-type-accent" d="M40 43h22"/></svg>
                    <span><strong>Step by step (wizard)</strong><small class="muted">A few questions at a time, contact details last.</small></span>
                </label>
            </div>
            @error('form_type')<span class="field-error">{{ $message }}</span>@enderror
        </section>
    @endif

    <section class="stack lf-editor-section">
        <div class="lf-editor-head">
            <span class="lf-step-title"><span class="lf-step-badge">{{ $kind === 'lead' ? '2' : '1' }}</span>Form details &amp; CTA</span>
        </div>
        <div class="form-grid">
            <x-input name="title" label="Form title *" :value="$record?->title ?? ''" maxlength="100" required placeholder="e.g. Full Home Interior Consultation" />
            @if($kind === 'questionnaire')
                @php
                    $forLeads = (bool) old('questionnaire_for_leads', $record?->questionnaire_for_leads ?? true);
                    $forSiteVisits = (bool) old('questionnaire_for_site_visits', $record?->questionnaire_for_site_visits ?? false);
                    $questionnaireUsage = old('questionnaire_usage', $forSiteVisits ? ($forLeads ? 'both' : 'site_visit') : 'lead');
                @endphp
                <label class="field">Questionnaire type
                    <select name="questionnaire_usage">
                        <option value="lead" @selected($questionnaireUsage === 'lead')>Lead</option>
                        <option value="site_visit" @selected($questionnaireUsage === 'site_visit')>Site Visit</option>
                        <option value="both" @selected($questionnaireUsage === 'both')>Both</option>
                    </select>
                    @error('questionnaire_usage')<span class="field-error">{{ $message }}</span>@enderror
                    @error('questionnaire_for_leads')<span class="field-error">{{ $message }}</span>@enderror
                </label>
            @endif
            @if($kind === 'lead')
                <label class="field">Interior service
                    <select name="service">
                        @foreach(['Full Home', 'Kitchen', 'Wardrobe', 'Consultation', 'Commercial', 'Renovation', 'General'] as $srv)
                            <option value="{{ $srv }}" @selected(($app['service'] ?? 'Consultation') === $srv)>{{ $srv }}</option>
                        @endforeach
                    </select>
                </label>
                <x-input name="button" label="Submit button text" :value="$app['button'] ?? 'Book Free Consultation'" maxlength="60" />
                <x-input name="slug" label="URL slug (optional)" :value="$app['slug'] ?? ($record ? \Illuminate\Support\Str::slug($record->title) : '')" maxlength="48" placeholder="home-interior-consultation" />
            @endif
        </div>
        @if($kind === 'lead')
            <label class="field">Short subtitle / intro
                <textarea name="intro" rows="2" maxlength="240" placeholder="Share your floor plan & spaces — our interior team will prepare a room-wise estimate.">{{ old('intro', $app['intro'] ?? '') }}</textarea>
            </label>
            <x-input name="success" label="Thank-you message" :value="$app['success'] ?? 'Thank you! Your enquiry has been received. Our interior team will contact you shortly.'" maxlength="240" />
            <label class="field">Allowed website domains (optional)
                <textarea name="origins" rows="2" maxlength="1000" placeholder="Leave blank to accept popup leads from any external website, or enter https://yourdomain.com (one per line) to restrict domains &amp; enable iframe embeds.">{{ old('origins', $record?->origins ? implode("\n", json_decode((string) $record->origins, true) ?: []) : '') }}</textarea>
            </label>
        @endif
    </section>

    @if($kind === 'lead')
        <section class="stack lf-editor-section">
            <div class="lf-editor-head">
                <span class="lf-step-title"><span class="lf-step-badge">3</span>Select popup design (10 styles)</span>
                <a class="button" href="{{ route('workspace.widget-studio.index') }}" target="_blank" rel="noopener noreferrer"><x-icon name="eye" />Preview designs</a>
            </div>
            <div class="ws-design-grid" role="radiogroup" aria-label="Select popup widget design">
                @foreach($designList as $dKey => $dMeta)
                    <label class="ws-design-card">
                        <x-widget-thumb :design="$dKey" />
                        <input
                            type="radio"
                            name="design"
                            value="{{ $dKey }}"
                            @checked($currentDesign === $dKey)
                        >
                        <span class="ws-design-swatch" data-ws-swatch="{{ $dKey }}" aria-hidden="true"></span>
                        <span class="ws-design-name">{{ $dMeta['name'] }}</span>
                    </label>
                @endforeach
            </div>
            <div class="form-grid">
                <label class="field">Website popup trigger
                    <select name="trigger_mode">
                        <option value="button" @selected(($app['trigger_mode'] ?? 'button') === 'button')>Website Header Button Click</option>
                        <option value="floating" @selected(($app['trigger_mode'] ?? '') === 'floating')>Floating Corner Button + Header Click</option>
                        <option value="timer" @selected(($app['trigger_mode'] ?? '') === 'timer')>Auto-Popup after 4s + Header Click</option>
                    </select>
                </label>
                <label class="field">Font family
                    <select name="font">
                        <option value="outfit" @selected(($app['font'] ?? 'outfit') === 'outfit')>Outfit (Modern Studio)</option>
                        <option value="system" @selected(($app['font'] ?? '') === 'system')>System UI</option>
                    </select>
                </label>
            </div>
        </section>
    @endif

    <x-questionnaire-field-builder :definition="$definition" :step="$kind === 'lead' ? '4' : '2'" :steps="$kind === 'lead'" :contact-step="$app['contact_step'] ?? LeadFormSchema::CONTACT_STEP" />

    @unless($hideSubmit ?? false)
        <div><x-button primary>{{ $record === null ? 'Save & Publish Form' : 'Publish Updated Version' }}</x-button></div>
    @endunless
</form>
