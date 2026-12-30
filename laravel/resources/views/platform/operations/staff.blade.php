@php
    $pendingInvitations = $pendingInvitations ?? collect();
    $staffKpis = $staffKpis ?? ['total' => $staff->total(), 'active' => $staff->total(), 'pending_invites' => 0];
    $staffKpiItems = [
        ['label' => 'Platform members', 'value' => number_format((int) $staffKpis['total']), 'note' => 'All SaaS Admin accounts', 'icon' => 'users'],
        ['label' => 'Active access', 'value' => number_format((int) $staffKpis['active']), 'note' => 'Enabled platform staff', 'icon' => 'shield'],
        ['label' => 'Pending invitations', 'value' => number_format((int) $staffKpis['pending_invites']), 'note' => 'Unaccepted 24-hour invites', 'icon' => 'mail'],
        ['label' => 'Access off', 'value' => number_format(max(0, (int) $staffKpis['total'] - (int) $staffKpis['active'])), 'note' => 'Cannot sign in any more', 'icon' => 'ban'],
    ];
@endphp
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Team & roles', 'description' => 'Invite platform staff and control their access.'])
    @slot('pageActions')
        <x-button :primary="true" type="button" data-dialog-open="staff-invite"><x-icon name="add" />Invite staff</x-button>
    @endslot
    <x-kpi-cards aria-label="Platform team summary" :items="$staffKpiItems" />
    <section class="card">
        <header class="table-toolbar"><div><h2>Platform team</h2><p class="muted">Accounts with access to the SaaS Admin panel.</p></div></header>
        <div class="table-scroll" role="region" aria-label="Platform team" tabindex="0">
            <table class="directory-table">
                <thead><tr><th scope="col">Member</th><th scope="col">Email</th><th scope="col">Role</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
                <tbody>
                    @forelse($staff as $person)
                        <tr><th scope="row"><div class="company-directory-identity"><span class="avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($person->name, 0, 2)) }}</span>{{ $person->name }}</div></th><td>{{ $person->email }}</td><td>{{ ucfirst($person->role) }}</td><td><x-badge :tone="$person->status === 'active' ? 'success' : 'neutral'">{{ ucfirst($person->status) }}</x-badge></td><td>
                            @if($person->role !== 'owner')
                                <x-button type="button" data-dialog-open="staff-{{ $person->public_id }}" aria-label="Edit {{ $person->name }}">Edit</x-button>
                            @endif
                        </td></tr>
                    @empty
                        <tr><td colspan="5"><x-empty-state title="No platform team members">Invite support, finance, or operations staff to collaborate.</x-empty-state></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <footer class="table-footer">{{ $staff->links('components.directory-pagination') }}</footer>
    </section>
    <section class="card">
        <header class="table-toolbar"><div><h2>Pending invitations</h2><p class="muted">Unaccepted platform staff invitations. Resend a fresh 24-hour link or revoke access.</p></div></header>
        <div class="table-scroll" role="region" aria-label="Pending staff invitations" tabindex="0">
            <table class="directory-table">
                <thead><tr><th scope="col">Invitee</th><th scope="col">Email</th><th scope="col">Role</th><th scope="col">Expires</th><th scope="col">Actions</th></tr></thead>
                <tbody>
                    @forelse($pendingInvitations as $inv)
                        @php($expired = \Illuminate\Support\Carbon::parse($inv->expires_at)->isPast())
                        <tr>
                            <th scope="row">{{ $inv->name }}</th>
                            <td>{{ $inv->email }}</td>
                            <td>{{ ucfirst($inv->role) }}</td>
                            <td>
                                <x-badge :tone="$expired ? 'warning' : 'success'">{{ $expired ? 'Expired' : 'Active' }}</x-badge>
                                <span class="muted">· {{ \App\Support\DisplayTime::format($inv->expires_at, 'd M Y, g:i a', true) }}</span>
                            </td>
                            <td>
                                <div class="row">
                                    <form method="post" action="{{ route('platform.staff.invitations.resend', $inv->public_id) }}" data-submit-once>
                                        <x-plan-mutation-fields form="staff-invite-resend" />
                                        @if(app(\App\Domain\Platform\Actions\PlatformSettings::class)->requiresPlatformPassword() && (int) session('password_confirmed_at') < now()->subMinutes(5)->timestamp)
                                            <input type="password" name="admin_password" autocomplete="current-password" placeholder="Admin password" required aria-label="Admin password">
                                        @endif
                                        <x-button>Resend</x-button>
                                    </form>
                                    <form method="post" action="{{ route('platform.staff.invitations.revoke', $inv->public_id) }}" data-submit-once>
                                        <x-plan-mutation-fields form="staff-invite-revoke" />
                                        @if(app(\App\Domain\Platform\Actions\PlatformSettings::class)->requiresPlatformPassword() && (int) session('password_confirmed_at') < now()->subMinutes(5)->timestamp)
                                            <input type="password" name="admin_password" autocomplete="current-password" placeholder="Admin password" required aria-label="Admin password">
                                        @endif
                                        <x-button>Revoke</x-button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5"><x-empty-state title="No pending invitations">All sent platform invitations have been accepted or revoked.</x-empty-state></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
    <section class="card">
        <header class="table-toolbar"><div><h2>Role permissions</h2><p class="muted">Platform access boundaries.</p></div></header>
        <div class="table-scroll" role="region" aria-label="Role permissions" tabindex="0">
            <table class="directory-table">
                <thead><tr><th scope="col">Role</th><th scope="col">Scope</th></tr></thead>
                <tbody>
                    <tr><th scope="row">Owner</th><td>Platform settings, company operations, finance and the platform team</td></tr>
                    <tr><th scope="row">Finance</th><td>SaaS invoices, payments and finance reports</td></tr>
                    <tr><th scope="row">Support</th><td>Platform support access</td></tr>
                    <tr><th scope="row">Operations</th><td>Company onboarding, plans, subscriptions and renewal work</td></tr>
                </tbody>
            </table>
        </div>
    </section>
    @foreach($staff as $person)
        @if($person->role !== 'owner')
            @php($formId = 'staff-update-'.$person->public_id)
            <x-drawer :id="'staff-'.$person->public_id" :title="'Edit '.$person->name" :initial-open="$errors->any() && old('form') === $formId" icon-close>
                <form id="{{ $formId }}" class="stack" method="post" action="{{ route('platform.staff.update', $person->public_id) }}" data-submit-once>
                    @method('PATCH') <x-plan-mutation-fields :form="$formId" />
                    <input type="hidden" name="version" value="{{ $person->security_version }}">
                    <label class="field">Role<select name="role">@foreach(['support','finance','operations'] as $role)<option @selected(($errors->any() && old('form') === $formId ? old('role') : $person->role) === $role) value="{{ $role }}">{{ ucfirst($role) }}</option>@endforeach</select></label>
                    <label class="field">Status<select name="status">@foreach(['active','suspended'] as $status)<option @selected(($errors->any() && old('form') === $formId ? old('status') : $person->status) === $status) value="{{ $status }}">{{ ucfirst($status) }}</option>@endforeach</select></label>
                    <x-admin-password-confirm :id="'staff-pass-'.$person->public_id" compact always />
                </form>
                <x-slot:footer><x-button type="button" data-dialog-close>Cancel</x-button><x-button primary :form="$formId">Save access</x-button></x-slot:footer>
            </x-drawer>
        @endif
    @endforeach
    <x-drawer id="staff-invite" title="Invite platform staff" :initial-open="$errors->any() && old('form') === 'staff-invite'" icon-close>
        <form id="platform-staff-invite" method="post" class="stack" action="{{ route('platform.staff.invite') }}" data-submit-once>
            <x-plan-mutation-fields form="staff-invite" />
            <x-input name="name" label="Name" required maxlength="100" /><x-input name="email" label="Email" type="email" required />
            <label class="field">Platform role<select name="role" required><option value="support">Support</option><option value="finance">Finance</option><option value="operations">Operations</option></select></label>
            <x-admin-password-confirm id="staff-invite-admin-password" compact always />
        </form>
        <x-slot:footer><x-button type="button" data-dialog-close>Cancel</x-button><x-button primary form="platform-staff-invite">Queue invitation</x-button></x-slot:footer>
    </x-drawer>
@endcomponent
