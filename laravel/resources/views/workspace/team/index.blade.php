@use('App\Domain\Identity\Permission')
@php
    $totalMembersCount = $memberStats['total'] ?? $members->total();
    $activeCount = $memberStats['active'] ?? $members->getCollection()->where('status', 'active')->count();
    $seatUsed = (int) ($seatQuota['used'] ?? $totalMembersCount);
    $seatLimit = (int) ($seatQuota['limit'] ?? 0);
    $roleSelectOptions = [];
    foreach ($builtinRoles as $key => $meta) {
        $roleSelectOptions[$key] = $meta['name'];
    }
    foreach ($customRoles as $cRole) {
        $roleSelectOptions['custom:'.$cRole->public_id] = $cRole->name.' (Custom)';
    }
    // Several drawers on this page post the same field names. Only the form that was refused gets its input and its
    // messages back, next to the field each one is about; the drawer opens again so the person sees them.
    $teamForm = $errors->any() ? (string) old('team_form') : '';
    [$teamFormKind, $teamFormId] = array_pad(explode(':', $teamForm, 2), 2, '');
    $teamFormOnPage = match ($teamFormKind) {
        'add-member', 'create-role' => $teamFormId === '',
        'edit-member', 'send-creds' => $members->getCollection()->contains('public_id', $teamFormId),
        'edit-role' => $customRoles->contains('public_id', $teamFormId),
        default => false,
    };
    if (! $teamFormOnPage) {
        $teamForm = $teamFormKind = '';
    }
    $teamFieldKeys = [
        'add-member' => ['name', 'email', 'role_choice', 'initial_password'],
        'create-role' => ['name', 'description', 'permissions'],
        'edit-member' => ['role_choice', 'status'],
        'edit-role' => ['name', 'description', 'permissions'],
        'send-creds' => ['new_password', 'admin_password'],
    ][$teamFormKind] ?? [];
    // Whatever has no field of its own in that drawer (or when no drawer came back) is listed in a notice.
    $teamOtherErrors = collect($errors->getMessages())
        ->reject(fn ($messages, $key) => in_array(explode('.', (string) $key)[0], $teamFieldKeys, true))
        ->flatten()->all();
    $teamPermissionError = $errors->first('permissions') ?: $errors->first('permissions.*');
@endphp

@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => 'Team & Roles',
    'breadcrumbTitle' => 'Team & Roles',
    'description' => 'Manage workspace co-workers, lead assignments, and role-based permissions.',
])
    @slot('pageActions')
        <x-button type="button" data-dialog-open="create-custom-role"><x-icon name="shield" />Create custom role</x-button>
        <x-button primary type="button" data-dialog-open="add-coworker"><x-icon name="add" />Add co-worker</x-button>
    @endslot

    @if($teamForm === '' && $teamOtherErrors !== [])
        <div class="notice" role="alert">
            <ul>
                @foreach($teamOtherErrors as $teamErrorMessage)
                    <li>{{ $teamErrorMessage }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <x-kpi-cards :items="[
        ['label' => 'Team members', 'value' => $seatLimit > 0 ? $seatUsed.' / '.$seatLimit : $totalMembersCount, 'note' => $seatLimit > 0 ? $seatUsed.' of '.$seatLimit.' plan seats used' : 'All co-workers in workspace', 'icon' => 'group'],
        ['label' => 'Active co-workers', 'value' => $activeCount, 'note' => 'Can sign in & receive leads', 'icon' => 'user'],
        ['label' => 'Invited', 'value' => $memberStats['invited'], 'note' => 'Have not joined yet', 'icon' => 'mail'],
        ['label' => 'Custom roles', 'value' => $customRoles->count(), 'note' => 'Tailored permission sets', 'icon' => 'shield'],
    ]" />

    @if(isset($workspaceToken['token']))
        <x-card title="Workspace PIN" description="This 4-digit PIN is required on every new device sign-in (Laptop A → Laptop B automatically signs out the previous device). It is issued by the SaaS Admin. Keep it private.">
            <div class="token-panel">
                <div class="token-panel-main">
                    <span class="token-panel-label">Current PIN</span>
                    <div class="token-panel-value">
                        <code class="token-code">{{ $workspaceToken['token'] }}</code>
                        <x-button type="button" :data-copy-text="$workspaceToken['token']"><x-icon name="copy" />Copy</x-button>
                    </div>
                    <p class="muted token-note">Emailed automatically to every co-worker you add. To get a new PIN, contact the SaaS Admin.</p>
                </div>
            </div>
        </x-card>
    @endif

    <x-card title="Co-workers & access" description="Assign built-in or custom roles to each team member. Active co-workers appear in the Lead assignment column." class="client-directory sales-directory">
        <div class="table-scroll" role="region" aria-label="Workspace team members" tabindex="0">
            <table>
                <thead>
                    <tr>
                        <th>Co-worker</th>
                        <th>Email</th>
                        <th>Role &amp; permissions</th>
                        <th>Assigned leads</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($members as $member)
                        @php
                            $currentChoice = $member->custom_role_public_id ? 'custom:'.$member->custom_role_public_id : $member->role;
                            $roleTitle = $member->custom_role_name ?: ($builtinRoles[$member->role]['name'] ?? ucfirst($member->role));
                            $effPerms = $member->role === 'owner'
                                ? Permission::workspaceRolePermissions('owner')
                                : ($member->custom_role_permissions ? (json_decode($member->custom_role_permissions, true) ?: []) : Permission::workspaceRolePermissions($member->role));
                        @endphp
                        <tr>
                            <th scope="row">
                                <strong>{{ $member->name }}</strong>
                                @if(($currentMembershipId ?? null) === $member->public_id)
                                    <x-badge tone="neutral">You</x-badge>
                                @endif
                            </th>
                            <td>{{ $member->email }}</td>
                            <td>
                                <strong>{{ $roleTitle }}</strong>
                                <div class="team-perm-pills">
                                    @foreach($effPerms as $permKey)
                                        @if(isset($permissionCatalog[$permKey]))
                                            <span class="pill">{{ $permissionCatalog[$permKey]['label'] }}</span>
                                        @endif
                                    @endforeach
                                </div>
                            </td>
                            <td><a class="pill" href="{{ route('workspace.leads.index', ['assignee' => $member->public_id]) }}">{{ (int) $member->assigned_leads_count }} {{ \Illuminate\Support\Str::plural('lead', (int) $member->assigned_leads_count) }}</a></td>
                            <td><x-badge :tone="$member->status === 'active' ? 'success' : 'warning'">{{ ucfirst($member->status) }}</x-badge></td>
                            <td>
                                <div class="row">
                                    @if($member->role !== 'owner' && $member->status === 'active' && strcasecmp((string) $member->email, (string) $account->email) !== 0)
                                        <x-button type="button" data-dialog-open="send-creds-{{ $member->public_id }}"><x-icon name="mail" />Send credentials</x-button>
                                    @endif
                                    <x-button type="button" data-dialog-open="edit-member-{{ $member->public_id }}">Manage access</x-button>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6"><x-empty-state title="No team members yet">Add your first co-worker to assign leads and manage roles.</x-empty-state></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <footer class="table-footer">{{ $members->links() }}</footer>
    </x-card>

    <x-card title="Roles & permissions matrix" description="Standard workspace roles plus any custom roles tailored to your studio." class="client-directory sales-directory">
        <div class="table-scroll" role="region" aria-label="Workspace roles and permissions" tabindex="0">
            <table>
                <thead>
                    <tr>
                        <th>Role</th>
                        @foreach($permissionCatalog as $permMeta)
                            <th>{{ $permMeta['label'] }}</th>
                        @endforeach
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($builtinRoles as $key => $meta)
                        @php($perms = Permission::workspaceRolePermissions($key))
                        <tr>
                            <th scope="row">
                                <strong>{{ $meta['name'] }}</strong>
                                <small class="muted">{{ $meta['description'] }}</small>
                                <x-badge tone="neutral">Built-in</x-badge>
                            </th>
                            @foreach(array_keys($permissionCatalog) as $permKey)
                                <td>@if(in_array($permKey, $perms, true))<span role="img" aria-label="Yes"><x-icon name="check" class="icon-inline" /></span>@else—@endif</td>
                            @endforeach
                            <td><span class="muted">System default</span></td>
                        </tr>
                    @endforeach
                    @foreach($customRoles as $cRole)
                        <tr>
                            <th scope="row">
                                <strong>{{ $cRole->name }}</strong>
                                @if($cRole->description)<small class="muted">{{ $cRole->description }}</small>@endif
                                <x-badge tone="success">Custom · {{ (int) $cRole->members_count }} {{ \Illuminate\Support\Str::plural('member', (int) $cRole->members_count) }}</x-badge>
                            </th>
                            @foreach(array_keys($permissionCatalog) as $permKey)
                                <td>@if(in_array($permKey, $cRole->permissions_list, true))<span role="img" aria-label="Yes"><x-icon name="check" class="icon-inline" /></span>@else—@endif</td>
                            @endforeach
                            <td>
                                <div class="row">
                                    <x-button type="button" data-dialog-open="edit-role-{{ $cRole->public_id }}">Edit</x-button>
                                    @if((int) $cRole->members_count === 0)
                                        <form method="post" action="{{ route('workspace.team.roles.destroy', $cRole->public_id) }}" data-submit-once data-confirm="Delete this role?">
                                            @csrf @method('DELETE')
                                            <x-button type="submit">Delete</x-button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @php($totalRolesCount = count($builtinRoles) + $customRoles->count())
        <footer class="table-footer"><span>Showing 1–{{ $totalRolesCount }} of {{ $totalRolesCount }} ({{ count($builtinRoles) }} built-in · {{ $customRoles->count() }} custom)</span></footer>
    </x-card>

    <x-drawer id="add-coworker" title="Add co-worker" description="Grant workspace access and select their role." class="sales-form-drawer" :initial-open="$teamForm === 'add-member'">
        <form id="add-coworker-form" method="post" action="{{ route('workspace.team.members.store') }}" class="stack" data-submit-once>
            @csrf
            <input type="hidden" name="team_form" value="add-member">
            @php($mine = $teamForm === 'add-member')
            @if($mine && $teamOtherErrors !== [])<div class="notice" role="alert">{{ implode(' ', $teamOtherErrors) }}</div>@endif
            <x-input id="member-name" name="name" label="Full name *" maxlength="120" required :fresh="! $mine" />
            <x-input id="member-email" name="email" type="email" label="Work email *" maxlength="254" required :fresh="! $mine" />
            <x-lead-select id="member-role" name="role_choice" label="Role *" required :error="$mine ? $errors->first('role_choice') : null">
                @foreach($roleSelectOptions as $choiceKey => $choiceLabel)
                    <option value="{{ $choiceKey }}" @selected(($mine ? old('role_choice', 'sales') : 'sales') === $choiceKey)>{{ $choiceLabel }}</option>
                @endforeach
            </x-lead-select>
            <x-input id="member-password" name="initial_password" type="password" label="Initial password * (min 12 characters)" minlength="12" maxlength="72" autocomplete="new-password" placeholder="Enter initial password (min 12 characters)" required :fresh="! $mine" />
            <p class="muted">The workspace PIN is emailed to the co-worker when you save. Give them this password yourself.</p>
        </form>
        <x-slot:footer>
            <x-button type="button" data-dialog-close>Cancel</x-button>
            <x-button primary type="submit" form="add-coworker-form">Save co-worker</x-button>
        </x-slot:footer>
    </x-drawer>

    <x-drawer id="create-custom-role" title="Create custom role" description="Choose exactly which modules this role can access." class="sales-form-drawer" :initial-open="$teamForm === 'create-role'">
        <form id="create-custom-role-form" method="post" action="{{ route('workspace.team.roles.store') }}" class="stack" data-submit-once>
            @csrf
            <input type="hidden" name="team_form" value="create-role">
            @php($mine = $teamForm === 'create-role')
            @if($mine && $teamOtherErrors !== [])<div class="notice" role="alert">{{ implode(' ', $teamOtherErrors) }}</div>@endif
            <x-input id="custom-role-name" name="name" label="Role name *" maxlength="60" placeholder="e.g. Senior Designer, Site Coordinator" required :fresh="! $mine" />
            <x-input id="custom-role-description" name="description" label="Description" maxlength="200" placeholder="Short summary of responsibilities" :fresh="! $mine" />
            <fieldset class="stack team-perm-fieldset" @if($mine && $teamPermissionError) aria-invalid="true" aria-describedby="custom-role-permissions-error" @endif>
                <legend>Permissions *</legend>
                @if($mine && $teamPermissionError)<p class="field-error" id="custom-role-permissions-error">{{ $teamPermissionError }}</p>@endif
                @foreach($permissionCatalog as $permKey => $permMeta)
                    <label class="team-perm-option">
                        <input type="checkbox" name="permissions[]" value="{{ $permKey }}" @checked($mine ? in_array($permKey, (array) old('permissions', []), true) : $permKey === Permission::ReadWorkspace->value)>
                        <span class="team-perm-copy"><strong>{{ $permMeta['label'] }}</strong><small class="muted">{{ $permMeta['description'] }}</small></span>
                    </label>
                @endforeach
            </fieldset>
        </form>
        <x-slot:footer>
            <x-button type="button" data-dialog-close>Cancel</x-button>
            <x-button primary type="submit" form="create-custom-role-form">Create role</x-button>
        </x-slot:footer>
    </x-drawer>

    @foreach($members as $member)
        @php($currentChoice = $member->custom_role_public_id ? 'custom:'.$member->custom_role_public_id : $member->role)
        @php($mine = $teamForm === 'edit-member:'.$member->public_id)
        <x-drawer :id="'edit-member-'.$member->public_id" :title="'Manage '.$member->name" :description="$member->email" class="sales-form-drawer" :initial-open="$mine">
            <form id="edit-member-form-{{ $member->public_id }}" method="post" action="{{ route('workspace.team.members.update', $member->public_id) }}" class="stack" data-submit-once>
                @csrf @method('PATCH')
                <input type="hidden" name="team_form" value="edit-member:{{ $member->public_id }}">
                @if($mine && $teamOtherErrors !== [])<div class="notice" role="alert">{{ implode(' ', $teamOtherErrors) }}</div>@endif
                @php($chosenRole = $mine && array_key_exists((string) old('role_choice'), $roleSelectOptions) ? old('role_choice') : $currentChoice)
                @php($chosenStatus = $mine && in_array(old('status'), ['active', 'suspended'], true) ? old('status') : $member->status)
                <x-lead-select :id="'edit-member-role-'.$member->public_id" name="role_choice" label="Role" required :error="$mine ? $errors->first('role_choice') : null">
                    @foreach($roleSelectOptions as $choiceKey => $choiceLabel)
                        <option value="{{ $choiceKey }}" @selected($chosenRole === $choiceKey)>{{ $choiceLabel }}</option>
                    @endforeach
                </x-lead-select>
                <x-lead-select :id="'edit-member-status-'.$member->public_id" name="status" label="Access status" required :error="$mine ? $errors->first('status') : null">
                    <option value="active" @selected($chosenStatus === 'active')>Active</option>
                    <option value="suspended" @selected($chosenStatus === 'suspended')>Suspended</option>
                </x-lead-select>
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button primary type="submit" :form="'edit-member-form-'.$member->public_id">Save access</x-button>
            </x-slot:footer>
        </x-drawer>

        @php($mine = $teamForm === 'send-creds:'.$member->public_id)
        <x-drawer :id="'send-creds-'.$member->public_id" :title="'Send credentials · '.$member->name" :description="$member->email" class="sales-form-drawer" :initial-open="$mine">
            <form id="send-creds-form-{{ $member->public_id }}" method="post" action="{{ route('workspace.team.members.send-credentials', $member->public_id) }}" class="stack" data-submit-once>
                @csrf
                <input type="hidden" name="team_form" value="send-creds:{{ $member->public_id }}">
                @if($mine && $teamOtherErrors !== [])<div class="notice" role="alert">{{ implode(' ', $teamOtherErrors) }}</div>@endif
                <p class="muted flush">This emails the member their <strong>Login URL</strong>, <strong>Email ID</strong>, <strong>Password</strong>, and the <strong>Workspace PIN</strong>.</p>
                <div class="field">
                    <span class="muted">Login URL</span>
                    <input type="text" value="{{ route('workspace.login') }}" readonly>
                </div>
                <div class="field">
                    <span class="muted">Workspace PIN</span>
                    <input type="text" value="{{ $workspaceToken['token'] ?? '' }}" readonly>
                </div>
                @if(empty($member->has_saved_password))
                    <x-input :id="'send-creds-pw-'.$member->public_id" name="new_password" type="password" label="Set new password * (required — no initial password saved)" minlength="12" maxlength="72" autocomplete="new-password" placeholder="Enter password (min 12 characters)" required :fresh="! $mine" />
                @else
                    <x-input :id="'send-creds-pw-'.$member->public_id" name="new_password" type="password" label="New password (optional — leave blank to send saved password)" minlength="12" maxlength="72" autocomplete="new-password" placeholder="Leave blank to send saved initial password" :fresh="! $mine" />
                @endif
                <x-admin-password-confirm :id="'send-creds-confirm-'.$member->public_id" label="Your own password to confirm" compact />
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button primary type="submit" :form="'send-creds-form-'.$member->public_id"><x-icon name="mail" />Send credentials email</x-button>
            </x-slot:footer>
        </x-drawer>
    @endforeach

    @foreach($customRoles as $cRole)
        @php($mine = $teamForm === 'edit-role:'.$cRole->public_id)
        <x-drawer :id="'edit-role-'.$cRole->public_id" :title="'Edit role · '.$cRole->name" class="sales-form-drawer" :initial-open="$mine">
            <form id="edit-role-form-{{ $cRole->public_id }}" method="post" action="{{ route('workspace.team.roles.update', $cRole->public_id) }}" class="stack" data-submit-once>
                @csrf @method('PATCH')
                <input type="hidden" name="team_form" value="edit-role:{{ $cRole->public_id }}">
                @if($mine && $teamOtherErrors !== [])<div class="notice" role="alert">{{ implode(' ', $teamOtherErrors) }}</div>@endif
                <x-input :id="'edit-role-name-'.$cRole->public_id" name="name" label="Role name *" :value="$cRole->name" maxlength="60" required :fresh="! $mine" />
                <x-input :id="'edit-role-desc-'.$cRole->public_id" name="description" label="Description" :value="$cRole->description ?? ''" maxlength="200" :fresh="! $mine" />
                <fieldset class="stack team-perm-fieldset" @if($mine && $teamPermissionError) aria-invalid="true" aria-describedby="edit-role-permissions-error-{{ $cRole->public_id }}" @endif>
                    <legend>Permissions *</legend>
                    @if($mine && $teamPermissionError)<p class="field-error" id="edit-role-permissions-error-{{ $cRole->public_id }}">{{ $teamPermissionError }}</p>@endif
                    @foreach($permissionCatalog as $permKey => $permMeta)
                        <label class="team-perm-option">
                            <input type="checkbox" name="permissions[]" value="{{ $permKey }}" @checked(in_array($permKey, $mine ? (array) old('permissions', []) : $cRole->permissions_list, true))>
                            <span class="team-perm-copy"><strong>{{ $permMeta['label'] }}</strong><small class="muted">{{ $permMeta['description'] }}</small></span>
                        </label>
                    @endforeach
                </fieldset>
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button primary type="submit" :form="'edit-role-form-'.$cRole->public_id">Save role</x-button>
            </x-slot:footer>
        </x-drawer>
    @endforeach
@endcomponent
