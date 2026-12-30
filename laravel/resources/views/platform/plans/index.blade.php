@use('App\Domain\Entitlements\StorageAllowance')

@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Plans & pricing', 'description' => 'Configure SaaS subscription tiers, workspace limits, and live website pricing.', 'heroScreen' => 'plans'])
    @slot('pageActions')
        <div class="row">
            <a class="button" href="{{ app(App\Domain\Platform\Actions\SoftwareCatalog::class)->workspacePricingPage() }}" target="_blank" rel="noopener noreferrer"><x-icon name="external" />Live pricing page</a>
            @can('manage', App\Domain\Entitlements\Models\Plan::class)
                <x-button primary type="button" data-dialog-open="create-plan"><x-icon name="add" />New plan</x-button>
            @endcan
        </div>
    @endslot

    @if($errors->has('admin_password') && in_array(old('form'), ['quick-edit-plan', 'quick-delete-plan'], true))
        <div class="notice notice-error" role="alert">{{ $errors->first('admin_password') }}</div>
    @endif

    <x-kpi-cards aria-label="Plan catalogue metrics" :items="[
        ['label' => 'Total plans', 'value' => number_format((int) $planMetrics->total), 'note' => 'All pricing tiers in catalogue', 'icon' => 'layers'],
        ['label' => 'Published plans', 'value' => number_format((int) $planMetrics->published), 'note' => 'Live on storefront & onboarding', 'icon' => 'shield'],
        ['label' => 'Draft & archived', 'value' => number_format((int) $planMetrics->draft + (int) $planMetrics->archived), 'note' => (int) $planMetrics->draft.' draft · '.(int) $planMetrics->archived.' archived', 'icon' => 'edit'],
        ['label' => 'Studios on a plan', 'value' => number_format((int) $planMetrics->subscribers), 'note' => 'Free, trial and paid together', 'icon' => 'building'],
    ]" />

    <section class="card">
        <div class="preview-table-toolbar">
            <form method="get" action="{{ route('platform.plans.index') }}" class="plan-filter-bar">
                <input type="search" name="search" value="{{ $filters['search'] ?? '' }}" maxlength="80" aria-label="Search plan name or code" placeholder="Search plan name or code…">
                <select name="status" aria-label="Filter by status">
                    @foreach(['' => 'All statuses', 'published' => 'Published', 'draft' => 'Draft', 'archived' => 'Archived'] as $value => $label)
                        <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <select name="sort" aria-label="Sort plans">
                    <option value="" @selected(empty($filters['sort']))>Sort: Name</option>
                    <option value="code" @selected(($filters['sort'] ?? '') === 'code')>Sort: Code</option>
                </select>
                <x-button>Search</x-button>
                <a class="button" href="{{ route('platform.plans.index') }}">Clear</a>
            </form>
        </div>
    </section>

    <section aria-label="Pricing plans" class="plan-grid">
        @forelse($plans as $plan)
            @php
                $price = $plan->publishedVersion ?? $plan->latestVersion;
                $editVersion = $plan->latestVersion ?? $plan->publishedVersion;
                $statusVal = $plan->status->value;
                $friendlyPlan = \App\Support\FriendlyUrl::ref($plan->code, $plan->public_id, $plan->code ?: $plan->name);
                $monthlyMinor = $price ? (int) $price->monthly_amount_minor : 0;
                $annualMinor = $price ? (int) $price->annual_amount_minor : 0;
                $yearlySavingsPct = ($monthlyMinor > 0 && $annualMinor > 0 && $annualMinor < ($monthlyMinor * 12))
                    ? (int) round((1 - ($annualMinor / ($monthlyMinor * 12))) * 100)
                    : 0;
                $canDeletePlan = (bool) ($planDeletable[$plan->id] ?? false);
            @endphp
            <article class="card plan-card">
                <div class="card-body plan-card-body">
                    <div class="plan-card-top">
                        <div>
                            <h2>{{ $plan->name }}</h2>
                            <code class="plan-code-pill">{{ $plan->code }}</code>
                        </div>
                        <div class="row">
                            <x-badge :class="'company-status company-status-'.($statusVal === 'published' ? 'active' : ($statusVal === 'draft' ? 'trial' : 'suspended'))" :tone="$statusVal === 'published' ? 'success' : 'neutral'">{{ ucfirst($statusVal) }}</x-badge>
                            @if(in_array($plan->id, $hiddenPlans, true))<x-badge tone="warning">Hidden</x-badge>@endif
                        </div>
                    </div>

                    @if($price)
                        <div class="plan-price-box">
                            <p class="plan-price">{{ \App\Support\Money::format((int) $price->monthly_amount_minor, (string) $price->currency) }}<small> / month</small></p>
                            <div class="plan-annual-row">
                                <span class="muted">{{ \App\Support\Money::format((int) $price->annual_amount_minor, (string) $price->currency) }} / year</span>
                                @if($yearlySavingsPct > 0)
                                    <span class="plan-save-pill">Save {{ $yearlySavingsPct }}%</span>
                                @endif
                            </div>
                            @if((int) $price->monthly_amount_minor > 0)
                                <div class="plan-annual-row plan-term-row">
                                    <span class="muted">{{ \App\Support\Money::format(\App\Domain\Entitlements\BillingCycle::amountFromVersion($price, 'quarterly'), (string) $price->currency) }} / 3 months</span>
                                    <span class="muted">{{ \App\Support\Money::format(\App\Domain\Entitlements\BillingCycle::amountFromVersion($price, 'half_yearly'), (string) $price->currency) }} / 6 months</span>
                                </div>
                            @endif
                        </div>
                    @endif

                    @if($plan->description)
                        <p class="plan-card-desc muted">{{ $plan->description }}</p>
                    @endif

                    @if($plan->latest_version_id !== $plan->published_version_id)
                        <div class="ps-status-banner">
                            <x-icon name="clock" />
                            <span>@if($statusVal === 'archived')Archived plan - Unpublished draft v{{ $plan->latestVersion?->version }}@else Draft v{{ $plan->latestVersion?->version }} awaiting publication @endif</span>
                        </div>
                    @endif

                    @if($price)
                        <ul class="plan-inclusions">
                            <li><x-icon name="check" /><span><strong>{{ number_format((int) $price->seat_limit) }}</strong> team seats</span></li>
                            <li><x-icon name="check" /><span><strong>{{ number_format((int) $price->project_limit) }}</strong> projects</span></li>
                            <li><x-icon name="check" /><span><strong>{{ StorageAllowance::label((int) $price->storage_limit_bytes) }}</strong> storage</span></li>
                            <li><x-icon name="check" /><span><strong>{{ (int) ($price->boq_limit ?? 0) === 0 ? 'Unlimited' : number_format((int) $price->boq_limit) }}</strong> lead BOQs · <strong>{{ (int) ($price->quotation_limit ?? 0) === 0 ? 'Unlimited' : number_format((int) $price->quotation_limit) }}</strong> quotations</span></li>
                            <li><x-icon name="check" /><span><strong>{{ (int) ($price->widget_limit ?? 0) === 0 ? 'Unlimited' : number_format((int) $price->widget_limit) }}</strong> website widget forms</span></li>
                            <li @class(['is-muted' => ! ($price->personal_whatsapp || $price->whatsapp_business_api)])><x-icon :name="($price->personal_whatsapp || $price->whatsapp_business_api) ? 'check' : 'close'" /><span>WhatsApp QR: <strong>{{ App\Domain\Entitlements\Models\PlanVersion::whatsAppLabel($price, 'qr') }}</strong>, API: <strong>{{ App\Domain\Entitlements\Models\PlanVersion::whatsAppLabel($price, 'official') }}</strong></span></li>
                            <li @class(['is-muted' => ! ($price->meta_integration || $price->google_integration)])>
                                <x-icon :name="($price->meta_integration || $price->google_integration) ? 'check' : 'close'" />
                                <span>
                                    @if($price->meta_integration && $price->google_integration)
                                        Meta &amp; Google Ads integrations included
                                    @elseif($price->meta_integration)
                                        Meta Ads included · Google Ads locked
                                    @elseif($price->google_integration)
                                        Google Ads included · Meta Ads locked
                                    @else
                                        Meta &amp; Google Ads not included
                                    @endif
                                </span>
                            </li>
                        </ul>
                    @endif

                    <div class="plan-card-footer">
                        <div class="plan-card-actions">
                            <a class="button button-primary plan-card-cta" href="{{ route('platform.plans.show', ['publicId' => $friendlyPlan]) }}">View plan</a>
                            @can('manage', App\Domain\Entitlements\Models\Plan::class)
                                @if($statusVal !== 'archived' && $editVersion)
                                    <x-button
                                        type="button"
                                        data-dialog-open="quick-edit-plan"
                                        data-plan-action="{{ route('platform.plans.update', ['publicId' => $plan->public_id]) }}"
                                        data-plan-revision="{{ $plan->revision }}"
                                        data-plan-name="{{ $plan->name }}"
                                        data-plan-description="{{ $plan->description ?? '' }}"
                                        data-plan-monthly="{{ str_replace(',', '', $editVersion->monthlyPrice()) }}"
                                        data-plan-annual="{{ str_replace(',', '', $editVersion->annualPrice()) }}"
                                        data-plan-quarterly="{{ str_replace(',', '', $editVersion->quarterlyPrice()) }}"
                                        data-plan-half-yearly="{{ str_replace(',', '', $editVersion->halfYearlyPrice()) }}"
                                        data-plan-automation="{{ $editVersion->automation_level ?? 'none' }}"
                                        data-plan-flags="{{ json_encode(collect(\App\Http\Requests\Platform\PlanMutationRequest::FEATURE_FLAGS)->mapWithKeys(fn ($flag) => [$flag => (bool) ($editVersion->{$flag} ?? false)])->all()) }}"
                                        data-plan-seats="{{ $editVersion->seat_limit }}"
                                        data-plan-projects="{{ $editVersion->project_limit }}"
                                        data-plan-boqs="{{ (int) ($editVersion->boq_limit ?? 0) }}"
                                        data-plan-quotations="{{ (int) ($editVersion->quotation_limit ?? 0) }}"
                                        data-plan-widgets="{{ (int) ($editVersion->widget_limit ?? 0) }}"
                                        data-plan-leads="{{ App\Domain\Entitlements\PlanExtras::savedLeads($editVersion->id) }}"
                                        data-plan-ai="{{ App\Domain\Entitlements\PlanExtras::aiPerDay($editVersion->id) }}"
                                        data-plan-qr-numbers="{{ (int) ($editVersion->whatsapp_qr_limit ?? 0) }}"
                                        data-plan-api-numbers="{{ (int) ($editVersion->whatsapp_api_limit ?? 0) }}"
                                        data-plan-storage="{{ StorageAllowance::gigabytes($editVersion->storage_limit_bytes) }}"
                                        data-plan-meta="{{ $editVersion->meta_integration ? '1' : '0' }}"
                                        data-plan-google="{{ ($editVersion->google_integration ?? false) ? '1' : '0' }}"
                                        data-plan-published="{{ $statusVal === 'published' ? '1' : '0' }}"
                                        aria-label="Edit {{ $plan->name }}"
                                    ><x-icon name="edit" />Edit</x-button>
                                @endif
                                <x-button
                                    type="button"
                                    class="plan-delete-btn"
                                    data-dialog-open="quick-delete-plan"
                                    data-plan-delete-action="{{ route('platform.plans.destroy', ['publicId' => $plan->public_id]) }}"
                                    data-plan-show-url="{{ route('platform.plans.show', ['publicId' => $friendlyPlan]) }}"
                                    data-plan-revision="{{ $plan->revision }}"
                                    data-plan-name="{{ $plan->name }}"
                                    data-plan-code="{{ $plan->code }}"
                                    data-plan-deletable="{{ $canDeletePlan ? '1' : '0' }}"
                                    aria-label="Delete {{ $plan->name }}"
                                ><x-icon name="trash" />Delete</x-button>
                            @endcan
                        </div>
                    </div>
                </div>
            </article>
        @empty
            <x-card class="plan-empty" title="Pricing plans">
                <x-empty-state title="No matching plans">Create a new plan or clear your filters to see the pricing catalogue.</x-empty-state>
            </x-card>
        @endforelse
    </section>

    <nav class="pagination" aria-label="Plan pages">{{ $plans->links('components.directory-pagination') }}</nav>

    @can('manage', App\Domain\Entitlements\Models\Plan::class)
        <x-drawer id="create-plan" title="New plan" description="Choose a unique plan code, pricing, and workspace limits to save as the first draft." :initial-open="$errors->any() && old('form') === 'create-plan'" icon-close wide>
            <form id="create-plan-form" method="post" action="{{ route('platform.plans.store') }}" class="stack" data-submit-once data-slug-form>
                <x-plan-mutation-fields form="create-plan" />
                <div class="form-grid">
                    <x-input name="name" label="Plan name *" maxlength="100" placeholder="e.g. Studio Pro" required />
                    <x-input name="code" label="Plan code *" maxlength="48" pattern="[a-z][a-z0-9\-]*" placeholder="studio-pro" required />
                </div>
                <x-input name="description" label="Description (optional)" maxlength="1000" placeholder="Ideal for growing interior design & turnkey studios." />
                <x-plan-price-fields />
                <x-admin-password-confirm id="create-plan-admin-password" compact />
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button :primary="true" form="create-plan-form"><x-icon name="check" />Create plan</x-button>
            </x-slot:footer>
        </x-drawer>

        <x-drawer id="quick-edit-plan" title="Edit plan" description="Update plan name, description, pricing, and workspace limits." icon-close wide>
            <form id="quick-edit-plan-form" method="post" action="" class="stack" data-submit-once data-quick-edit-plan-form>
                @method('patch')
                <x-plan-mutation-fields form="quick-edit-plan" />
                <input type="hidden" name="revision" value="1" data-qe-revision>
                <input type="hidden" name="currency" value="INR">
                <div class="form-grid">
                    <x-input id="qe-name" name="name" label="Plan name *" maxlength="100" required />
                    <x-input id="qe-description" name="description" label="Description (optional)" maxlength="1000" />
                </div>
                <div class="form-grid">
                    <x-input id="qe-monthly" name="monthly_price" label="Monthly price (₹) *" inputmode="decimal" autocomplete="off" pattern="[0-9]{1,7}(\.[0-9]{1,2})?" placeholder="0.00" required />
                    <x-input id="qe-annual" name="annual_price" label="Yearly price (₹) *" inputmode="decimal" autocomplete="off" pattern="[0-9]{1,7}(\.[0-9]{1,2})?" placeholder="0.00" required />
                    <x-input id="qe-quarterly" name="quarterly_price" label="Quarterly price (₹)" inputmode="decimal" autocomplete="off" pattern="[0-9]{1,7}(\.[0-9]{1,2})?" placeholder="Empty = monthly × 3" />
                    <x-input id="qe-half-yearly" name="half_yearly_price" label="Half-yearly price (₹)" inputmode="decimal" autocomplete="off" pattern="[0-9]{1,7}(\.[0-9]{1,2})?" placeholder="Empty = monthly × 6" />
                </div>
                <div class="form-grid">
                    <x-input id="qe-seats" name="seat_limit" label="Team seats *" type="number" min="0" max="100000" required />
                    <x-input id="qe-projects" name="project_limit" label="Projects (0 = no projects) *" type="number" min="0" max="1000000" required />
                    <x-input id="qe-boqs" name="boq_limit" label="Lead BOQs (0 = unlimited) *" type="number" min="0" max="1000000" required />
                    <x-input id="qe-quotations" name="quotation_limit" label="Quotations (0 = unlimited) *" type="number" min="0" max="1000000" required />
                    <x-input id="qe-widgets" name="widget_limit" label="Widget forms (0 = unlimited) *" type="number" min="0" max="100000" required />
                    <x-input id="qe-leads" name="lead_limit" label="Leads a month when “Unlimited leads” is off (0 = no limit) *" type="number" min="0" max="1000000" required />
                    <x-input id="qe-ai" name="ai_limit" :label="'AI questions a day with the app\'s shared AI (empty = '.App\Domain\Ai\AiCompanyControl::DAILY_REQUESTS.', 0 = none)'" type="number" min="0" max="100000" />
                    <x-input id="qe-qr-numbers" name="whatsapp_qr_limit" :label="'WhatsApp QR numbers (0 = standard, '.config('whatsapp.max_numbers').') *'" type="number" min="0" max="100" required />
                    <x-input id="qe-api-numbers" name="whatsapp_api_limit" :label="'WhatsApp API numbers (0 = standard, '.config('whatsapp.max_numbers').') *'" type="number" min="0" max="100" required />
                    <x-input id="qe-storage" name="storage_limit_gb" label="Storage (GB) *" inputmode="decimal" pattern="[0-9]{1,4}(\.[0-9]{1,9})?" required />
                    <div class="field">
                        <input type="hidden" name="meta_integration" value="0">
                        <label><input id="qe-meta" type="checkbox" name="meta_integration" value="1"> Include Meta Ads integration</label>
                        <input type="hidden" name="google_integration" value="0">
                        <label><input id="qe-google" type="checkbox" name="google_integration" value="1"> Include Google Ads integration</label>
                    </div>
                    <x-plan-feature-fields prefix="qe" />
                </div>
                <div class="smtp-setting-row">
                    <input type="hidden" name="publish_now" value="0">
                    <div>
                        <label for="qe-publish-now"><strong>Publish changes immediately</strong></label>
                        <p class="muted">When checked, this new version goes live right away (requires at least 1 team seat).</p>
                    </div>
                    <span class="smtp-switch">
                        <input id="qe-publish-now" type="checkbox" role="switch" name="publish_now" value="1">
                        <span aria-hidden="true"></span>
                    </span>
                </div>
                <x-admin-password-confirm id="quick-edit-plan-admin-password" compact />
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button :primary="true" form="quick-edit-plan-form"><x-icon name="check" />Save plan changes</x-button>
            </x-slot:footer>
        </x-drawer>

        <x-drawer id="quick-delete-plan" title="Delete plan" description="Permanently remove an unused plan and its draft versions." icon-close>
            <form id="quick-delete-plan-form" method="post" action="" class="stack" data-submit-once data-quick-delete-plan-form>
                @method('delete')
                <x-plan-mutation-fields form="quick-delete-plan" />
                <input type="hidden" name="revision" value="1" data-qd-revision>
                <div class="ps-preview-list">
                    <div class="ps-preview-row"><span>Plan name</span><strong data-qd-name>—</strong></div>
                    <div class="ps-preview-row"><span>Plan code</span><strong><code data-qd-code>—</code></strong></div>
                </div>
                <div class="ps-status-banner" data-qd-allowed-box>
                    <x-icon name="trash" />
                    <span>This unused plan and its version history will be permanently deleted. This action cannot be undone.</span>
                </div>
                <div class="ps-status-banner" data-qd-blocked-box hidden>
                    <x-icon name="shield" />
                    <span>This plan is currently linked to company subscriptions or billing records and cannot be deleted. Open the plan to <strong>Archive</strong> it instead.</span>
                </div>
                <div data-qd-password-wrap>
                    <x-admin-password-confirm id="quick-delete-plan-admin-password" label="Super Admin password to delete plan" compact always />
                </div>
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <a class="button button-primary" href="{{ route('platform.plans.index') }}" data-qd-archive-link hidden>Open plan to archive</a>
                <x-button form="quick-delete-plan-form" class="plan-delete-confirm-btn" data-qd-submit><x-icon name="trash" />Delete plan</x-button>
            </x-slot:footer>
        </x-drawer>
    @endcan
@endcomponent
