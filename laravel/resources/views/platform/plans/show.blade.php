@use('App\Domain\Entitlements\StorageAllowance')

@php
    $statusVal = $plan->status->value;
    $hasDraftUpdate = $plan->latest_version_id !== $plan->published_version_id;
    $entitlements = $plan->publishedVersion ?? $plan->latestVersion;
@endphp
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => $plan->name, 'description' => 'Review saved pricing versions, publish drafts, and inspect workspace entitlements.', 'heroScreen' => 'plans'])
    @slot('pageBeforeHeading')
        <div class="company-back">
            <a class="button" href="{{ route('platform.plans.index') }}"><x-icon name="back" />All plans</a>
        </div>
    @endslot
    @slot('pageIdentity')
        <div class="row company-identity-meta">
            <x-badge :class="'company-status company-status-'.($statusVal === 'published' ? 'active' : ($statusVal === 'draft' ? 'trial' : 'suspended'))" :tone="$statusVal === 'published' ? 'success' : 'neutral'">{{ ucfirst($statusVal) }}</x-badge>
            <code class="plan-code-pill">{{ $plan->code }}</code>
            @if($hidden)<x-badge tone="warning">Hidden from sale</x-badge>@endif
        </div>
    @endslot
    @slot('pageActions')
        <div class="row">
            @can('viewAny', App\Domain\Entitlements\Models\Subscription::class)
                <a class="button" href="{{ route('platform.subscriptions.index', ['plan' => $plan->code]) }}"><x-icon name="subscription" />View plan subscriptions</a>
            @endcan
            @if($statusVal === 'published')
                <a class="button" href="{{ app(App\Domain\Platform\Actions\SoftwareCatalog::class)->workspacePricingPage() }}" target="_blank" rel="noopener noreferrer"><x-icon name="external" />Live website</a>
            @endif
            @can('manage', App\Domain\Entitlements\Models\Plan::class)
                @if($statusVal !== 'archived')
                    <x-button type="button" data-dialog-open="edit-plan"><x-icon name="edit" />Edit plan</x-button>
                    <x-button type="button" data-dialog-open="version-plan"><x-icon name="add" />New price version</x-button>
                    @if($hasDraftUpdate || $statusVal === 'draft')
                        <x-button :primary="true" type="button" data-dialog-open="publish-plan"><x-icon name="check" />Publish latest draft</x-button>
                    @endif
                    @if($waitingCustomers > 0)
                        <x-button type="button" data-dialog-open="move-plan-customers"><x-icon name="users" />Move customers to v{{ $plan->publishedVersion->version }}</x-button>
                    @endif
                    @if($statusVal === 'published')
                        <x-button type="button" data-dialog-open="plan-visibility"><x-icon name="eye" />{{ $hidden ? 'Show for sale' : 'Hide from sale' }}</x-button>
                    @endif
                    <x-button type="button" data-dialog-open="archive-plan"><x-icon name="ban" />Archive plan</x-button>
                @else
                    <x-button :primary="true" type="button" data-dialog-open="reopen-plan"><x-icon name="refresh" />Open again</x-button>
                @endif
                <x-button type="button" class="plan-delete-btn" data-dialog-open="delete-plan"><x-icon name="trash" />Delete plan</x-button>
            @endcan
        </div>
    @endslot

    <x-kpi-cards aria-label="Plan summary" :items="[
        ['label' => 'Published pricing', 'value' => $plan->publishedVersion ? \App\Support\Money::format((int) $plan->publishedVersion->monthly_amount_minor, (string) $plan->publishedVersion->currency).'/mo' : 'Not published', 'note' => $plan->publishedVersion ? \App\Support\Money::format((int) $plan->publishedVersion->annual_amount_minor, (string) $plan->publishedVersion->currency).'/yr · Version '.$plan->publishedVersion->version : 'Publish draft to go live', 'icon' => 'card', 'tone' => $plan->publishedVersion ? 'success' : null],
        ['label' => 'Latest saved version', 'value' => \App\Support\Money::format((int) $plan->latestVersion->monthly_amount_minor, (string) $plan->latestVersion->currency).'/mo', 'note' => \App\Support\Money::format((int) $plan->latestVersion->annual_amount_minor, (string) $plan->latestVersion->currency).'/yr · v'.$plan->latestVersion->version.($hasDraftUpdate ? ' (Draft)' : ' (Live)'), 'icon' => 'layers'],
        ['label' => 'Assigned studios', 'value' => number_format((int) $subscriptionCount), 'note' => 'Subscribed to this plan', 'icon' => 'building'],
        ['label' => 'Team seats', 'value' => number_format((int) $entitlements->seat_limit), 'note' => number_format((int) $entitlements->project_limit).' projects · '.StorageAllowance::label((int) $entitlements->storage_limit_bytes).' storage', 'icon' => 'users'],
    ]" />

    @if($hasDraftUpdate && $statusVal !== 'archived')
        <div class="ps-status-banner">
            <x-icon name="clock" />
            <span>Draft <strong>Version {{ $plan->latestVersion->version }}</strong> ({{ \App\Support\Money::format((int) $plan->latestVersion->monthly_amount_minor, (string) $plan->latestVersion->currency) }}/mo · {{ \App\Support\Money::format((int) $plan->latestVersion->annual_amount_minor, (string) $plan->latestVersion->currency) }}/yr) has not replaced the published price yet. Click <strong>Publish latest draft</strong> above when ready.</span>
        </div>
    @endif

    <div class="ps-two-col">
        <x-card :title="$plan->publishedVersion ? 'Published version entitlements' : 'Draft version entitlements'" description="Existing subscriptions retain their assigned version’s price, limits, and features.">
            <div class="ps-preview-list">
                <div class="ps-preview-row"><span>Team seats</span><strong>{{ number_format((int) $entitlements->seat_limit) }} seats</strong></div>
                <div class="ps-preview-row"><span>Projects</span><strong>{{ number_format((int) $entitlements->project_limit) }} projects</strong></div>
                <div class="ps-preview-row"><span>Storage allowance</span><strong>{{ StorageAllowance::label((int) $entitlements->storage_limit_bytes) }}</strong></div>
                <div class="ps-preview-row"><span>Lead BOQs</span><strong>{{ (int) ($entitlements->boq_limit ?? 0) === 0 ? 'Unlimited' : number_format((int) $entitlements->boq_limit).' BOQs' }}</strong></div>
                <div class="ps-preview-row"><span>Quotations</span><strong>{{ (int) ($entitlements->quotation_limit ?? 0) === 0 ? 'Unlimited' : number_format((int) $entitlements->quotation_limit).' quotations' }}</strong></div>
                <div class="ps-preview-row"><span>Website widget forms</span><strong>{{ (int) ($entitlements->widget_limit ?? 0) === 0 ? 'Unlimited' : number_format((int) $entitlements->widget_limit).' widgets' }}</strong></div>
                <div class="ps-preview-row"><span>Leads</span><strong>{{ App\Domain\Entitlements\Models\PlanVersion::leadAllowanceLabel($entitlements) }}</strong></div>
                <div class="ps-preview-row"><span>AI questions (shared AI)</span><strong>{{ App\Domain\Ai\AiBudget::label(App\Domain\Entitlements\PlanExtras::aiPerDay((int) $entitlements->id)) }}</strong></div>
                <div class="ps-preview-row"><span>WhatsApp QR numbers</span><strong>{{ App\Domain\Entitlements\Models\PlanVersion::whatsAppLabel($entitlements, 'qr') }}</strong></div>
                <div class="ps-preview-row"><span>WhatsApp API numbers</span><strong>{{ App\Domain\Entitlements\Models\PlanVersion::whatsAppLabel($entitlements, 'official') }}</strong></div>
                <div class="ps-preview-row"><span>Meta Ads integration</span><x-badge :tone="$entitlements->meta_integration ? 'success' : 'neutral'">{{ $entitlements->meta_integration ? 'Included' : 'Not included' }}</x-badge></div>
                <div class="ps-preview-row"><span>Google Ads integration</span><x-badge :tone="($entitlements->google_integration ?? false) ? 'success' : 'neutral'">{{ ($entitlements->google_integration ?? false) ? 'Included' : 'Not included' }}</x-badge></div>
            </div>
        </x-card>

        <x-card title="Plan details" description="Storefront description and publication summary.">
            <div class="ps-preview-list">
                <div class="ps-preview-row"><span>Plan name</span><strong>{{ $plan->name }}</strong></div>
                <div class="ps-preview-row"><span>Plan code</span><strong><code>{{ $plan->code }}</code></strong></div>
                <div class="ps-preview-row"><span>Catalogue status</span><x-badge :tone="$statusVal === 'published' ? 'success' : 'neutral'">{{ ucfirst($statusVal) }}</x-badge></div>
                <div class="ps-preview-row"><span>Currency</span><strong>{{ $entitlements->currency }}</strong></div>
            </div>
            @if($plan->description)
                <p class="muted">{{ $plan->description }}</p>
            @endif
        </x-card>
    </div>

    <section class="card" aria-labelledby="version-heading">
        <header class="table-toolbar">
            <div>
                <h2 id="version-heading">Price version history</h2>
                <p class="muted">Saved price versions are immutable and retained even when the plan changes or is archived.</p>
            </div>
        </header>
        <div class="table-scroll" role="region" aria-label="Scrollable price history" tabindex="0">
            <table class="directory-table">
                <thead>
                    <tr>
                        <th>Version</th>
                        <th>Plan name</th>
                        <th>Monthly</th>
                        <th>Yearly</th>
                        <th>Limits</th>
                        <th>Saved</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($versions as $version)
                        @php
                            $vState = $version->id === $plan->published_version_id
                                ? 'Currently published'
                                : ($version->id === $plan->latest_version_id ? 'Latest draft' : 'Saved history');
                        @endphp
                        <tr>
                            <td><strong>v{{ $version->version }}</strong></td>
                            <td>{{ $version->name }}</td>
                            <td>{{ \App\Support\Money::format((int) $version->monthly_amount_minor, (string) $version->currency) }}
                                @if((int) $version->monthly_amount_minor > 0)
                                    <small class="muted sub-plan-meta">3 mo {{ \App\Support\Money::format($version->amountForCycle('quarterly'), (string) $version->currency) }} · 6 mo {{ \App\Support\Money::format($version->amountForCycle('half_yearly'), (string) $version->currency) }}</small>
                                @endif
                            </td>
                            <td>{{ \App\Support\Money::format((int) $version->annual_amount_minor, (string) $version->currency) }}</td>
                            <td><small class="muted">{{ $version->seat_limit }} seats · {{ $version->project_limit }} proj · {{ (int) ($version->boq_limit ?? 0) === 0 ? '∞' : $version->boq_limit }} BOQ · {{ (int) ($version->widget_limit ?? 0) === 0 ? '∞' : $version->widget_limit }} widgets · {{ StorageAllowance::label((int) $version->storage_limit_bytes) }}</small></td>
                            <td>{{ \App\Support\DisplayTime::format($version->created_at, 'd M Y, g:i a', true) }}</td>
                            <td><x-badge :tone="$version->id === $plan->published_version_id ? 'success' : 'neutral'">{{ $vState }}</x-badge></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <footer class="table-footer">{{ $versions->links('components.directory-pagination') }}</footer>
    </section>

    <x-card title="Recent plan activity" description="Immutable audit trail of plan versions, edits, and publication events.">
        @if($events->isNotEmpty())
            <ol class="company-timeline">
                @foreach($events as $event)
                    <li class="company-timeline-item">
                        <span class="company-timeline-marker" aria-hidden="true"></span>
                        <div class="company-timeline-content">
                            <div class="company-timeline-header">
                                <strong>{{ ucfirst(str_replace('.', ' ', $event->action)) }}</strong>
                                <time datetime="{{ $event->created_at }}">{{ $event->created_at }} UTC</time>
                            </div>
                        </div>
                    </li>
                @endforeach
            </ol>
        @else
            <p class="muted">No plan events yet.</p>
        @endif
    </x-card>

    @can('manage', App\Domain\Entitlements\Models\Plan::class)
        @if($statusVal !== 'archived')
            <x-drawer id="version-plan" title="New price version" description="Saved versions stay unchanged. Review the new draft before publishing it." :initial-open="$errors->any() && old('form') === 'version-plan'" icon-close wide>
                <form id="version-plan-form" method="post" action="{{ route('platform.plans.versions.store', ['publicId' => $plan->public_id]) }}" class="stack" data-submit-once>
                    <x-plan-mutation-fields :plan="$plan" form="version-plan" />
                    <x-plan-price-fields id-prefix="version-" :version="$plan->latestVersion" :monthly="str_replace(',', '', $plan->latestVersion->monthlyPrice())" :annual="str_replace(',', '', $plan->latestVersion->annualPrice())" />
                    <x-admin-password-confirm id="version-plan-admin-password" compact />
                </form>
                <x-slot:footer>
                    <x-button type="button" data-dialog-close>Cancel</x-button>
                    <x-button :primary="true" form="version-plan-form"><x-icon name="check" />Save draft version</x-button>
                </x-slot:footer>
            </x-drawer>

            <x-drawer id="edit-plan" title="Edit plan" description="Update plan name, description, pricing, and workspace limits." :initial-open="$errors->any() && old('form') === 'edit-plan'" icon-close wide>
                <form id="edit-plan-form" method="post" action="{{ route('platform.plans.update', ['publicId' => $plan->public_id]) }}" class="stack" data-submit-once>
                    @method('patch')
                    <x-plan-mutation-fields :plan="$plan" form="edit-plan" />
                    <div class="form-grid">
                        <x-input name="name" label="Plan name *" :value="$plan->name" maxlength="100" required />
                        <x-input name="description" label="Description (optional)" :value="$plan->description ?? ''" maxlength="1000" />
                    </div>
                    <x-plan-price-fields id-prefix="edit-" :version="$plan->latestVersion" :monthly="str_replace(',', '', $plan->latestVersion->monthlyPrice())" :annual="str_replace(',', '', $plan->latestVersion->annualPrice())" />
                    <div class="smtp-setting-row">
                        <input type="hidden" name="publish_now" value="0">
                        <div>
                            <label for="edit-plan-publish-now"><strong>Publish changes immediately</strong></label>
                            <p class="muted">When checked, this new version goes live right away (requires at least 1 team seat).</p>
                        </div>
                        <span class="smtp-switch">
                            <input id="edit-plan-publish-now" type="checkbox" role="switch" name="publish_now" value="1" @checked(old('publish_now', $statusVal === 'published'))>
                            <span aria-hidden="true"></span>
                        </span>
                    </div>
                    <x-admin-password-confirm id="edit-plan-admin-password" compact />
                </form>
                <x-slot:footer>
                    <x-button type="button" data-dialog-close>Cancel</x-button>
                    <x-button :primary="true" form="edit-plan-form"><x-icon name="check" />Save plan changes</x-button>
                </x-slot:footer>
            </x-drawer>

            <x-drawer id="publish-plan" title="Publish latest draft" description="Make the latest draft version live for new subscriptions and public storefront." :initial-open="$errors->any() && old('form') === 'publish-plan'" icon-close>
                <form id="publish-plan-form" method="post" action="{{ route('platform.plans.publish', ['publicId' => $plan->public_id]) }}" class="stack" data-submit-once>
                    <x-plan-mutation-fields :plan="$plan" form="publish-plan" />
                    <input type="hidden" name="version" value="{{ $plan->latestVersion->public_id }}">
                    <div class="ps-status-banner">
                        <x-icon name="shield" />
                        <span>Publish <strong>Version {{ $plan->latestVersion->version }}</strong> at <strong>₹{{ $plan->latestVersion->monthlyPrice() }}/mo</strong> and <strong>₹{{ $plan->latestVersion->annualPrice() }}/yr</strong>? Existing subscriptions keep their original version.</span>
                    </div>
                    <x-admin-password-confirm id="publish-plan-admin-password" compact />
                </form>
                <x-slot:footer>
                    <x-button type="button" data-dialog-close>Cancel</x-button>
                    <x-button :primary="true" form="publish-plan-form"><x-icon name="check" />Publish pricing</x-button>
                </x-slot:footer>
            </x-drawer>

            <x-drawer id="archive-plan" title="Archive plan" description="Archive this plan from new sign-ups while retaining all price versions and history." :initial-open="$errors->any() && old('form') === 'archive-plan'" icon-close>
                <form id="archive-plan-form" method="post" action="{{ route('platform.plans.archive', ['publicId' => $plan->public_id]) }}" class="stack" data-submit-once>
                    <x-plan-mutation-fields :plan="$plan" form="archive-plan" />
                    <div class="ps-status-banner">
                        <x-icon name="ban" />
                        <span>Archive <strong>{{ $plan->name }}</strong>? Existing subscribed companies keep their locked version, and archived plans stop appearing for new sign-ups. You can open it again later.</span>
                    </div>
                    @if($onlyFreePlan)<p class="notice">This is the only free plan on sale. Without it new companies start with a trial of the cheapest plan.</p>@endif
                    <x-admin-password-confirm id="archive-plan-admin-password" compact />
                </form>
                <x-slot:footer>
                    <x-button type="button" data-dialog-close>Cancel</x-button>
                    <x-button :primary="true" form="archive-plan-form"><x-icon name="ban" />Archive plan</x-button>
                </x-slot:footer>
            </x-drawer>
            @if($waitingCustomers > 0)
                <x-drawer id="move-plan-customers" title="Move customers to the new version" :description="number_format($waitingCustomers).' '.($waitingCustomers === 1 ? 'company is' : 'companies are').' still on an older price or limit of this plan.'" :initial-open="$errors->any() && old('form') === 'move-plan-customers'" icon-close>
                    <form id="move-plan-customers-form" method="post" action="{{ route('platform.plans.customers.move', ['publicId' => $plan->public_id]) }}" class="stack" data-submit-once>
                        <x-plan-mutation-fields :plan="$plan" form="move-plan-customers" />
                        <p>They get the limits of version {{ $plan->publishedVersion->version }} at once. The price ({{ \App\Support\Money::format((int) $plan->publishedVersion->monthly_amount_minor, (string) $plan->publishedVersion->currency) }}/mo · {{ \App\Support\Money::format((int) $plan->publishedVersion->annual_amount_minor, (string) $plan->publishedVersion->currency) }}/yr) starts with their next payment, and the owner gets an email about it.</p>
                        <p class="muted">A company with a payment on its way stays until that is finished.</p>
                        <label class="check-row"><input type="checkbox" name="accept_over_limit" value="1"> <span>Also move companies that use more than the new limits. Nothing is deleted; they just cannot add more.</span></label>
                        <x-admin-password-confirm id="move-plan-customers-password" compact />
                    </form>
                    <x-slot:footer>
                        <x-button type="button" data-dialog-close>Cancel</x-button>
                        <x-button :primary="true" form="move-plan-customers-form"><x-icon name="check" />Move customers</x-button>
                    </x-slot:footer>
                </x-drawer>
            @endif

            @if($statusVal === 'published')
                <x-drawer id="plan-visibility" :title="$hidden ? 'Show this plan for sale' : 'Hide this plan from sale'" :description="$hidden ? 'It appears on the website, at sign-up and on Plan & Billing again.' : 'It leaves the website, sign-up and Plan & Billing. Companies already on it keep it.'" :initial-open="$errors->any() && old('form') === 'plan-visibility'" icon-close>
                    <form id="plan-visibility-form" method="post" action="{{ route('platform.plans.visibility', ['publicId' => $plan->public_id]) }}" class="stack" data-submit-once>
                        <x-plan-mutation-fields :plan="$plan" form="plan-visibility" />
                        <input type="hidden" name="hidden" value="{{ $hidden ? 0 : 1 }}">
                        <p>{{ $hidden ? 'Every company can choose this plan again.' : 'You can still give a hidden plan to a company in Subscriptions.' }}</p>
                        @if($onlyFreePlan && ! $hidden)<p class="notice">This is the only free plan on sale. Without it new companies start with a trial of the cheapest plan.</p>@endif
                        <x-admin-password-confirm id="plan-visibility-password" compact />
                    </form>
                    <x-slot:footer>
                        <x-button type="button" data-dialog-close>Cancel</x-button>
                        <x-button :primary="true" form="plan-visibility-form"><x-icon name="check" />{{ $hidden ? 'Show for sale' : 'Hide from sale' }}</x-button>
                    </x-slot:footer>
                </x-drawer>
            @endif
        @else
            <x-drawer id="reopen-plan" title="Open this plan again" description="It comes back as a draft with all its saved prices. Publish it to sell it again." :initial-open="$errors->any() && old('form') === 'reopen-plan'" icon-close>
                <form id="reopen-plan-form" method="post" action="{{ route('platform.plans.reopen', ['publicId' => $plan->public_id]) }}" class="stack" data-submit-once>
                    <x-plan-mutation-fields :plan="$plan" form="reopen-plan" />
                    <p>Companies on <strong>{{ $plan->name }}</strong> notice nothing. Nobody can buy it until you publish it.</p>
                    <x-admin-password-confirm id="reopen-plan-password" compact />
                </form>
                <x-slot:footer>
                    <x-button type="button" data-dialog-close>Cancel</x-button>
                    <x-button :primary="true" form="reopen-plan-form"><x-icon name="check" />Open again</x-button>
                </x-slot:footer>
            </x-drawer>
        @endif

        <x-drawer id="delete-plan" title="Delete plan" description="Permanently delete an unused plan and all of its draft versions." :initial-open="$errors->any() && old('form') === 'delete-plan'" icon-close>
            <form id="delete-plan-form" method="post" action="{{ route('platform.plans.destroy', ['publicId' => $plan->public_id]) }}" class="stack" data-submit-once>
                @method('delete')
                <x-plan-mutation-fields :plan="$plan" form="delete-plan" />
                @if($canDelete)
                    <div class="ps-status-banner">
                        <x-icon name="trash" />
                        <span>Permanently delete <strong>{{ $plan->name }}</strong> (<code>{{ $plan->code }}</code>)? This removes all saved draft versions and cannot be undone.</span>
                    </div>
                    <x-admin-password-confirm id="delete-plan-admin-password" label="Super Admin password to delete plan" compact always />
                @else
                    <div class="ps-status-banner">
                        <x-icon name="shield" />
                        <span><strong>{{ $plan->name }}</strong> is linked to active subscriptions or billing records and cannot be deleted. Use <strong>Archive plan</strong> instead to hide it from new sign-ups while preserving billing history.</span>
                    </div>
                @endif
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                @if($canDelete)
                    <x-button form="delete-plan-form" class="plan-delete-confirm-btn"><x-icon name="trash" />Delete plan</x-button>
                @endif
            </x-slot:footer>
        </x-drawer>
    @endcan
@endcomponent
