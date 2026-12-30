@php
    $pct = max(0, min(100, (int) ($completeness ?? 0)));
    $studioInitials = \Illuminate\Support\Str::of((string) ($tenant->name ?? 'ST'))
        ->explode(' ')
        ->filter()
        ->take(2)
        ->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))
        ->implode('') ?: 'ST';
@endphp

@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => 'Company profile',
    'description' => 'Manage your studio identity, contact details, and tax info used across quotations and workspace headers.',
])
    @if($pendingPlan !== null)
        <x-card title="Complete your plan upgrade">
            <div class="split-row">
                <p class="flush">You selected <strong>{{ $pendingPlan->name }}</strong> ({{ $pendingPlan->monthly_amount_minor === 0 ? 'Free' : rtrim('₹'.$pendingPlan->monthlyPrice().'/mo '.app(\App\Domain\Billing\SaleTax::class)->note()) }}). Finish your studio profile below or proceed directly to checkout.</p>
                <a class="button button-primary" href="{{ route('workspace.billing.index', ['from' => 'website', 'plan' => $pendingPlan->public_id]) }}">Proceed to plan checkout</a>
            </div>
        </x-card>
    @endif

    <section class="card profile-summary">
        <div class="split-row">
            <div class="profile-summary-id">
                <span class="profile-avatar" aria-hidden="true">{{ $studioInitials }}</span>
                <div>
                    <h2 class="profile-summary-name">{{ $tenant->name }}</h2>
                    <p class="muted profile-summary-meta">{{ $tenant->city ?: 'City not set' }} · {{ $account->email }}</p>
                </div>
            </div>
            <div class="profile-meter">
                <div class="profile-meter-head">
                    <span class="muted profile-meter-label">Profile completeness</span>
                    <x-badge :tone="$pct >= 80 ? 'success' : 'warning'">{{ $pct }}%</x-badge>
                </div>
                <progress class="profile-progress" value="{{ $pct }}" max="100" aria-label="Profile completeness">{{ $pct }}%</progress>
            </div>
        </div>
    </section>

    <form class="stack stack-roomy" method="post" action="{{ route('workspace.profile.update') }}" data-submit-once>
        @csrf
        @method('PATCH')
        <input type="hidden" name="revision" value="{{ $tenant->revision }}">

        <x-card title="Studio identity & contact" description="Shown on client proposals, PDF quotations, and workspace communications.">
            <div class="field-grid field-grid-240">
                <label class="field field-snug">
                    <span class="field-label-row"><strong>Studio / company name *</strong><x-info-tip text="Official business name displayed on your workspace and quotations." /></span>
                    <input type="text" name="name" value="{{ old('name', $tenant->name) }}" maxlength="120" required>
                    @error('name')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                </label>

                <label class="field field-snug">
                    <span class="field-label-row"><strong>Primary contact name *</strong><x-info-tip text="Owner or main representative printed on quotation contact blocks." /></span>
                    <input type="text" name="contact_name" value="{{ old('contact_name', $tenant->contact_name) }}" maxlength="120" required>
                    @error('contact_name')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                </label>

                <label class="field field-snug">
                    <span class="field-label-row"><strong>Phone number</strong><x-info-tip text="Studio contact number shown on shared client web links and PDF proposals." /></span>
                    <input type="tel" name="phone" value="{{ old('phone', $tenant->phone) }}" maxlength="24" placeholder="+91 98765 43210">
                    @error('phone')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                </label>

                <label class="field field-snug">
                    <span class="field-label-row"><strong>City</strong><x-info-tip text="Primary operating city of your interior design studio." /></span>
                    <input type="text" name="city" value="{{ old('city', $tenant->city) }}" maxlength="80" placeholder="Mumbai">
                    @error('city')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                </label>

                <label class="field field-snug field-span">
                    <span class="field-label-row"><strong>Business type</strong><x-info-tip text="Helps categorize your studio profile across billing and onboarding." /></span>
                    <select name="business_type">
                        <option value="">Select business type</option>
                        @foreach($businessTypes as $typeKey => $typeLabel)
                            <option value="{{ $typeKey }}" @selected(old('business_type', $tenant->business_type) === $typeKey)>{{ $typeLabel }}</option>
                        @endforeach
                    </select>
                    @error('business_type')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                </label>
            </div>
        </x-card>

        <x-card title="Tax, registration & address" description="Optional legal details printed on your commercial documents and office address.">
            <div class="field-grid field-grid-260">
                <label class="field field-snug">
                    <span class="field-label-row"><strong>GSTIN / Tax ID (optional)</strong><x-info-tip text="Displayed on A4 quotation headers/footers when filled." /></span>
                    <input type="text" name="gstin" value="{{ old('gstin', $tenant->gstin) }}" maxlength="32" placeholder="e.g. 27ABCDE1234F1Z5">
                    @error('gstin')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                </label>

                <label class="field field-snug">
                    <span class="field-label-row"><strong>Company registration / PAN (optional)</strong><x-info-tip text="Internal or quotation registration reference for your business entity." /></span>
                    <input type="text" name="registration_reference" value="{{ old('registration_reference', $tenant->registration_reference) }}" maxlength="80" placeholder="e.g. PAN / CIN / LLPIN">
                    @error('registration_reference')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                </label>
            </div>

            <div class="field-grid field-grid-260 field-next">
                <label class="field field-snug">
                    <span class="field-label-row"><strong>Studio address</strong><x-info-tip text="Full office/studio address printed on quotation headers." /></span>
                    <textarea name="business_address" rows="3" maxlength="320" placeholder="Floor, building name, street, city &amp; PIN code">{{ old('business_address', $tenant->business_address) }}</textarea>
                    @error('business_address')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                </label>

                <label class="field field-snug">
                    <span class="field-label-row"><strong>Team &amp; project workflow notes (optional)</strong><x-info-tip text="Private internal note describing your studio team size and focus." /></span>
                    <textarea name="onboarding_notes" rows="3" maxlength="500" placeholder="Team size, residential/commercial focus, preferred BOQ format…">{{ old('onboarding_notes', $tenant->onboarding_notes) }}</textarea>
                    @error('onboarding_notes')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                </label>
            </div>

            <div class="form-footer-bar">
                <span class="muted text-note">Logo, favicon &amp; colors are configured in <a href="{{ route('workspace.appearance.edit') }}">Theme &amp; Appearance</a>.</span>
                <x-button :primary="true" type="submit"><x-icon name="check" />Save company profile</x-button>
            </div>
        </x-card>
    </form>

    <div class="field-grid field-grid-280">
        <x-card title="Team & workspace PIN">
            <div class="smtp-setting-row">
                <div>
                    <strong>Workspace PIN &amp; co-workers</strong>
                    <p class="muted tight-note">View your workspace PIN or email login credentials to team members.</p>
                </div>
                <a class="button no-shrink" href="{{ route('workspace.team.index') }}">Team &amp; Roles</a>
            </div>
        </x-card>
    </div>
@endcomponent
