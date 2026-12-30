@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => 'Workspace settings',
    'description' => 'Configure studio defaults for new leads, BOQs, and quotations. Already saved quotations stay unchanged.',
])
    <form class="stack stack-roomy" method="post" action="{{ route('workspace.settings.update') }}" data-submit-once>
        @csrf
        @method('PATCH')
        <input type="hidden" name="revision" value="{{ $settings['revision'] }}">

        <x-card title="Project & property dropdown options" description="Default options shown when adding or editing leads, site visits, and projects.">
            <div class="field-grid field-grid-280">
                <label class="field field-snug">
                    <span class="field-label-row">
                        <strong>Project types (one per line)</strong>
                        <x-info-tip text="Used as dropdown options in Leads, Site Visits, Projects, and Filters (e.g. Full Home Interior, Modular Kitchen, Office Fit-out)." />
                    </span>
                    <textarea name="project_types" rows="5" maxlength="2430" placeholder="Full Home Interior&#10;Modular Kitchen&#10;Office Fit-out" required>{{ old('project_types', implode("\n", $settings['values']['project_types'])) }}</textarea>
                    @if($errors->has('project_types') || $errors->has('project_types.*'))<span class="field-error" role="alert">{{ $errors->first('project_types') ?: $errors->first('project_types.*') }}</span>@endif
                    <small class="muted field-hint">Where used: Lead intake, Site Visits, Projects &amp; filters. Add one option per line.</small>
                </label>

                <label class="field field-snug">
                    <span class="field-label-row">
                        <strong>Property types (one per line)</strong>
                        <x-info-tip text="Used to classify client spaces like 2BHK, 3BHK, Villa, Commercial Office, or Retail Shop." />
                    </span>
                    <textarea name="property_types" rows="5" maxlength="2430" placeholder="2BHK Apartment&#10;3BHK Apartment&#10;Villa / Bungalow&#10;Commercial Office" required>{{ old('property_types', implode("\n", $settings['values']['property_types'])) }}</textarea>
                    @if($errors->has('property_types') || $errors->has('property_types.*'))<span class="field-error" role="alert">{{ $errors->first('property_types') ?: $errors->first('property_types.*') }}</span>@endif
                    <small class="muted field-hint">Where used: Lead profile, Site Visit details &amp; property filters.</small>
                </label>
            </div>
        </x-card>

        <x-card title="Office working hours" description="Your studio's calling hours (India time). Follow-ups planned from a call are kept inside these hours.">
            <div class="field-grid field-grid-220">
                <label class="field field-snug">
                    <span class="field-label-row">
                        <strong>Office opens at</strong>
                        <x-info-tip text="Follow-ups set for Tomorrow, In 2 Days, In 3 Days or Next Week are planned at this time." />
                    </span>
                    <input type="time" name="office_opens" value="{{ old('office_opens', $settings['values']['office_opens']) }}" required @error('office_opens') aria-invalid="true" @enderror>
                    @error('office_opens')<span class="field-error" role="alert">{{ $message }}</span>@enderror
                    <small class="muted field-hint">Where used: Morning time of day-based follow-ups and the first time slot in the call drawer calendar.</small>
                </label>

                <label class="field field-snug">
                    <span class="field-label-row">
                        <strong>Office closes at</strong>
                        <x-info-tip text="&quot;In 1 Hour&quot; or &quot;In 2 Hours&quot; that lands after this time moves to the next opening time." />
                    </span>
                    <input type="time" name="office_closes" value="{{ old('office_closes', $settings['values']['office_closes']) }}" required @error('office_closes') aria-invalid="true" @enderror>
                    @error('office_closes')<span class="field-error" role="alert">{{ $message }}</span>@enderror
                    <small class="muted field-hint">Where used: Last time slot in the call drawer calendar. A custom follow-up date is never moved.</small>
                </label>
            </div>
            <small class="muted field-hint">Applies to follow-ups planned from now on. Follow-ups already planned keep their time.</small>
        </x-card>

        <x-card title="Default pricing & tax rules" description="Prefills new unsaved BOQ & measurement calculations automatically. Existing saved quotations are never modified.">
            <div class="field-grid field-grid-220">
                <label class="field field-snug">
                    <span class="field-label-row">
                        <strong>Default markup % (0–1000)</strong>
                        <x-info-tip text="Profit/margin percentage automatically prefilled over base cost in new unsaved BOQ calculations." />
                    </span>
                    <input type="number" name="markup_percent" min="0" max="1000" step="0.0001" maxlength="9" value="{{ old('markup_percent', $settings['values']['markup_percent'] ?? '') }}" placeholder="e.g. 20" @error('markup_percent') aria-invalid="true" @enderror>
                    @error('markup_percent')<span class="field-error" role="alert">{{ $message }}</span>@enderror
                    <small class="muted field-hint">Need: Auto-fills studio margin on new BOQs. Override anytime per BOQ.</small>
                </label>

                <label class="field field-snug">
                    <span class="field-label-row">
                        <strong>Default discount % (0–100)</strong>
                        <x-info-tip text="Optional default client discount prefilled in new BOQ/measurement calculations." />
                    </span>
                    <input type="number" name="discount_percent" min="0" max="100" step="0.0001" maxlength="9" value="{{ old('discount_percent', $settings['values']['discount_percent'] ?? '') }}" placeholder="e.g. 5" @error('discount_percent') aria-invalid="true" @enderror>
                    @error('discount_percent')<span class="field-error" role="alert">{{ $message }}</span>@enderror
                    <small class="muted field-hint">Need: Auto-fills standard discount on new estimates (keep 0 for none).</small>
                </label>

                <label class="field field-snug">
                    <span class="field-label-row">
                        <strong>Default tax / GST % (0–100)</strong>
                        <x-info-tip text="Default GST/tax rate prefilled on new BOQs and quotation summaries (e.g. 18 for GST)." />
                    </span>
                    <input type="number" name="tax_percent" min="0" max="100" step="0.0001" maxlength="9" value="{{ old('tax_percent', $settings['values']['tax_percent'] ?? '') }}" placeholder="e.g. 18" @error('tax_percent') aria-invalid="true" @enderror>
                    @error('tax_percent')<span class="field-error" role="alert">{{ $message }}</span>@enderror
                    <small class="muted field-hint">Where used: Prefills tax/GST on new unsaved BOQ calculations.</small>
                </label>
            </div>
        </x-card>

        <x-card title="Quotation branding & footer" description="Displayed on A4 PDF downloads and shared client web-link proposals. Logo & colors are managed in Theme & Appearance.">
            <div class="field-grid field-grid-240">
                <label class="field field-snug">
                    <span class="field-label-row">
                        <strong>Quotation brand name</strong>
                        <x-info-tip text="Studio name printed in the header of A4 quotation PDFs and client web proposal pages." />
                    </span>
                    <input type="text" name="brand_name" maxlength="120" value="{{ old('brand_name', $settings['values']['brand_name'] ?? '') }}" @error('brand_name') aria-invalid="true" @enderror placeholder="e.g. Ankit Interiors Studio">
                    @error('brand_name')<span class="field-error" role="alert">{{ $message }}</span>@enderror
                    <small class="muted field-hint">Where used: Header title on all quotation PDFs &amp; client web links.</small>
                </label>

                <label class="field field-snug">
                    <span class="field-label-row">
                        <strong>Company tagline</strong>
                        <x-info-tip text="Short subtitle displayed directly under your studio name on proposals." />
                    </span>
                    <input type="text" name="brand_tagline" maxlength="160" value="{{ old('brand_tagline', $settings['values']['brand_tagline'] ?? '') }}" @error('brand_tagline') aria-invalid="true" @enderror placeholder="e.g. Turnkey Interior Design & Build">
                    @error('brand_tagline')<span class="field-error" role="alert">{{ $message }}</span>@enderror
                    <small class="muted field-hint">Where used: Subtitle below brand name on quotation headers.</small>
                </label>

                <label class="field field-snug">
                    <span class="field-label-row">
                        <strong>Quotation footer note</strong>
                        <x-info-tip text="Small note printed at the bottom of every quotation page." />
                    </span>
                    <input type="text" name="quote_footer" maxlength="240" value="{{ old('quote_footer', $settings['values']['quote_footer'] ?? '') }}" @error('quote_footer') aria-invalid="true" @enderror placeholder="e.g. Valid for 15 days · Subject to site measurement">
                    @error('quote_footer')<span class="field-error" role="alert">{{ $message }}</span>@enderror
                    <small class="muted field-hint">Where used: Footer bar of A4 PDFs &amp; shared quotation web links.</small>
                </label>
            </div>

            <label class="field field-snug field-next">
                <span class="field-label-row">
                    <strong>Default quotation terms</strong>
                    <x-info-tip text="Studio reference note for your default commercial terms on new quotation workflows." />
                </span>
                <textarea name="quote_terms" rows="4" maxlength="1000" placeholder="Add default payment validity, material warranty, or site handover notes...">{{ old('quote_terms', $settings['values']['quote_terms'] ?? '') }}</textarea>
                @error('quote_terms')<span class="field-error" role="alert">{{ $message }}</span>@enderror
                <small class="muted field-hint">Existing issued quotations stay unchanged. Contact, address &amp; GSTIN are edited in <a href="{{ route('workspace.profile.show') }}">Company profile</a>.</small>
            </label>

            <div class="form-footer-bar">
                <span class="muted text-note">Changes apply only to new unsaved work going forward.</span>
                <x-button primary type="submit"><x-icon name="check" />Save workspace defaults</x-button>
            </div>
        </x-card>
    </form>
@endcomponent
