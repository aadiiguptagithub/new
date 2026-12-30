@php
    $activeRole = $activeMembership?->custom_role_name ?: \App\Domain\Tenancy\WorkspaceRoles::label($activeMembership?->role ?? 'Member');
    $activeStudio = $memberships->firstWhere('tenant_id', $activeTenantId) ?? $memberships->first();
@endphp
@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => 'Studio Access',
    'description' => 'Review your active studio role and subscription plan.',
])
    @slot('pageActions')
        @can('purchaseSubscription', \App\Domain\Tenancy\Models\Membership::class)
            <a class="button" href="{{ route('workspace.account.billing') }}"><x-icon name="card" />Plan &amp; Billing</a>
        @endcan
    @endslot

    <x-kpi-cards :items="[
        [
            'label' => 'Studio name',
            'value' => $activeStudio?->name ?? $account->name,
            'note' => !empty($activeStudio?->plan_name) ? $activeStudio->plan_name.' plan · Active' : 'Active studio workspace',
            'icon' => 'building',
        ],
        [
            'label' => 'Your studio role',
            'value' => $activeRole,
            'note' => ($activeMembership?->role === 'owner') ? 'Full studio, team & billing access' : 'Role-based workspace permissions',
            'icon' => 'user',
        ],
        [
            'label' => 'Signed in as',
            'value' => $account->name,
            'note' => $account->email,
            'icon' => 'shield',
        ],
        [
            'label' => 'Your studios',
            'value' => $memberships->count(),
            'note' => 'Linked to this sign-in',
            'icon' => 'group',
        ],
    ]" />

    <x-card title="Company memberships" description="Workspaces linked to {{ $account->email }}." class="client-directory">
        <x-slot:actions>
            <div class="row">
                @can('company.manage')
                    <a class="button" href="{{ route('workspace.profile.show') }}"><x-icon name="building" />Company profile</a>
                @endcan
                <x-button type="button" data-dialog-open="membership-filters">
                    <x-icon name="filter" />Filters @if(!empty($filters['role']))<span class="filter-count">1</span>@endif
                </x-button>
            </div>
        </x-slot:actions>

        @if(!empty($filters['role']))
            <div class="taxonomy-active-pill">
                <span>Filtered by role: <strong>{{ ucfirst($filters['role']) }}</strong></span>
                <a href="{{ route('workspace.memberships.index') }}">Clear filter</a>
            </div>
        @endif

        <div class="table-scroll" role="region" aria-label="Studio memberships" tabindex="0">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Studio / workspace</th>
                        <th scope="col">Your role</th>
                        <th scope="col">Subscription plan</th>
                        <th scope="col">Status</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($memberships as $membership)
                        @php($isCurrent = (int) $membership->tenant_id === (int) ($activeTenantId ?? 0))
                        <tr>
                            <th scope="row">
                                <div class="ab-workspace-cell">
                                    <span class="avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($membership->name, 0, 1)) }}</span>
                                    <div>
                                        <div class="ab-workspace-name-row">
                                            <strong>{{ $membership->name }}</strong>
                                            @if($isCurrent)
                                                <x-badge tone="success">Current workspace</x-badge>
                                            @endif
                                        </div>
                                        <small class="muted">{{ !empty($membership->tenant_city) ? $membership->tenant_city.' · ' : '' }}Interior Studio Workspace</small>
                                    </div>
                                </div>
                            </th>
                            <td>
                                <x-badge tone="neutral">{{ $membership->custom_role_name ?: \App\Domain\Tenancy\WorkspaceRoles::label($membership->role) }}</x-badge>
                            </td>
                            <td>
                                @if(!empty($membership->plan_name))
                                    <strong>{{ $membership->plan_name }}</strong>
                                    @if(!empty($membership->subscription_status))
                                        <small class="muted">{{ ucfirst($membership->subscription_status) }}</small>
                                    @endif
                                @else
                                    <span class="muted">Standard</span>
                                @endif
                            </td>
                            <td><x-badge tone="success">Active</x-badge></td>
                            <td>
                                <div class="lf-actions-row">
                                    @if($isCurrent)
                                        <a class="button button-primary" href="{{ route('workspace.home') }}">Open Dashboard</a>
                                        @if($membership->role === 'owner')
                                            <a class="button" href="{{ route('workspace.account.billing') }}">Upgrade Plan</a>
                                        @endif
                                    @else
                                        <form method="post" action="{{ route('workspace.tenants.switch') }}" data-submit-once>
                                            @csrf
                                            <input type="hidden" name="tenant" value="{{ $membership->public_id }}">
                                            <x-button primary>Switch workspace</x-button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5">
                                <x-empty-state title="No matching memberships">Clear the filters to see all your studio workspaces.</x-empty-state>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-card>

    <x-filter-drawer id="membership-filters" title="Filter memberships" :action="route('workspace.memberships.index')" :filters="$filters" :groups="[
        ['name' => 'status', 'label' => 'Status', 'options' => ['' => 'All statuses', 'active' => 'Active']],
        ['name' => 'role', 'label' => 'Role', 'parent' => 'status', 'options' => ['' => 'All roles', 'owner' => 'Owner', 'manager' => 'Manager', 'estimator' => 'Estimator', 'sales' => 'Sales', 'viewer' => 'Viewer'], 'depends' => ['owner' => ['', 'active'], 'manager' => ['', 'active'], 'estimator' => ['', 'active'], 'sales' => ['', 'active'], 'viewer' => ['', 'active']]],
    ]" />
@endcomponent
