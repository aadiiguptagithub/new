<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\EntitlementDenied;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Actions\RevokeSessions;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Tenancy\WorkspaceRoles;
use App\Http\Controllers\Controller;
use App\Http\PanelResolver;
use App\Models\User;
use App\Support\MailPage;
use App\Support\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

class TeamRoleController extends Controller
{
    /** What the person is told under the permissions list of a custom role. */
    private const ROLE_MESSAGES = [
        'permissions.required' => 'Tick at least one permission for this role.',
        'permissions.array' => 'Tick at least one permission for this role.',
        'permissions.min' => 'Tick at least one permission for this role.',
        'permissions.*.in' => 'One of the ticked permissions is not available. Reload the page and tick again.',
    ];

    public function __construct(private WorkspaceRoles $roles) {}

    public function index(Request $request): View|JsonResponse
    {
        Gate::authorize(Permission::ManageTeam->value);
        $customRoles = $this->roles->listRoles();
        $permissionCatalog = Permission::workspaceCatalog();

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'members' => $this->roles->listMembers(),
                'custom_roles' => $customRoles,
                'builtin_roles' => WorkspaceRoles::BUILTIN_ROLES,
                'permissions' => $permissionCatalog,
            ]);
        }

        $members = $this->roles->paginateMembers(PerPage::resolve(25, $request));
        $memberStats = $this->roles->memberStats();
        $quotaSnapshot = app(ManageQuota::class)->snapshot();
        $tenantId = app(TenantContext::class)->id();
        $workspaceToken = app(WorkspaceDeviceToken::class)->ensureTenantToken($tenantId);

        return view('workspace.team.index', [
            'panel' => Panel::Workspace,
            'account' => $request->user(),
            'members' => $members,
            'memberStats' => $memberStats,
            'seatQuota' => $quotaSnapshot['resources']['seats'] ?? null,
            'customRoles' => $customRoles,
            'builtinRoles' => WorkspaceRoles::BUILTIN_ROLES,
            'permissionCatalog' => $permissionCatalog,
            'workspaceToken' => $workspaceToken,
            'currentMembershipId' => $request->attributes->get('membership')->membership_public_id ?? null,
        ]);
    }

    public function storeMember(Request $request): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::ManageTeam->value);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:254'],
            'role_choice' => ['required', 'string', 'max:48'],
            'initial_password' => ['nullable', 'string', 'min:12', 'max:72'],
            'tenant_id' => ['prohibited'],
        ]);

        try {
            $result = $this->roles->addMember($data);
        } catch (EntitlementDenied|PlanConflict $e) {
            if ($request->expectsJson() || $request->is('api/*')) {
                throw $e;
            }

            return redirect()->route('workspace.team.index')
                ->withInput($request->except('initial_password'))
                ->withErrors(['email' => $this->refusalMessage($e)]);
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json($result, 201);
        }

        $statusMessage = match (true) {
            $result['password_set_directly'] => 'Co-worker added and activated. They can sign in with the password you set.',
            $result['invitation_email_sent'] === false => 'Email delivery could not be confirmed. Add the same email to retry, or revoke access to free the seat.',
            $result['pending_invitation'] => 'Workspace invitation email submitted. Access activates once the co-worker confirms.',
            $result['invitation_email_sent'] === true => 'Password setup and verification emails submitted.',
            isset($data['initial_password']) => 'This person is already a co-worker: the role was updated and the password was not changed. Use Send credentials to set a new password.',
            default => 'Co-worker access updated.',
        };

        $statusMessage .= match ($result['pin_email_sent']) {
            true => ' The workspace PIN was emailed to them.',
            false => ' The workspace PIN email could not be sent, so give them the PIN shown on this page.',
            null => '',
        };

        return redirect()->route('workspace.team.index')->with('status', $statusMessage);
    }

    public function showInvitation(Request $request, string $membership): View
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $invite = DB::table('memberships as m')
            ->join('tenants as t', 't.id', '=', 'm.tenant_id')
            ->leftJoin('workspace_roles as r', fn ($join) => $join->on('r.id', '=', 'm.custom_role_id')->on('r.tenant_id', '=', 'm.tenant_id'))
            ->where('m.public_id', $membership)
            ->where('m.user_id', $user->id)
            ->where('t.status', 'active')
            ->whereIn('m.status', ['invited', 'active'])
            ->first(['m.public_id', 'm.role', 'm.status', 't.name as studio_name', 'r.name as custom_role_name']);
        abort_unless($invite !== null, 404);

        return view('workspace.team.accept-invitation', [
            'panel' => Panel::Workspace,
            'account' => $user,
            'invite' => $invite,
            'postUrl' => $request->fullUrl(),
        ]);
    }

    public function acceptInvitation(Request $request, string $membership): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $tenantId = $this->roles->acceptMemberInvitation($user, $membership);
        $request->session()->forget([
            'client_id', 'selected_client', 'project_id', 'selected_project', 'selected_lead_id',
            'onboarding_active', 'onboarding_tenant_id', 'notifications_seen_sig_workspace', 'notifications_read_at_workspace',
        ]);
        $request->session()->put('tenant_id', $tenantId);
        $request->session()->regenerate();

        return redirect(PanelResolver::path($request, '/'))
            ->with('status', 'Workspace invitation accepted.');
    }

    public function updateMember(Request $request, string $member): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::ManageTeam->value);
        $data = $request->validate([
            'role_choice' => ['required', 'string', 'max:48'],
            'status' => ['required', 'in:active,suspended'],
            'tenant_id' => ['prohibited'],
        ]);

        try {
            $this->roles->updateMember($member, $data);
        } catch (EntitlementDenied|PlanConflict $e) {
            if ($request->expectsJson() || $request->is('api/*')) {
                throw $e;
            }

            return redirect()->route('workspace.team.index')
                ->withErrors(['team' => $this->refusalMessage($e)]);
        }

        return $request->expectsJson() || $request->is('api/*')
            ? response()->json(['saved' => true])
            : redirect()->route('workspace.team.index')->with('status', 'Co-worker role and access saved.');
    }

    public function storeRole(Request $request): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::ManageTeam->value);
        $allowedKeys = array_keys(Permission::workspaceCatalog());
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'description' => ['nullable', 'string', 'max:200'],
            'permissions' => ['required', 'array', 'min:1'],
            'permissions.*' => ['required', 'string', Rule::in($allowedKeys)],
            'tenant_id' => ['prohibited'],
        ], self::ROLE_MESSAGES);

        $role = $this->roles->createRole($data);

        return $request->expectsJson() || $request->is('api/*')
            ? response()->json(['role' => $role], 201)
            : redirect()->route('workspace.team.index')->with('status', 'Custom role "'.$role->name.'" created.');
    }

    public function updateRole(Request $request, string $role): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::ManageTeam->value);
        $allowedKeys = array_keys(Permission::workspaceCatalog());
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'description' => ['nullable', 'string', 'max:200'],
            'permissions' => ['required', 'array', 'min:1'],
            'permissions.*' => ['required', 'string', Rule::in($allowedKeys)],
            'tenant_id' => ['prohibited'],
        ], self::ROLE_MESSAGES);

        $updated = $this->roles->updateRole($role, $data);

        return $request->expectsJson() || $request->is('api/*')
            ? response()->json(['role' => $updated])
            : redirect()->route('workspace.team.index')->with('status', 'Role "'.$updated->name.'" updated.');
    }

    public function destroyRole(Request $request, string $role): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::ManageTeam->value);
        $this->roles->deleteRole($role);

        return $request->expectsJson() || $request->is('api/*')
            ? response()->json(['deleted' => true])
            : redirect()->route('workspace.team.index')->with('status', 'Custom role removed.');
    }

    public function sendCredentials(Request $request, string $member, WorkspaceDeviceToken $tokens, TenantContext $context, RevokeSessions $sessions): RedirectResponse
    {
        Gate::authorize(Permission::ManageTeam->value);
        $data = $request->validate([
            'new_password' => ['nullable', 'string', 'min:12', 'max:72'],
            'tenant_id' => ['prohibited'],
        ]);
        $newPassword = isset($data['new_password']) && trim($data['new_password']) !== '' ? $data['new_password'] : null;

        $tenantId = $context->id();
        $target = $this->roles->credentialTarget($member, $newPassword !== null);
        $row = DB::table('memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.tenant_id', $tenantId)
            ->where('m.id', $target->id)
            ->first([
                'm.id as membership_id',
                'm.onboarding_password_encrypted',
                'u.id as user_id',
                'u.name',
                'u.email',
            ]);
        abort_unless($row !== null, 404);

        $plainPassword = null;
        if ($newPassword !== null) {
            $plainPassword = $newPassword;
            DB::transaction(function () use ($row, $tenantId, $plainPassword, $sessions): void {
                $user = User::query()->lockForUpdate()->findOrFail($row->user_id);
                $user->forceFill(['password' => Hash::make($plainPassword)])->save();
                DB::table('memberships')->where('tenant_id', $tenantId)->where('id', $row->membership_id)->update([
                    'onboarding_password_encrypted' => Crypt::encryptString($plainPassword),
                    'updated_at' => now(),
                ]);
                // The old password stops working everywhere: end every session opened with it.
                $sessions->handle($user);
            }, 3);
        } elseif (is_string($row->onboarding_password_encrypted) && $row->onboarding_password_encrypted !== '') {
            try {
                $plainPassword = Crypt::decryptString($row->onboarding_password_encrypted);
            } catch (Throwable) {
                $plainPassword = null;
            }
        }
        if ($plainPassword === null || $plainPassword === '') {
            return redirect()->route('workspace.team.index')
                ->withErrors(['team' => 'No saved initial password found for '.$row->email.'. Enter a new password in "Send credentials" to send fresh login details.']);
        }

        $tokenData = $tokens->ensureTenantToken($tenantId);
        $loginUrl = route('workspace.login');

        try {
            $brand = MailPage::team($tenantId);
            $html = view('emails.team-credentials', [
                'brand' => $brand,
                'memberName' => (string) $row->name,
                'email' => (string) $row->email,
                'password' => $plainPassword,
                'workspaceToken' => $tokenData['token'],
                'loginUrl' => $loginUrl,
            ])->render();

            Mail::mailer('platform')->html($html, function ($message) use ($row, $brand): void {
                $message->to((string) $row->email)
                    ->subject('Your login credentials for '.$brand['name']);
            });
        } catch (Throwable) {
            return redirect()->route('workspace.team.index')
                ->withErrors(['team' => 'Unable to send credentials email right now. Please verify SMTP settings in SaaS Admin.']);
        }

        return redirect()->route('workspace.team.index')
            ->with('status', 'Credentials email (ID, password, login URL & workspace PIN) sent to '.$row->email.'.');
    }

    /**
     * More seats only help when the plan refused the seat. The last-owner rule keeps its own message.
     */
    private function refusalMessage(EntitlementDenied|PlanConflict $e): string
    {
        return $e instanceof EntitlementDenied
            ? $e->getMessage().' Increase Team seats for this plan/company or upgrade in Billing.'
            : $e->getMessage();
    }
}
