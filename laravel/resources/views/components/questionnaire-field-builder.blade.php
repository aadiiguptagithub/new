@use('App\Domain\Crm\LeadFormSchema')
@props(['definition' => '', 'step' => '2', 'visit' => false, 'steps' => false, 'contactStep' => ''])
{{-- "steps": a website lead form, whose fields can stand in the steps of a wizard (form_type in the same form). --}}
<section class="client-field-builder stack lf-editor-section" data-form-field-builder @if($steps) data-step-names="{{ json_encode(LeadFormSchema::STEP_NAMES) }}" @endif>
        <div data-field-builder-fallback>
            <label class="field">Field definitions
                <textarea name="definition" rows="5" maxlength="6000" required>{{ old('definition', $definition) }}</textarea>
            </label>
            <p class="muted">One field per line: Label | text, textarea or select | required | comma-separated choices.@if($steps) For a step-by-step form, write == Step name == above the fields of each step.@endif</p>
        </div>
        <div class="stack" data-field-builder-editor hidden>
            <div class="lf-editor-head">
                <span class="lf-step-title"><span class="lf-step-badge">{{ $step }}</span>{{ $visit ? 'Visit questions' : 'Enquiry fields' }}</span>
                <div class="row">
                    @if($steps)<x-button type="button" data-step-add hidden><x-icon name="layers" />Add step</x-button>@endif
                    <x-button type="button" data-field-builder-add><x-icon name="add" />{{ $visit ? 'Add new question' : 'Add field' }}</x-button>
                </div>
            </div>
            @if($visit)
                <small class="muted">Click any BOQ preset chip below to add common fields quickly, or add your own custom questions.</small>
                <div class="sv-vq-preset-bar" aria-label="Quick-add BOQ fields">
                    <button type="button" class="sv-vq-preset-chip" data-field-preset data-preset-label="Room / Space Name" data-preset-type="select" data-preset-choices="Living / Dining, Master Bedroom, Kids / Guest Bedroom, Modular Kitchen, Bathroom, Foyer, Balcony, Whole Property">+ Room name</button>
                    <button type="button" class="sv-vq-preset-chip" data-field-preset data-preset-label="Area (sq ft)" data-preset-type="number">+ Area (sq ft)</button>
                    <button type="button" class="sv-vq-preset-chip" data-field-preset data-preset-label="Dimensions (L x W x H in ft)" data-preset-type="text">+ Dimensions</button>
                    <button type="button" class="sv-vq-preset-chip" data-field-preset data-preset-label="Estimated Budget / Price (INR)" data-preset-type="number">+ Estimated price</button>
                    <button type="button" class="sv-vq-preset-chip" data-field-preset data-preset-label="Material / Finish Grade" data-preset-type="select" data-preset-choices="Economy, Standard, Premium, Luxury">+ Material grade</button>
                    <button type="button" class="sv-vq-preset-chip" data-field-preset data-preset-label="Work Scope Required" data-preset-type="select" data-preset-choices="Full Turnkey, Carpentry & Storage, Modular Kitchen, False Ceiling & Lighting, Painting, Flooring, Civil & Electrical">+ Work scope</button>
                    <button type="button" class="sv-vq-preset-chip" data-field-preset data-preset-label="Target Completion Date" data-preset-type="date">+ Target date</button>
                    <button type="button" class="sv-vq-preset-chip" data-field-preset data-preset-label="BOQ Notes & Measurements" data-preset-type="textarea">+ BOQ notes</button>
                </div>
            @else<small class="muted" data-builder-note>Full name, Phone number, and Email are included automatically at the top of every enquiry form.</small>@endif
            <div class="stack" data-field-builder-rows></div>
            @if($steps)
                <div class="lf-step-row lf-step-last" data-contact-step hidden>
                    <span class="lf-step-no" data-step-number></span>
                    <input type="text" name="contact_step" maxlength="60" value="{{ old('contact_step', $contactStep) }}" placeholder="{{ LeadFormSchema::CONTACT_STEP }}" aria-label="Name of the last step">
                    <small class="muted">Name, phone, email and consent. Always the last step.</small>
                </div>
            @endif
        </div>
        @if($steps)
            <template data-step-template>
                <div class="lf-step-row" data-field-step>
                    <span class="lf-step-no" data-step-number></span>
                    <input type="text" maxlength="60" data-step-title placeholder="Name of this step">
                    <div class="row">
                        <x-button type="button" data-step-field-add><x-icon name="add" />Field</x-button>
                        <x-button type="button" data-step-up aria-label="Move step up"><x-icon name="up" class="icon-inline" /></x-button>
                        <x-button type="button" data-step-down aria-label="Move step down"><x-icon name="down" class="icon-inline" /></x-button>
                        <x-button type="button" data-step-remove title="Its fields move to the step next to it">Remove</x-button>
                    </div>
                    <small class="muted" data-step-empty hidden>No fields yet. Add one, or choose this step in a field.</small>
                </div>
            </template>
        @endif
        <template data-field-builder-template>
            <fieldset class="client-field-row stack">
                <legend>Field</legend>
                <div class="form-grid">
                    <label class="field">Question / field label<input type="text" maxlength="100" data-field-label required placeholder="e.g. Property type (2BHK / 3BHK / Villa)"></label>
                    <label class="field">Answer type
                        <select data-field-type>
                            <option value="text">Short text</option>
                            <option value="location">Site address</option>
                            <option value="number">Number</option>
                            <option value="date">Date</option>
                            <option value="select">Dropdown choices</option>
                            <option value="textarea">Multi-line details</option>
                        </select>
                    </label>
                </div>
                <label class="field" data-field-choices-wrap hidden>Dropdown options (comma separated)<input type="text" maxlength="1514" data-field-choices placeholder="2BHK Apartment, 3BHK Apartment, Independent Villa"></label>
                <div class="client-field-actions">
                    <label class="row" @if($visit) hidden @endif><input type="checkbox" data-field-required><span>Required field</span></label>
                    @if($steps)<label class="lf-field-step" data-field-step-wrap hidden>Step <select data-field-step-select></select></label>@endif
                    <div class="row">
                        <x-button type="button" data-field-up aria-label="Move field up"><x-icon name="up" class="icon-inline" /></x-button>
                        <x-button type="button" data-field-down aria-label="Move field down"><x-icon name="down" class="icon-inline" /></x-button>
                        <x-button type="button" data-field-remove>Remove</x-button>
                    </div>
                </div>
            </fieldset>
        </template>
    </section>
