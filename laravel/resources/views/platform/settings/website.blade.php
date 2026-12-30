@php
    $v = $settings['values'];
    $w = $websiteDefaults ?? [];
@endphp

<x-card title="What comes from where" description="Home, Features, Integrations and Pricing are fixed pages with the SmoothSales logo and design. The parts below change from SaaS Admin.">
    <ul class="ps-web-sources">
        <li><strong>Software list, features and prices</strong> — <a href="{{ route('platform.software.index') }}">Website software</a></li>
        <li><strong>BOQ software prices</strong> — <a href="{{ route('platform.plans.index') }}">Plans &amp; pricing</a> (published plans only)</li>
        <li><strong>Privacy, terms and support links</strong> — <a href="{{ route('platform.settings.show', 'branding') }}">Branding &amp; legal</a></li>
        <li><strong>Contact form leads</strong> — <a href="{{ route('platform.website-leads.index') }}">Website leads</a>@if(($websiteLeadCount ?? 0) > 0) <x-badge tone="warning">{{ $websiteLeadCount }} new</x-badge>@endif</li>
        <li><strong>Sign in button</strong> — opens the BOQ software page, where customers sign in or create an account</li>
    </ul>
</x-card>

<form class="stack" method="post" action="{{ route('platform.settings.update', 'website') }}" data-submit-once>
    @method('PATCH')
    <x-plan-mutation-fields form="platform-settings" :revision="$settings['revision']" />

    <x-card title="1 · Title and search text" description="Shown in the browser tab and in search results.">
        <x-input name="site_title" label="Website title (home page)" :value="$v['site_title'] ?? ($w['site_title'] ?? '')" maxlength="70" />
        <label class="field">Search description
            <textarea name="meta_description" rows="2" maxlength="200">{{ old('meta_description', $v['meta_description'] ?? ($w['meta_description'] ?? '')) }}</textarea>
        </label>
        @error('meta_description')<p class="field-error" role="alert">{{ $message }}</p>@enderror
    </x-card>

    <x-card title="2 · Contact details" description="Used by the Call and WhatsApp buttons and the footer. Clear a field to remove it from the website.">
        <div class="form-grid smtp-fields">
            <x-input name="contact_phone" label="Phone number" :value="$w['contact_phone'] ?? ''" maxlength="24" placeholder="+91 98765 43210" />
            <x-input name="whatsapp_number" label="WhatsApp number" :value="$w['whatsapp_number'] ?? ''" maxlength="16" placeholder="+91 98765 43210" />
            <x-input name="contact_email" type="email" label="Contact email" :value="$w['contact_email'] ?? ''" maxlength="254" placeholder="sales@example.com" />
        </div>
        <p class="muted">Phone and email fall back to the support contacts in General settings when left empty.</p>
    </x-card>

    <x-card title="3 · Footer" description="Company details at the bottom of every page.">
        <div class="form-grid smtp-fields">
            <x-input name="company_name" label="Company name (copyright line)" :value="$w['company_name'] ?? ''" maxlength="120" />
        </div>
        <label class="field">Footer description
            <textarea name="footer_note" rows="2" maxlength="240">{{ old('footer_note', $v['footer_note'] ?? ($w['footer_note'] ?? '')) }}</textarea>
        </label>
        @error('footer_note')<p class="field-error" role="alert">{{ $message }}</p>@enderror
        <label class="field">Office address (one line per row)
            <textarea name="address" rows="3" maxlength="300">{{ old('address', $w['address'] ?? '') }}</textarea>
        </label>
        @error('address')<p class="field-error" role="alert">{{ $message }}</p>@enderror
    </x-card>

    <x-admin-password-confirm id="website-admin-password" />

    <div class="platform-save-actions">
        <x-button primary><x-icon name="check" />Save website details</x-button>
    </div>
</form>
