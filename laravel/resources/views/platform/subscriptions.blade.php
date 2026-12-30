@use('App\Domain\Entitlements\BillingCycle')
@use('App\Domain\Entitlements\PlanPrice')
@use('App\Domain\Entitlements\StorageAllowance')

@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Subscriptions', 'description' => 'Manage customer plans, trials, renewals, and workspace access states.', 'heroScreen' => 'subscriptions'])
    @slot('pageActions')
        <div class="row">
            @if(! empty($filters['company']) || ! empty($filters['plan']))
                <a class="button" href="{{ route('platform.subscriptions.index') }}"><x-icon name="back" />All subscriptions</a>
            @endif
            @can('manage', App\Domain\Entitlements\Models\Subscription::class)
                <x-button :primary="true" type="button" data-dialog-open="start-trial"><x-icon name="add" />Start company trial</x-button>
            @endcan
        </div>
    @endslot

    @if(! empty($filters['plan']))
        <p class="notice">Filtered plan <strong>{{ $filterPlanName ?? 'Unavailable' }}</strong>. Summary counts include all subscriptions. The register below shows matching records only.</p>
    @endif
    <x-kpi-cards aria-label="Subscription metrics" :items="[
        ['label' => 'Total subscriptions', 'value' => number_format((int) $metrics->total), 'note' => 'All workspace plans assigned', 'icon' => 'subscription'],
        ['label' => 'Active', 'value' => number_format((int) $metrics->active), 'note' => 'Live paid & free workspaces', 'icon' => 'shield'],
        ['label' => 'Active trials', 'value' => number_format((int) $metrics->trial), 'note' => 'Workspaces in trial window', 'icon' => 'calendar'],
        ['label' => 'Needs attention', 'value' => number_format((int) $metrics->attention), 'note' => 'Grace, expired, or suspended', 'icon' => 'warning', 'tone' => (int) $metrics->attention > 0 ? 'danger' : null],
    ]" />

    @if($errors->any() && in_array(old('form'), ['subscription-action', 'subscription-manage'], true))
        <div class="notice notice-error" role="alert">{{ $errors->first('admin_password') ?: $errors->first() }}</div>
    @endif

    <section class="card">
        <header class="table-toolbar">
            <div>
                <h2>Subscription register</h2>
                <p class="muted">Assigned prices, seat allowances, and feature flags stay locked on each company’s saved plan version.</p>
            </div>
        </header>
        <div class="preview-table-toolbar">
            <form method="get" class="company-directory-filter" action="{{ route('platform.subscriptions.index') }}">
                @foreach(['company', 'plan'] as $scope)
                    @if(! empty($filters[$scope]))<input type="hidden" name="{{ $scope }}" value="{{ $filters[$scope] }}">@endif
                @endforeach
                <input type="search" name="search" aria-label="Search company or plan" placeholder="Search company or plan…" value="{{ $filters['search'] ?? '' }}" maxlength="80">
                <select name="status" aria-label="Recorded state">
                    <option value="">All states</option>
                    @foreach(['trial', 'active', 'grace', 'expired', 'suspended'] as $status)
                        <option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ ucfirst($status) }}</option>
                    @endforeach
                </select>
                <x-button>Search</x-button>
                <a class="button" href="{{ route('platform.subscriptions.index', Arr::only($filters, ['company', 'plan'])) }}">Clear</a>
            </form>
        </div>

        <div class="table-scroll" role="region" aria-label="Subscription table" tabindex="0">
            <table class="directory-table subscription-directory-table">
                <thead>
                    <tr>
                        <th scope="col">Company</th>
                        <th scope="col">Plan &amp; limits</th>
                        <th scope="col">Plan price</th>
                        <th scope="col">Period end</th>
                        <th scope="col">Status</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($subscriptions as $subscription)
                        @php
                            $friendlyCompany = \App\Support\FriendlyUrl::ref($subscription->company_url_reference ?? null, $subscription->tenant, $subscription->company);
                            $friendlyPlan = \App\Support\FriendlyUrl::ref($subscription->plan_code ?? null, $subscription->plan, $subscription->plan_name);
                            $isSuspended = $subscription->status === 'suspended';
                            $effectiveState = (string) $subscription->effective_status;
                            $amountMinor = BillingCycle::amountFromVersion($subscription, (string) $subscription->cycle);
                            $periodLabel = BillingCycle::periodSuffix((string) $subscription->cycle);
                            $cycleName = BillingCycle::label((string) $subscription->cycle);
                            $renewFrom = \Carbon\CarbonImmutable::parse($subscription->ends_at, 'UTC')->max(now()->utc());
                            $termPrices = [];
                            $termEnds = [];
                            foreach (BillingCycle::VALUES as $term) {
                                $termPrices[$term] = \App\Support\Money::format(BillingCycle::amountFromVersion($subscription, $term), $subscription->currency);
                                $termEnds[$term] = \App\Support\DisplayTime::format(BillingCycle::addPeriod($renewFrom, $term)->toDateTimeString(), 'd M Y');
                            }
                            $initials = mb_strtoupper(collect(preg_split('/\s+/u', (string) $subscription->company, 3))->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode(''));
                        @endphp
                        <tr>
                            <th scope="row">
                                <div class="company-directory-identity">
                                    <span class="avatar" aria-hidden="true">{{ $initials ?: 'CO' }}</span>
                                    <div>
                                        @if($canOpenCompany)
                                            <a class="table-link-clean" href="{{ route('platform.companies.show', $friendlyCompany) }}"><strong>{{ $subscription->company }}</strong></a>
                                        @else
                                            <strong>{{ $subscription->company }}</strong>
                                        @endif
                                        <small class="muted">{{ $cycleName }} billing</small>
                                    </div>
                                </div>
                            </th>
                            <td>
                                @if($canOpenPlan)
                                    <a class="table-link-clean" href="{{ route('platform.plans.show', $friendlyPlan) }}"><strong>{{ $subscription->plan_name }}</strong></a>
                                @else
                                    <strong>{{ $subscription->plan_name }}</strong>
                                @endif
                                <small class="muted sub-plan-meta">
                                    v{{ $subscription->version }} · {{ $subscription->seat_limit }} seats · {{ $subscription->project_limit }} projects · {{ StorageAllowance::label((int) $subscription->storage_limit_bytes) }}
                                </small>
                            </td>
                            <td>
                                <strong>{{ $subscription->currency === 'INR' ? '₹' : $subscription->currency.' ' }}{{ PlanPrice::formatIndian($amountMinor) }}</strong>
                                <small class="muted">{{ $periodLabel }}</small>
                            </td>
                            <td>{{ \App\Support\DisplayTime::format($subscription->ends_at, 'd M Y') }}</td>
                            <td>
                                <x-badge :class="'company-status company-status-'.$effectiveState" :tone="$effectiveState === 'active' ? 'success' : 'neutral'">{{ ucfirst($effectiveState) }}</x-badge>
                            </td>
                            <td>
                                <div class="row company-directory-actions">
                                    @can('finance.manage')
                                        <a class="button" href="{{ route('platform.saas-invoices.index', ['company' => $friendlyCompany]) }}"><x-icon name="receipt" />Invoices</a>
                                    @endcan
                                    @can('manage', App\Domain\Entitlements\Models\Subscription::class)
                                        <x-button
                                            type="button"
                                            data-dialog-open="subscription-manage-drawer"
                                            data-sub-manage-url="{{ route('platform.subscriptions.change', ['publicId' => $subscription->subscription]) }}"
                                            data-sub-company="{{ $subscription->company }}"
                                            data-sub-plan-id="{{ $subscription->plan }}"
                                            data-sub-cycle="{{ $subscription->cycle }}"
                                            data-sub-end="{{ \App\Support\DisplayTime::format($subscription->ends_at, 'd M Y') }}"
                                            data-sub-prices="{{ json_encode($termPrices) }}"
                                            data-sub-ends="{{ json_encode($termEnds) }}"
                                            data-sub-revision="{{ $subscription->revision }}"
                                        ><x-icon name="edit" />Manage / renew</x-button>
                                        <x-button
                                            type="button"
                                            data-dialog-open="subscription-action-drawer"
                                            data-sub-action-url="{{ route('platform.subscriptions.change', ['publicId' => $subscription->subscription]) }}"
                                            data-sub-company="{{ $subscription->company }}"
                                            data-sub-plan="{{ $subscription->plan_name }} ({{ $cycleName }})"
                                            data-sub-revision="{{ $subscription->revision }}"
                                            data-sub-action="{{ $isSuspended ? 'resume' : 'suspend' }}"
                                            data-sub-label="{{ $isSuspended ? 'Resume access' : 'Suspend access' }}"
                                        ><x-icon :name="$isSuspended ? 'shield' : 'ban'" />{{ $isSuspended ? 'Resume access' : 'Suspend access' }}</x-button>
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6"><x-empty-state title="No matching subscriptions">Publish a plan with configured limits, then start a trial for an existing active company.</x-empty-state></td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <footer class="table-footer">{{ $subscriptions->links('components.directory-pagination') }}</footer>
    </section>

    <div class="ps-status-banner">
        <x-icon name="shield" />
        <span>Free plans can be activated without payment. Paid activations and renewals require verified billing. Suspending access pauses workspace use without extending the period end date.</span>
    </div>

    @can('manage', App\Domain\Entitlements\Models\Subscription::class)
        <x-drawer id="start-trial" class="company-onboarding" title="Start company trial" description="Assign a published plan trial or free subscription to an active company without an existing plan." :initial-open="$errors->any() && old('form') === 'start-trial'" icon-close wide>
            <form id="trial-form" method="post" action="{{ route('platform.subscriptions.store') }}" class="stack" data-submit-once>
                <x-plan-mutation-fields form="start-trial" />
                <fieldset class="company-onboarding-section form-grid">
                    <legend>01 · Company &amp; published plan</legend>
                    <div class="field">
                        <label for="trial-company">Company workspace *</label>
                        <input type="search" aria-label="Search unsubscribed company" placeholder="Search company name…" data-company-picker-input data-picker-url="{{ route('platform.api.companies.picker', ['scope' => 'unsubscribed']) }}" data-picker-target="trial-company" autocomplete="off">
                        <select id="trial-company" name="tenant" required>
                            <option value="">Choose company</option>
                            @foreach($companies as $company)
                                <option value="{{ $company->public_id }}" @selected(old('tenant') === $company->public_id)>{{ $company->name }}</option>
                            @endforeach
                        </select>
                        @error('tenant')<span class="field-error">{{ $message }}</span>@enderror
                    </div>
                    <div class="field">
                        <label for="trial-plan">Published plan *</label>
                        <select id="trial-plan" name="plan" required>
                            <option value="">Choose plan</option>
                            @foreach($plans as $plan)
                                <option value="{{ $plan->public_id }}" @selected(old('plan') === $plan->public_id)>{{ $plan->name }} · ₹{{ PlanPrice::formatIndian((int) $plan->monthly_amount_minor) }}/mo · {{ $plan->seat_limit }} seats</option>
                            @endforeach
                        </select>
                        @error('plan')<span class="field-error">{{ $message }}</span>@enderror
                    </div>
                </fieldset>
                <fieldset class="company-onboarding-section form-grid">
                    <legend>02 · Billing cycle &amp; trial window</legend>
                    <div class="field">
                        <label for="trial-cycle">Billing cycle</label>
                        <select id="trial-cycle" name="cycle">
                            @foreach(\App\Domain\Entitlements\BillingCycle::options() as $cycleValue => $cycleName)
                                <option value="{{ $cycleValue }}" @selected(old('cycle', 'monthly') === $cycleValue)>{{ $cycleName }}</option>
                            @endforeach
                        </select>
                    </div>
                    <label class="field">Assign as
                        <select name="assignment">
                            <option value="trial" @selected(old('assignment', 'trial') === 'trial')>Trial</option>
                            <option value="free" @selected(old('assignment') === 'free')>Active free subscription</option>
                        </select>
                        @error('assignment')<span class="field-error">{{ $message }}</span>@enderror
                    </label>
                    <x-input name="trial_days" label="Trial days" type="number" :value="(int) ($platformGeneral['default_trial_days'] ?? 14)" min="1" max="90" />
                    <x-input id="trial-grace-days" name="grace_days" label="Grace days (paid periods)" type="number" :value="(int) ($platformGeneral['default_grace_days'] ?? 7)" min="0" max="30" />
                    <p class="muted field-wide">Paid plans always get the default grace days from Settings → General (now {{ (int) ($platformGeneral['default_grace_days'] ?? 7) }}). Trials end without grace. Existing active studio members count toward the plan’s seat allowance.</p>
                </fieldset>
                <x-admin-password-confirm id="start-trial-admin-password" compact />
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button :primary="true" form="trial-form" :disabled="$companies->isEmpty() || $plans->isEmpty()"><x-icon name="check" />Start trial</x-button>
            </x-slot:footer>
        </x-drawer>

        <x-drawer id="subscription-action-drawer" title="Update subscription access" description="Suspend or resume workspace entitlement access immediately." icon-close>
            <form id="subscription-action-form" method="post" action="" class="stack" data-submit-once data-sub-action-form>
                <x-plan-mutation-fields form="subscription-action" />
                <input type="hidden" name="revision" value="1" data-sub-revision-input>
                <input type="hidden" name="action" value="suspend" data-sub-action-input>
                <div class="ps-preview-list">
                    <div class="ps-preview-row"><span>Company</span><strong data-sub-company-label>—</strong></div>
                    <div class="ps-preview-row"><span>Plan</span><strong data-sub-plan-label>—</strong></div>
                    <div class="ps-preview-row"><span>Action</span><strong data-sub-action-label>Suspend access</strong></div>
                </div>
                <div class="ps-status-banner">
                    <x-icon name="shield" />
                    <span>Suspending pauses workspace entitlement immediately without extending the subscription end date. Resuming evaluates remaining period or expiry.</span>
                </div>
                <x-admin-password-confirm id="sub-action-admin-password" compact />
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button :primary="true" form="subscription-action-form" data-sub-submit-btn>Confirm update</x-button>
            </x-slot:footer>
        </x-drawer>

        <x-drawer id="subscription-manage-drawer" title="Manage plan, cycle & renewal" description="Upgrade or downgrade plan tier, switch billing cycle, or renew this workspace subscription period." icon-close wide>
            <form id="subscription-manage-form" method="post" action="" class="stack" data-submit-once data-sub-manage-form>
                <x-plan-mutation-fields form="subscription-manage" />
                <input type="hidden" name="revision" value="1" data-sub-manage-revision>
                <div class="ps-preview-list">
                    <div class="ps-preview-row"><span>Company workspace</span><strong data-sub-manage-company>—</strong></div>
                </div>
                <div class="form-grid">
                    <label class="field">Operation *
                        <select name="action" data-sub-manage-operation>
                            <option value="change_plan">Upgrade / change plan</option>
                            <option value="renew">Renew billing period</option>
                            <option value="change_cycle">Switch billing cycle</option>
                            <option value="extend">Give extra days (no payment)</option>
                        </select>
                    </label>
                    <label class="field" data-sub-manage-plan-wrap>Published plan *
                        <select name="plan" data-sub-manage-plan>
                            @foreach($plans as $plan)
                                <option value="{{ $plan->public_id }}">{{ $plan->name }} · ₹{{ PlanPrice::formatIndian((int) $plan->monthly_amount_minor) }}/mo · {{ $plan->seat_limit }} seats</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="field">Billing cycle
                        <select name="cycle" data-sub-manage-cycle>
                            @foreach(BillingCycle::options() as $cycleValue => $cycleName)
                                <option value="{{ $cycleValue }}">{{ $cycleName }}</option>
                            @endforeach
                        </select>
                    </label>
                    <div data-extend-days hidden><x-input id="extend-days" name="days" label="Extra days (1 to 90) *" type="number" :value="7" min="1" max="90" disabled /></div>
                    <div data-renew-grace><x-input id="renew-grace-days" name="grace_days" label="Grace days (paid plans use the default from Settings)" type="number" :value="(int) ($platformGeneral['default_grace_days'] ?? 7)" min="0" max="30" /></div>
                </div>
                <x-input name="note" label="Audit / proration note (optional)" maxlength="240" placeholder="e.g. Upgraded to Studio Business on client request" />
                <label class="check-row" data-over-limit><input type="checkbox" name="accept_over_limit" value="1"> <span>Move even if it uses more than the plan allows. Nothing is deleted; the company only cannot add more.</span></label>
                <p class="notice" data-sub-impact aria-live="polite"></p>
            <x-admin-password-confirm id="sub-manage-admin-password" compact />
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button :primary="true" form="subscription-manage-form"><x-icon name="check" />Apply subscription change</x-button>
            </x-slot:footer>
        </x-drawer>
    @endcan
@endcomponent
