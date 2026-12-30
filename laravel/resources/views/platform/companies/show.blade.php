@php
    $friendlyCompanyId = \App\Support\FriendlyUrl::ref($company['url_reference'] ?? null, $company['public_id'], $company['name']);
    $companyCode = \App\Support\ReadableId::company($company['public_id']);
    $companyInitials = mb_strtoupper(collect(preg_split('/\s+/u', (string) $company['name'], 3))->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode(''));
    $isSuspended = $company['status'] !== 'active';
@endphp
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => $company['name'], 'description' => implode(' · ', array_filter([$company['contact_name'], $company['contact_email'], $company['city']])), 'heroScreen' => 'tenant-detail'])
    @slot('pageBeforeHeading')
        <div class="company-back">
            <a class="button" href="{{ route('platform.companies.index') }}"><x-icon name="back" />All companies</a>
        </div>
    @endslot
    @slot('pageIdentity')
        <div class="company-identity">
            <span class="avatar" aria-hidden="true">{{ $companyInitials ?: 'CO' }}</span>
            <div class="row company-identity-meta">
                <x-badge :class="'company-status company-status-'.$company['status']" :tone="$company['status'] === 'active' ? 'success' : 'neutral'">{{ ucfirst($company['status']) }}</x-badge>
                <code class="plan-code-pill" title="{{ $company['public_id'] }}">Company ID {{ $companyCode }}</code>
            </div>
        </div>
    @endslot
    @slot('pageActions')
        @can('manage', App\Domain\Tenancy\Models\Tenant::class)
            <x-button type="button" data-dialog-open="edit-company"><x-icon name="edit" />Edit company</x-button>
            {{-- Suspending is for the SaaS owner only; other company managers can reactivate. --}}
            @if($isSuspended || Gate::allows('manageAccess', App\Domain\Tenancy\Models\Tenant::class))
                <x-button type="button" data-dialog-open="company-status-drawer">
                    <x-icon :name="$isSuspended ? 'shield' : 'ban'" />{{ $isSuspended ? 'Reactivate company' : 'Suspend company' }}
                </x-button>
            @endif
        @endcan
        @can('manageAccess', App\Domain\Tenancy\Models\Tenant::class)
            <x-button type="button" class="button-danger" data-dialog-open="delete-company-drawer">
                <x-icon name="trash" />Delete
            </x-button>
        @endcan
    @endslot

    <div class="company-detail-stack">
    @error('member')
        <div class="notice notice-error" role="alert">{{ $message }}</div>
    @enderror
    @if($errors->has('admin_password') && in_array(old('form'), ['membership-edit', 'company-delete'], true))
        <div class="notice notice-error" role="alert">{{ $errors->first('admin_password') }}</div>
    @endif

    <nav class="company-tabs" aria-label="Company sections" data-company-tabs>
        @foreach(['overview' => ['Overview', 'grid'], 'documents' => ['Documents', 'file'], 'access' => ['Login & access', 'shield'], 'subscription' => ['Subscription', 'subscription'], 'billing' => ['Billing', 'receipt'], 'support' => ['Support & activity', 'headset']] as $section => [$label, $icon])
            @if($section !== 'documents' || $canAccessFiles)
                <a href="{{ route('platform.companies.show', [$friendlyCompanyId, 'tab' => $section]) }}" data-no-soft-nav data-company-tab="{{ $section }}" @if($tab === $section) aria-current="page" @endif><x-icon :name="$icon" />{{ $label }}</a>
            @endif
        @endforeach
    </nav>

    <div class="company-detail-stack" data-company-tab-panel>

    @if($tab === 'overview')
        @php
            $companyKpis = [
                ['label' => 'Subscription plan', 'value' => $subscription?->name ?? 'Unassigned', 'note' => $subscription ? \App\Domain\Entitlements\BillingCycle::label((string) $subscription->cycle).' · v'.$subscription->version : 'No active subscription', 'icon' => 'subscription'],
                ['label' => 'Renewal / expiry', 'value' => $subscription ? \App\Support\DisplayTime::format($subscription->ends_at, 'd M Y') : '—', 'note' => $subscription ? ucfirst($subscription->effective_status) : 'Not scheduled', 'icon' => 'calendar'],
            ];
            $limits = ['seats' => (int) ($subscription->seat_limit ?? 0), 'projects' => (int) ($subscription->project_limit ?? 0)];
            $companyKpis[] = ['label' => 'Team seats', 'value' => (int) ($usage['seats'] ?? 0).' / '.$limits['seats'], 'note' => 'Used of the plan’s seats', 'icon' => 'users'];
            if (! $canAccessFiles) {
                $companyKpis[] = ['label' => 'Projects', 'value' => (int) ($usage['projects'] ?? 0).' / '.$limits['projects'], 'note' => 'Used of the plan’s projects', 'icon' => 'folder'];
            } else {
                $companyKpis[] = [
                    'label' => 'Documents verified',
                    'value' => $onboarding->filter(fn ($state) => $state === 'clean')->count().' / '.count($documentTypes),
                    'note' => 'Onboarding checklist',
                    'icon' => 'file',
                ];
            }
        @endphp
        <x-kpi-cards aria-label="Company summary" :items="$companyKpis" />

        <div class="ps-two-col">
            <x-card title="Company profile" description="Registered studio business and primary contact details.">
                <dl class="company-profile-grid">
                    @foreach([
                        'Company code' => $companyCode,
                        'Owner' => $company['contact_name'],
                        'Email' => $company['contact_email'],
                        'Phone' => $company['phone'],
                        'Business type' => $company['business_type'] ? ucfirst(str_replace('-', ' ', $company['business_type'])) : null,
                        'City' => $company['city'],
                        'Address' => $company['business_address'],
                        'GSTIN' => $company['gstin'],
                        'Registration reference' => $company['registration_reference'],
                        'Created' => \App\Support\DisplayTime::format($company['created_at'], 'd M Y'),
                    ] as $label => $value)
                        <div><dt class="muted">{{ $label }}</dt><dd @class(['muted' => empty($value)])>{{ $value ?: '—' }}</dd></div>
                    @endforeach
                </dl>
            </x-card>

            <div class="stack">
                <x-card title="Workspace & limits" description="Live plan allocation and seat consumption.">
                    <div class="ps-preview-list">
                        <div class="ps-preview-row"><span>Workspace slug</span><strong><code class="plan-code-pill">{{ $company['slug'] }}</code></strong></div>
                        <div class="ps-preview-row"><span>Account status</span><x-badge :class="'company-status company-status-'.$company['status']" :tone="$company['status'] === 'active' ? 'success' : 'neutral'">{{ ucfirst($company['status']) }}</x-badge></div>
                    </div>

                    @if($subscription)
                        @foreach(['seats' => ['Team seats', $subscription->seat_limit], 'projects' => ['Projects', $subscription->project_limit], 'storage' => ['Storage', $subscription->storage_limit_bytes]] as $resource => [$label, $limit])
                            @php
                                $used = (int) ($usage[$resource] ?? 0);
                            @endphp
                            <div class="company-limit">
                                <div class="row">
                                    <strong>{{ $label }}</strong>
                                    <span>{{ $resource === 'storage' ? App\Domain\Entitlements\StorageAllowance::label($used).' / '.App\Domain\Entitlements\StorageAllowance::label((int) $limit) : $used.' / '.$limit }}</span>
                                </div>
                                <progress max="{{ max(1, (int) $limit) }}" value="{{ min($used, (int) $limit) }}" aria-label="{{ $label }} usage"></progress>
                            </div>
                        @endforeach
                    @else
                        <p class="muted">Assign a published plan in Subscriptions to configure seat, project, and storage limits.</p>
                    @endif

                    @if(! empty($company['onboarding_notes']))
                        <div class="ps-status-banner">
                            <x-icon name="file" />
                            <span>{{ $company['onboarding_notes'] }}</span>
                        </div>
                    @endif

                    @if($canInviteOwner)
                        <div class="row">
                            <x-button type="button" data-dialog-open="company-invite-drawer"><x-icon name="mail" />Queue owner invitation</x-button>
                        </div>
                    @endif
                </x-card>

                @if($canAccessFiles)
                    <x-card title="Onboarding checklist" description="Document verification and owner setup status.">
                        <x-slot:actions>
                            <a class="button" href="{{ route('platform.companies.show', [$friendlyCompanyId, 'tab' => 'documents']) }}">Manage documents</a>
                        </x-slot:actions>
                        <div class="ps-preview-list">
                            @foreach($documentTypes as $type => $label)
                                <div class="ps-preview-row">
                                    <span>{{ $label }}</span>
                                    <x-badge :tone="($onboarding[$type] ?? null) === 'clean' ? 'success' : 'neutral'">{{ match ($onboarding[$type] ?? null) {'clean' => 'Verified', 'quarantine' => 'Awaiting scan', 'rejected' => 'Rejected', default => 'Not provided'} }}</x-badge>
                                </div>
                            @endforeach
                            <div class="ps-preview-row">
                                <span>Owner access</span>
                                <x-badge :tone="$ownerActive ? 'success' : 'neutral'">{{ $ownerActive ? 'Owner active' : ($ownerInvited ? 'Invitation pending' : 'Invitation needed') }}</x-badge>
                            </div>
                        </div>
                    </x-card>
                @endif
            </div>
        </div>
    @endif

    @if($tab === 'overview' || $tab === 'access')
        @if($tab === 'access' && $canAccessFiles)
            <x-card title="Login & access credentials" description="Member login IDs and the workspace PIN.">
                <div class="ps-status-banner">
                    <x-icon name="shield" />
                    <span>Passwords are one-way hashed and never displayed. Viewing member login IDs and the workspace PIN requires confirming your SaaS Admin password.</span>
                </div>
                @if(! $revealedAccess)
                    <form class="stack" method="post" action="{{ route('platform.companies.reveal-access', $company['public_id']) }}" data-submit-once>
                        @csrf
                        <x-admin-password-confirm id="reveal-access-admin-password" compact always />
                        <div class="row">
                            <x-button primary><x-icon name="eye" />Reveal login ID &amp; PIN (Admin password)</x-button>
                        </div>
                    </form>
                @endif
            </x-card>

            <x-card title="Workspace PIN" description="Each person enters this 4-digit PIN once on every new device. Only the SaaS Admin can change it. It is emailed to the owner when the company is created and to every co-worker the company adds.">
                <div class="token-panel">
                    <form class="token-panel-main" method="post" action="{{ route('platform.companies.pin.email', $company['public_id']) }}" data-submit-once>
                        @csrf
                        <span class="token-panel-label">Current PIN</span>
                        <div class="token-panel-value">
                            @if($workspacePin !== null)
                                <code class="token-code">{{ $workspacePin }}</code>
                                <x-button type="button" :data-copy-text="$workspacePin"><x-icon name="copy" />Copy</x-button>
                            @else
                                <code class="token-code">••••</code>
                                <span class="muted">Use the reveal button above to see it.</span>
                            @endif
                        </div>
                        @if($isSuspended)
                            <p class="muted token-note">Reactivate the company to email or change its PIN.</p>
                        @else
                            <x-admin-password-confirm id="email-pin-admin-password" label="Your Super Admin password" compact />
                            <x-button type="submit"><x-icon name="mail" />Email PIN to owner</x-button>
                        @endif
                    </form>
                    @if(! $isSuspended)
                        <form class="token-panel-rotate" method="post" action="{{ route('platform.companies.pin.rotate', $company['public_id']) }}" data-submit-once data-confirm="Change this company's workspace PIN? The old PIN stops working and the new one is emailed to the owner and every co-worker.">
                            @csrf
                            <span class="token-panel-label">Change PIN</span>
                            <label class="token-panel-check">
                                <input type="checkbox" name="sign_out_members" value="1">
                                <span>Also make every co-worker enter the new PIN <small class="muted">Use this if the old PIN leaked.</small></span>
                            </label>
                            <x-admin-password-confirm id="change-pin-admin-password" label="Your Super Admin password" compact />
                            <x-button type="submit"><x-icon name="refresh" />New PIN</x-button>
                        </form>
                    @endif
                </div>
            </x-card>
        @endif

        <section class="card">
            <header class="table-toolbar">
                <div>
                    <h2>Company memberships</h2>
                    <p class="muted">Active studio users, workspace roles, and access state.</p>
                </div>
            </header>
            <div class="table-scroll" role="region" aria-label="Company memberships" tabindex="0">
                <table class="directory-table">
                    <thead>
                        <tr>
                            <th>Name</th>
                            @if($revealedAccess)<th>Login ID (Email)</th>@endif
                            <th>Role</th>
                            <th>Status</th>
                            <th>Access</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($members as $member)
                            <tr>
                                <td><strong>{{ $member->name }}</strong></td>
                                @if($revealedAccess)
                                    <td><code>{{ $member->email }}</code></td>
                                @endif
                                <td>{{ \App\Domain\Tenancy\WorkspaceRoles::BUILTIN_ROLES[$member->role]['name'] ?? ucfirst(str_replace('_', ' ', (string) $member->role)) }}</td>
                                <td><x-badge :tone="$member->status === 'active' ? 'success' : 'neutral'">{{ ucfirst($member->status) }}</x-badge></td>
                                <td>
                                    @can('manageAccess', App\Domain\Tenancy\Models\Tenant::class)
                                        @if($company['status'] === 'active' && $member->role !== 'owner' && $member->status !== 'revoked')
                                            <x-button
                                                type="button"
                                                data-dialog-open="member-access-drawer"
                                                data-member-action="{{ route('platform.companies.member', [$company['public_id'], $member->public_id]) }}"
                                                data-member-name="{{ $member->name }}"
                                                data-member-role="{{ $member->role }}"
                                                data-member-status="{{ $member->status }}"
                                            ><x-icon name="edit" />Manage access</x-button>
                                        @else
                                            <span class="muted">—</span>
                                        @endif
                                    @endcan
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="{{ $revealedAccess ? 5 : 4 }}"><x-empty-state title="No members yet">Membership appears after the invited owner accepts.</x-empty-state></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <footer class="table-footer">{{ $members->appends(['tab' => $tab, 'events' => $events->currentPage(), 'reveal' => $revealedAccess ? 1 : null])->links('components.directory-pagination') }}</footer>
        </section>

        <x-card title="Company history" description="Immutable audit trail of company updates, access changes, and billing actions.">
            @if($events->isNotEmpty())
                <ol class="company-timeline">
                    @foreach($events as $event)
                        @php
                            $eventLabel = \App\Support\AuditLabel::for($event->action);
                        @endphp
                        <li class="company-timeline-item">
                            <span class="company-timeline-marker" aria-hidden="true"></span>
                            <div class="company-timeline-content">
                                <div class="company-timeline-header">
                                    <strong>{{ $eventLabel }}</strong>
                                    <time datetime="{{ $event->created_at }}">{{ \App\Support\DisplayTime::format($event->created_at, 'd M Y, g:i a', true) }}</time>
                                </div>
                                @if($event->subject)
                                    <div class="company-timeline-meta"><span>Reference {{ $event->subject }}</span></div>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ol>
                @if($events->hasPages())
                    <div class="table-footer">{{ $events->appends(['tab' => $tab, 'members' => $members->currentPage(), 'reveal' => $revealedAccess ? 1 : null])->links('components.directory-pagination') }}</div>
                @endif
            @else
                <x-empty-state title="No changes recorded yet">Profile edits, access changes, and billing actions will appear in this timeline.</x-empty-state>
            @endif
        </x-card>
    @elseif($tab === 'documents')
        @include('platform.companies.documents')
    @elseif($tab === 'subscription')
        <x-card title="Assigned subscription" description="Current plan entitlements and billing cycle locked to this company.">
            @if($subscription)
                <div class="ps-preview-list">
                    <div class="ps-preview-row"><span>Plan &amp; version</span><strong>{{ $subscription->name }} · v{{ $subscription->version }}</strong></div>
                    <div class="ps-preview-row"><span>Billing cycle</span><strong>{{ \App\Domain\Entitlements\BillingCycle::label((string) $subscription->cycle) }}</strong></div>
                    <div class="ps-preview-row"><span>Effective status</span><x-badge :tone="in_array($subscription->effective_status, ['trial', 'active', 'grace'], true) ? 'success' : 'neutral'">{{ ucfirst($subscription->effective_status) }}</x-badge></div>
                    <div class="ps-preview-row"><span>Period ends</span><strong>{{ \App\Support\DisplayTime::format($subscription->ends_at, 'd M Y, g:i a', true) }}</strong></div>
                    <div class="ps-preview-row"><span>WhatsApp numbers</span><strong>QR: {{ App\Domain\Entitlements\Models\PlanVersion::whatsAppLabel($subscription, 'qr') }}, API: {{ App\Domain\Entitlements\Models\PlanVersion::whatsAppLabel($subscription, 'official') }}</strong></div>
                    <div class="ps-preview-row"><span>Plan allowances</span><strong>{{ $subscription->seat_limit }} seats · {{ $subscription->project_limit }} projects · {{ (int) ($subscription->boq_limit ?? 0) === 0 ? '∞' : $subscription->boq_limit }} BOQs · {{ (int) ($subscription->widget_limit ?? 0) === 0 ? '∞' : $subscription->widget_limit }} widgets · {{ App\Domain\Entitlements\StorageAllowance::label((int) $subscription->storage_limit_bytes) }}</strong></div>
                    @if($planVersion !== null)<div class="ps-preview-row"><span>Leads</span><strong>{{ App\Domain\Entitlements\Models\PlanVersion::leadAllowanceLabel($planVersion) }}</strong></div>@endif
                </div>
            @else
                <x-empty-state title="No plan assigned">Start a company trial or activate a free plan in Subscriptions.</x-empty-state>
            @endif
            <div class="row">
                @can('viewAny', App\Domain\Entitlements\Models\Subscription::class)
                    <a class="button button-primary" href="{{ route('platform.subscriptions.index', ['company' => $friendlyCompanyId]) }}"><x-icon name="subscription" />Open subscriptions</a>
                @endcan
                @if($subscription)
                    @can('viewAny', App\Domain\Entitlements\Models\Plan::class)
                        <a class="button" href="{{ route('platform.plans.show', $subscription->plan_code ?? $subscription->plan) }}"><x-icon name="eye" />View plan</a>
                    @endcan
                    @if($planVersion !== null)
                        @can('manage', App\Domain\Entitlements\Models\Subscription::class)
                            <x-button type="button" data-dialog-open="company-own-plan"><x-icon name="edit" />Own limits or price</x-button>
                        @endcan
                    @endif
                @endif
            </div>
        </x-card>
        @if($planVersion !== null)
            @can('manage', App\Domain\Entitlements\Models\Subscription::class)
                <x-drawer id="company-own-plan" title="Own limits or price" description="Only for this company. The plan it is on stays as it is for everyone else." :initial-open="$errors->any() && old('form') === 'company-own-plan'" icon-close wide>
                    <form id="company-own-plan-form" method="post" action="{{ route('platform.companies.plan', $company['public_id']) }}" class="stack" data-submit-once>
                        <x-plan-mutation-fields :revision="$subscription->revision" form="company-own-plan" />
                        <p>Limits and features change at once. A new price starts with the next payment of this company.</p>
                        <x-plan-price-fields id-prefix="own-" :version="$planVersion" :monthly="str_replace(',', '', $planVersion->monthlyPrice())" :annual="str_replace(',', '', $planVersion->annualPrice())" />
                        <label class="check-row"><input type="checkbox" name="accept_over_limit" value="1"> <span>Save even if it uses more than this. Nothing is deleted; the company only cannot add more.</span></label>
                        <x-admin-password-confirm id="company-own-plan-password" compact />
                    </form>
                    <x-slot:footer>
                        <x-button type="button" data-dialog-close>Cancel</x-button>
                        <x-button :primary="true" form="company-own-plan-form"><x-icon name="check" />Save for this company</x-button>
                    </x-slot:footer>
                </x-drawer>
            @endcan
        @endif
        <x-card title="AI" description="Questions, form fills and voice notes this company sends to the AI.">
            <div class="ps-preview-list">
                <div class="ps-preview-row"><span>AI for this company</span><x-badge :tone="$ai['enabled'] ? 'success' : 'neutral'">{{ $ai['enabled'] ? 'On' : 'Switched off' }}</x-badge></div>
                <div class="ps-preview-row"><span>Used in {{ \Carbon\CarbonImmutable::createFromFormat('!Y-m', $ai['month'])->format('F Y') }}</span><strong>{{ number_format($ai['requests']) }} {{ $ai['requests'] === 1 ? 'request' : 'requests' }}{{ $ai['tokens'] === null ? '' : ' · '.number_format($ai['tokens']).' tokens' }}</strong></div>
                <div class="ps-preview-row"><span>Today</span><strong>{{ number_format($ai['today']) }} of {{ number_format($ai['daily_limit']) }}</strong></div>
                @if($ai['records'] > 0)<div class="ps-preview-row"><span>Own records the AI can look up</span><strong>{{ number_format($ai['records']) }}</strong></div>@endif
                @if($planVersion !== null)<div class="ps-preview-row"><span>In the plan (shared AI)</span><strong>{{ App\Domain\Ai\AiBudget::label(App\Domain\Entitlements\PlanExtras::aiPerDay($planVersion->id)) }}</strong></div>@endif
            </div>
            @can('manageAccess', App\Domain\Tenancy\Models\Tenant::class)
                <div class="row"><x-button type="button" data-dialog-open="company-ai"><x-icon name="bolt" />{{ $ai['enabled'] ? 'Switch AI off' : 'Switch AI on' }}</x-button></div>
            @endcan
        </x-card>
        @can('manageAccess', App\Domain\Tenancy\Models\Tenant::class)
            <x-drawer id="company-ai" :title="$ai['enabled'] ? 'Switch AI off for this company' : 'Switch AI on for this company'" :description="$ai['enabled'] ? 'The studio sees that AI is off. Everything else keeps working, and its own AI key stays saved.' : 'The studio can use its AI again at once.'" icon-close>
                <form id="company-ai-form" method="post" action="{{ route('platform.companies.ai', $company['public_id']) }}" class="stack" data-submit-once>
                    @csrf
                    <input type="hidden" name="enabled" value="{{ $ai['enabled'] ? 0 : 1 }}">
                    <x-admin-password-confirm id="company-ai-password" compact />
                </form>
                <x-slot:footer>
                    <x-button type="button" data-dialog-close>Cancel</x-button>
                    <x-button :primary="true" form="company-ai-form"><x-icon name="check" />{{ $ai['enabled'] ? 'Switch AI off' : 'Switch AI on' }}</x-button>
                </x-slot:footer>
            </x-drawer>
        @endcan
    @elseif($tab === 'billing')
        @can('finance.manage')
            @if(! empty($billingSummary))
                <x-kpi-cards aria-label="Company billing summary" :items="[
                    ['label' => 'Settled invoices', 'value' => number_format((int) ($billingSummary->invoices ?? 0)), 'note' => 'Active subscription receipts', 'icon' => 'receipt'],
                    ['label' => 'Gross received', 'value' => '₹'.\App\Domain\Entitlements\PlanPrice::formatIndian((int) ($billingSummary->received_minor ?? 0)), 'note' => 'Total INR collections', 'icon' => 'card'],
                    ['label' => 'Refunded', 'value' => '₹'.\App\Domain\Entitlements\PlanPrice::formatIndian((int) ($billingSummary->refunded_minor ?? 0)), 'note' => 'Approved refunds', 'icon' => 'history'],
                    ['label' => 'Net collections', 'value' => '₹'.\App\Domain\Entitlements\PlanPrice::formatIndian(max(0, (int) ($billingSummary->received_minor ?? 0) - (int) ($billingSummary->refunded_minor ?? 0))), 'note' => 'After approved refunds', 'icon' => 'chart'],
                ]" />
            @endif
            <x-card title="Company billing" description="Review SaaS invoices, settled payments, and manual offline payments for this workspace.">
                <div class="row">
                    <a class="button button-primary" href="{{ route('platform.saas-invoices.index', ['company' => $friendlyCompanyId]) }}"><x-icon name="receipt" />SaaS invoices</a>
                    <a class="button" href="{{ route('platform.saas-payments.index', ['company' => $friendlyCompanyId]) }}"><x-icon name="card" />Settled payments</a>
                    <a class="button" href="{{ route('platform.manual-payments.index', ['company' => $friendlyCompanyId]) }}"><x-icon name="add" />Record manual payment</a>
                </div>
                @if(isset($recentInvoices) && $recentInvoices->isNotEmpty())
                    <div class="table-scroll" role="region" aria-label="Recent company invoices" tabindex="0">
                        <table class="directory-table">
                            <thead>
                                <tr>
                                    <th>Invoice</th>
                                    <th>Plan</th>
                                    <th>Method</th>
                                    <th>Amount</th>
                                    <th>Status</th>
                                    <th>Issued</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($recentInvoices as $inv)
                                    <tr>
                                        <td><a href="{{ route('platform.saas-invoices.show', $inv->number) }}"><strong>{{ \App\Support\ReadableId::invoice($inv->number, $inv->issued_at, (int) $inv->id) }}</strong></a></td>
                                        <td>{{ $inv->plan_name }}</td>
                                        <td>{{ ucfirst(str_replace('_', ' ', (string) $inv->channel)) }}</td>
                                        <td>{{ $inv->currency === 'INR' ? '₹' : $inv->currency.' ' }}{{ \App\Domain\Entitlements\PlanPrice::formatIndian((int) $inv->amount_minor) }}</td>
                                        <td><x-badge :tone="$inv->cancelled_at ? 'neutral' : 'success'">{{ $inv->cancelled_at ? 'Cancelled' : 'Paid' }}</x-badge></td>
                                        <td>{{ \App\Support\DisplayTime::format($inv->issued_at, 'd M Y', true) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-card>
        @else
            <x-card title="Company billing" description="Review SaaS invoices, settled payments, and manual offline payments for this workspace.">
                <p class="muted">Billing records are available to authorized finance users.</p>
            </x-card>
        @endcan
    @else
        @include('platform.companies.support')
    @endif

    @if($tab === 'overview')
        @can('manageAccess', App\Domain\Tenancy\Models\Tenant::class)
            <x-card class="company-danger-card" title="Danger zone" description="Irreversible actions that permanently erase this company workspace and its data.">
                <div class="company-danger-row">
                    <div>
                        <strong>Delete {{ $company['name'] }}</strong>
                        <p class="muted">Permanently removes this company, its leads, site visits, BOQs, quotations, projects, memberships, subscriptions, and invoices. This cannot be undone.</p>
                    </div>
                    <x-button type="button" class="button-danger" data-dialog-open="delete-company-drawer"><x-icon name="trash" />Delete company</x-button>
                </div>
            </x-card>
        @endcan
    @endif
    </div>
    </div>

    @can('manage', App\Domain\Tenancy\Models\Tenant::class)
        <x-drawer id="edit-company" title="Edit company" description="Update company profile, primary contact, or business registration details." :initial-open="$openEditor || ($errors->any() && old('form') === 'edit-company')" icon-close wide>
            <form id="update-company" class="stack" method="post" action="{{ route('platform.companies.update', $company['public_id']) }}" data-submit-once>
                @method('PATCH')
                <x-plan-mutation-fields form="edit-company" :revision="$company['revision']" />
                <x-company-fields :company="$company" />
                <x-admin-password-confirm id="edit-company-admin-password" label="Super Admin password to save profile" compact />
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button form="update-company" :primary="true"><x-icon name="check" />Save profile</x-button>
            </x-slot:footer>
        </x-drawer>

        @if($isSuspended || Gate::allows('manageAccess', App\Domain\Tenancy\Models\Tenant::class))
        <x-drawer id="company-status-drawer" :title="$isSuspended ? 'Reactivate company' : 'Suspend company'" :description="$isSuspended ? 'Restore workspace access for all active members of this company.' : 'Immediately revoke active workspace sessions and pause studio access.'" :initial-open="$errors->any() && old('form') === 'company-status'" icon-close>
            <form id="company-status-form" class="stack" method="post" action="{{ route('platform.companies.status', $company['public_id']) }}" data-submit-once>
                <x-plan-mutation-fields form="company-status" :revision="$company['revision']" />
                <input type="hidden" name="status" value="{{ $isSuspended ? 'active' : 'suspended' }}">
                <div class="ps-status-banner">
                    <x-icon :name="$isSuspended ? 'shield' : 'ban'" />
                    <span>{{ $isSuspended ? 'Active members will be able to sign in again immediately.' : 'All active user sessions in '.$company['name'].' will be signed out immediately.' }}</span>
                </div>
                <x-admin-password-confirm id="company-status-admin-password" compact />
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button form="company-status-form" :primary="true">{{ $isSuspended ? 'Reactivate company' : 'Suspend company' }}</x-button>
            </x-slot:footer>
        </x-drawer>
        @endif
    @endcan

    @can('manageAccess', App\Domain\Tenancy\Models\Tenant::class)
        <x-drawer id="delete-company-drawer" title="Delete company permanently?" :description="'This will erase '.$company['name'].' and all workspace records permanently.'" :initial-open="$errors->any() && old('form') === 'company-delete'" icon-close>
            <form id="delete-company-form" class="stack" method="post" action="{{ route('platform.companies.destroy', $company['public_id']) }}" data-submit-once>
                @method('DELETE')
                <x-plan-mutation-fields form="company-delete" :revision="$company['revision']" />
                <div class="ps-status-banner company-danger-banner">
                    <x-icon name="trash" />
                    <span>All leads, BOQs, quotations, projects, team memberships and the plan of <strong>{{ $company['name'] }}</strong> (<code>{{ $companyCode }}</code>) will be permanently deleted. Its invoices and refunds stay in your billing records.</span>
                </div>
                <x-admin-password-confirm id="delete-company-admin-password" label="Super Admin password to confirm permanent deletion" compact always />
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button form="delete-company-form" class="button-danger"><x-icon name="trash" />Delete permanently</x-button>
            </x-slot:footer>
        </x-drawer>
    @endcan

    @if($canInviteOwner)
        <x-drawer id="company-invite-drawer" title="Queue owner invitation" description="Issue a fresh single-use invitation link to the company owner email." :initial-open="$errors->any() && old('form') === 'company-invitation'" icon-close>
            <form id="company-invite-form" class="stack" method="post" action="{{ route('platform.companies.invite', $company['public_id']) }}" data-submit-once>
                <x-plan-mutation-fields form="company-invitation" :revision="$company['revision']" />
                <div class="ps-status-banner">
                    <x-icon name="mail" />
                    <span>Invitation will be queued for <strong>{{ $company['contact_email'] }}</strong>. Any previous unused owner link will be revoked.</span>
                </div>
                <x-admin-password-confirm id="company-invite-admin-password" compact />
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button form="company-invite-form" :primary="true"><x-icon name="send" />Queue invitation</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    @can('manageAccess', App\Domain\Tenancy\Models\Tenant::class)
        <x-drawer id="member-access-drawer" title="Manage member access" description="Changing a member’s role or status revokes their active workspace sessions." icon-close>
            <form id="member-access-form" class="stack" method="post" action="" data-submit-once data-member-access-form>
                @method('PATCH')
                <x-plan-mutation-fields form="membership-edit" :revision="$company['revision']" />
                <div class="ps-preview-list">
                    <div class="ps-preview-row"><span>Member</span><strong data-member-access-name>—</strong></div>
                </div>
                <div class="form-grid">
                    <label class="field">Role
                        <select name="role" data-member-access-role>
                            @foreach(\App\Domain\Tenancy\WorkspaceRoles::memberRoles() as $role)
                                <option value="{{ $role }}">{{ \App\Domain\Tenancy\WorkspaceRoles::BUILTIN_ROLES[$role]['name'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="field">Status
                        <select name="status" data-member-access-status>
                            @foreach(['active', 'suspended', 'revoked'] as $status)
                                <option value="{{ $status }}">{{ ucfirst($status) }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
                <x-admin-password-confirm id="member-access-admin-password" compact />
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button form="member-access-form" :primary="true"><x-icon name="check" />Save access</x-button>
            </x-slot:footer>
        </x-drawer>
    @endcan
@endcomponent
