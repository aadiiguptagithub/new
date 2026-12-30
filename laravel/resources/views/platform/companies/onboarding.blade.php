@use('App\Domain\Entitlements\PlanPrice')

<x-drawer id="new-company" class="company-onboarding" title="Onboard new company" description="Create a customer workspace, assign a plan, and set the owner login password directly (no SMTP needed)." :initial-open="($errors->any() && old('form') === 'new-company') || (! $errors->any() && request()->query('add') === '1')" icon-close wide>
    <form id="create-company" class="stack" method="post" enctype="multipart/form-data" action="{{ route('platform.companies.store') }}" data-submit-once data-slug-form>
        <x-plan-mutation-fields form="new-company" />

        <fieldset class="company-onboarding-section stack">
            <legend>01 · Company and primary contact</legend>
            <x-company-fields onboarding />
        </fieldset>

        <fieldset class="company-onboarding-section form-grid">
            <legend>02 · Business information</legend>
            @include('platform.companies.business-fields', ['company' => []])
        </fieldset>

        @if($canAssignPlan)
            <fieldset class="company-onboarding-section stack">
                <legend>03 · Onboarding documents (optional)</legend>
                <p class="muted">{{ $scannerReady ? 'Optional PDF, PNG or JPG files up to 1 MB each. Uploaded files stay private and are scanned before access.' : 'Document scanning is unavailable. You can add documents from the company profile once scanning resumes.' }}</p>
                <div class="form-grid">
                    @foreach($documentTypes as $type => $label)
                        <label class="field">{{ $label }}
                            <input type="file" name="documents[{{ $type }}]" accept=".pdf,.png,.jpg,.jpeg" @disabled(! $scannerReady)>
                            @error('documents.'.$type)<span class="field-error">{{ $message }}</span>@enderror
                        </label>
                    @endforeach
                </div>
            </fieldset>
        @endif

        <fieldset class="company-onboarding-section form-grid">
            <legend>04 · Subscription &amp; workspace</legend>
            <div class="stack">
                <x-input name="slug" label="Workspace slug *" required maxlength="80" pattern="[a-z0-9]+(-[a-z0-9]+)*" placeholder="e.g. studio-riverfront" aria-describedby="company-slug-help" data-slug-target />
                <p class="muted" id="company-slug-help">Auto-filled from company name. Lowercase letters, numbers, and hyphens only.</p>
            </div>
            @if($canAssignPlan)
                <label class="field">Subscription plan *
                    <select name="plan" required>
                        <option value="">Select a published plan</option>
                        @foreach($plans as $plan)
                            <option value="{{ $plan->public_id }}" @selected(old('plan') === $plan->public_id)>{{ $plan->name }} · ₹{{ PlanPrice::formatIndian((int) $plan->monthly_amount_minor) }}/mo</option>
                        @endforeach
                    </select>
                    @error('plan')<span class="field-error">{{ $message }}</span>@enderror
                </label>
                <label class="field">Billing cycle
                    <select name="cycle">
                        @foreach(\App\Domain\Entitlements\BillingCycle::options() as $cycleValue => $cycleName)
                            <option value="{{ $cycleValue }}" @selected(old('cycle', 'monthly') === $cycleValue)>{{ $cycleName }}</option>
                        @endforeach
                    </select>
                </label>
                @php
                    $defaultTrialDays = (int) ($platformGeneral['default_trial_days'] ?? 14);
                @endphp
                <label class="field">Account status
                    <select name="initial_status">
                        <option value="trial">Trial · {{ $defaultTrialDays }} days</option>
                        <option value="active" @selected(old('initial_status') === 'active')>Active · Free plans only</option>
                    </select>
                    @error('initial_status')<span class="field-error">{{ $message }}</span>@enderror
                </label>
                @if($plans->isEmpty())
                    <p class="muted field-wide">Publish a plan in <a href="{{ route('platform.plans.index') }}">Plans &amp; pricing</a> before onboarding a company.</p>
                @endif
                <p class="muted field-wide">Paid plans start with a trial. Paid activation requires a verified billing payment.</p>
            @endif
        </fieldset>

        <fieldset class="company-onboarding-section stack">
            <legend>05 · Owner access</legend>
            @if($canAssignPlan)
                <x-input id="new-company-owner-password" name="owner_password" type="password" label="Owner login password * (min 12 characters)" minlength="12" maxlength="72" autocomplete="new-password" placeholder="Enter initial password (min 12 characters)" required />
                <p class="muted">The owner signs in with their email, this password and the workspace PIN. The PIN is created with the company and emailed to the contact email. Give them the password yourself.</p>
            @else
                <p class="muted">The owner uses their email to sign in and sets their password via a single-use invitation link. The workspace PIN is in the same email.</p>
            @endif
        </fieldset>

        <x-admin-password-confirm id="new-company-admin-password" label="Super Admin password to create company" compact />
    </form>
    <x-slot:footer>
        <x-button type="button" data-dialog-close>Cancel</x-button>
        <x-button form="create-company" primary :disabled="$canAssignPlan && $plans->isEmpty()"><x-icon name="check" />Create company</x-button>
    </x-slot:footer>
</x-drawer>
