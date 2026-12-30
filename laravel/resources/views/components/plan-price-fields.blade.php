@props(['monthly' => '', 'annual' => '', 'version' => null, 'idPrefix' => ''])
<div class="form-grid">
    <x-input :id="$idPrefix.'monthly_price'" name="monthly_price" label="Monthly price (₹)" :value="$monthly" inputmode="decimal" autocomplete="off" pattern="[0-9]{1,7}(\.[0-9]{1,2})?" placeholder="0.00" required />
    <x-input :id="$idPrefix.'annual_price'" name="annual_price" label="Yearly price (₹)" :value="$annual" inputmode="decimal" autocomplete="off" pattern="[0-9]{1,7}(\.[0-9]{1,2})?" placeholder="0.00" required />
    <x-input :id="$idPrefix.'quarterly_price'" name="quarterly_price" label="Quarterly price (₹)" :value="$version ? str_replace(',', '', $version->quarterlyPrice()) : ''" inputmode="decimal" autocomplete="off" pattern="[0-9]{1,7}(\.[0-9]{1,2})?" placeholder="Empty = monthly × 3" />
    <x-input :id="$idPrefix.'half_yearly_price'" name="half_yearly_price" label="Half-yearly price (₹)" :value="$version ? str_replace(',', '', $version->halfYearlyPrice()) : ''" inputmode="decimal" autocomplete="off" pattern="[0-9]{1,7}(\.[0-9]{1,2})?" placeholder="Empty = monthly × 6" />
</div>
<x-input :id="$idPrefix.'currency'" name="currency" label="Currency" value="INR" readonly />
<div class="form-grid">
    <x-input :id="$idPrefix.'seat_limit'" name="seat_limit" label="Team seats" type="number" :value="$version?->seat_limit ?? 1" min="0" max="100000" required />
    <x-input :id="$idPrefix.'project_limit'" name="project_limit" label="Projects (0 = no projects)" type="number" :value="$version?->project_limit ?? 0" min="0" max="1000000" required />
    <x-input :id="$idPrefix.'boq_limit'" name="boq_limit" label="Lead BOQs (0 = unlimited)" type="number" :value="$version?->boq_limit ?? 0" min="0" max="1000000" required />
    <x-input :id="$idPrefix.'quotation_limit'" name="quotation_limit" label="Quotations (0 = unlimited)" type="number" :value="$version?->quotation_limit ?? 0" min="0" max="1000000" required />
    <x-input :id="$idPrefix.'widget_limit'" name="widget_limit" label="Widget forms (0 = unlimited)" type="number" :value="$version?->widget_limit ?? 0" min="0" max="100000" required />
    <x-input :id="$idPrefix.'lead_limit'" name="lead_limit" label="Leads a month when “Unlimited leads” is off (0 = no limit)" type="number" :value="$version ? App\Domain\Entitlements\PlanExtras::savedLeads($version->id) : 0" min="0" max="1000000" required />
    <x-input :id="$idPrefix.'ai_limit'" name="ai_limit" :label="'AI questions a day with the app\'s shared AI (empty = '.App\Domain\Ai\AiCompanyControl::DAILY_REQUESTS.', 0 = none)'" type="number" :value="$version ? App\Domain\Entitlements\PlanExtras::aiPerDay($version->id) : null" min="0" max="100000" />
    <x-input :id="$idPrefix.'whatsapp_qr_limit'" name="whatsapp_qr_limit" :label="'WhatsApp QR numbers (0 = standard, '.config('whatsapp.max_numbers').')'" type="number" :value="$version?->whatsapp_qr_limit ?? 0" min="0" max="100" required />
    <x-input :id="$idPrefix.'whatsapp_api_limit'" name="whatsapp_api_limit" :label="'WhatsApp API numbers (0 = standard, '.config('whatsapp.max_numbers').')'" type="number" :value="$version?->whatsapp_api_limit ?? 0" min="0" max="100" required />
    <x-input :id="$idPrefix.'storage_limit_gb'" name="storage_limit_gb" label="Storage (GB)" :value="App\Domain\Entitlements\StorageAllowance::gigabytes($version?->storage_limit_bytes ?? 1000000000)" inputmode="decimal" pattern="[0-9]{1,4}(\.[0-9]{1,9})?" required />
    <div class="field">
        <input type="hidden" name="meta_integration" value="0">
        <label><input type="checkbox" name="meta_integration" value="1" @checked(old('meta_integration', $version?->meta_integration ?? false))> Include Meta Ads integration</label>
        <input type="hidden" name="google_integration" value="0">
        <label><input type="checkbox" name="google_integration" value="1" @checked(old('google_integration', $version?->google_integration ?? false))> Include Google Ads integration</label>
        <small class="muted">Integration access requires the provider module to be configured.</small>
    </div>
    <x-plan-feature-fields :version="$version" />
</div>
<p class="muted">Limits and features are saved with this price version. Existing subscriptions keep their assigned version. 1 GB = 1,000,000,000 bytes.</p>
<p class="muted">Enter prices with up to two decimal places. New versions remain drafts until you publish them.</p>
