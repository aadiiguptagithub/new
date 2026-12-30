<?php

namespace App\Domain\Tenancy;

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadWork;
use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Identity\Actions\RevokeSessions;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\Actions\EmailWorkspacePin;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Models\User;
use App\Support\FriendlyUrl;
use App\Support\MailPage;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WorkspaceRoles
{
    public const BUILTIN_ROLES = [
        'owner' => ['name' => 'Owner / Admin', 'description' => 'Full workspace administration across settings, team, roles, leads, site visits, BOQs, and quotations.'],
        'manager' => ['name' => 'Manager', 'description' => 'Manage CRM leads, BOQs, quotation approvals, and client/project conversions.'],
        'boq_lead' => ['name' => 'BOQ Lead', 'description' => 'Run the BOQ desk: see every BOQ request, give it to a BOQ Maker, review the BOQ and approve the quotation before it goes to the client.'],
        'estimator' => ['name' => 'Estimator (BOQ Maker)', 'description' => 'Build BOQs for the leads given to them, manage rate catalogue and templates, and prepare quotation drafts for approval.'],
        'sales' => ['name' => 'Sales Co-worker', 'description' => 'Leads section only: handle assigned leads, calls, Sales questionnaires, follow-ups, and schedule unassigned site visits. Cannot access BOQ or Site Visit table.'],
        'site_visitor' => ['name' => 'Site Visitor', 'description' => 'Site Visit section only: confirm, start/reach/submit assigned site visits with GPS, fill Site Visit questionnaires, remarks & files. Cannot access Leads or BOQ.'],
        'site_visitor_lead' => ['name' => 'Site Visitor Lead', 'description' => 'Site Visit section only: assign visits strictly to Site Visitors, handle confirmations/reschedules/submissions, and review submitted site visits. Cannot access Leads or BOQ.'],
        'viewer' => ['name' => 'Viewer', 'description' => 'Read-only access to BOQ records and reports.'],
    ];

    /** The name people read for a role key: "boq_lead" is "BOQ Lead", never "Boq_lead". */
    public static function label(?string $role): string
    {
        return self::BUILTIN_ROLES[(string) $role]['name'] ?? ucfirst(str_replace('_', ' ', (string) $role));
    }

    /**
     * The built-in roles a member can hold. The owner is set only through the owner invitation.
     *
     * @return list<string>
     */
    public static function memberRoles(): array
    {
        return array_values(array_diff(array_keys(self::BUILTIN_ROLES), ['owner']));
    }

    public function __construct(private TenantContext $context, private ManageQuota $quota) {}

    public function listRoles(): Collection
    {
        $tenantId = $this->context->id();
        $custom = DB::table('workspace_roles as wr')
            ->where('wr.tenant_id', $tenantId)
            ->select(['wr.id', 'wr.public_id', 'wr.slug', 'wr.name', 'wr.description', 'wr.permissions', 'wr.created_at'])
            ->selectSub(
                DB::table('memberships as m')
                    ->whereColumn('m.custom_role_id', 'wr.id')
                    ->where('m.tenant_id', $tenantId)
                    ->selectRaw('COUNT(*)'),
                'members_count'
            )
            ->orderBy('wr.name')
            ->get()
            ->map(function (object $row): object {
                $row->permissions_list = json_decode((string) $row->permissions, true) ?: [];

                return $row;
            });

        return $custom;
    }

    public function listMembers(): Collection
    {
        return $this->membersQuery()->limit(500)->get();
    }

    public function paginateMembers(int $perPage = 25): LengthAwarePaginator
    {
        return $this->membersQuery()->paginate($perPage)->withQueryString();
    }

    /**
     * @return array{total: int, active: int}
     */
    public function memberStats(): array
    {
        $row = DB::table('memberships')
            ->where('tenant_id', $this->context->id())
            ->selectRaw("COUNT(*) AS total, COALESCE(SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END), 0) AS active, COALESCE(SUM(CASE WHEN status = 'invited' THEN 1 ELSE 0 END), 0) AS invited")
            ->firstOrFail();

        return ['total' => (int) $row->total, 'active' => (int) $row->active, 'invited' => (int) $row->invited];
    }

    private function membersQuery(): Builder
    {
        $tenantId = $this->context->id();

        return DB::table('memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->leftJoin('workspace_roles as wr', function ($join) {
                $join->on('wr.id', '=', 'm.custom_role_id')
                    ->on('wr.tenant_id', '=', 'm.tenant_id');
            })
            ->where('m.tenant_id', $tenantId)
            ->select([
                'm.id', 'm.public_id', 'm.role', 'm.status', 'm.custom_role_id', 'm.created_at',
                // Only whether a password is on file: the encrypted value itself never leaves the server.
                DB::raw("(m.onboarding_password_encrypted IS NOT NULL AND m.onboarding_password_encrypted <> '') as has_saved_password"),
                'u.id as user_id', 'u.name', 'u.email', 'u.status as user_status',
                'wr.public_id as custom_role_public_id', 'wr.name as custom_role_name', 'wr.permissions as custom_role_permissions',
            ])
            ->selectSub(
                DB::table('leads as l')
                    ->whereColumn('l.assignee_id', 'm.id')
                    ->where('l.tenant_id', $tenantId)
                    ->selectRaw('COUNT(*)'),
                'assigned_leads_count'
            )
            ->orderByRaw("CASE WHEN m.role = 'owner' THEN 0 ELSE 1 END")
            ->orderBy('u.name');
    }

    /** @param array{name: string, description?: ?string, permissions: list<string>} $data */
    public function createRole(array $data): object
    {
        $tenantId = $this->context->id();
        $permissions = $this->normalizePermissions($data['permissions']);
        $slug = rtrim(mb_substr(Str::slug($data['name']), 0, 40), '-');
        if ($slug === '' || array_key_exists($slug, self::BUILTIN_ROLES)) {
            $slug = 'role-'.strtolower(Str::random(6));
        }

        return DB::transaction(function () use ($tenantId, $data, $permissions, $slug): object {
            $this->lockTenant();
            $actorMembership = $this->requireTeamManager($tenantId);
            $this->assertActorCanGrantPermissions($actorMembership, $permissions);
            if (DB::table('workspace_roles')->where('tenant_id', $tenantId)->count() >= 30) {
                throw new PlanConflict('This workspace has reached the maximum of 30 custom roles.');
            }
            $uniqueSlug = $slug;
            $suffix = 2;
            while (DB::table('workspace_roles')->where('tenant_id', $tenantId)->where('slug', $uniqueSlug)->exists()) {
                $uniqueSlug = mb_substr($slug, 0, 34).'-'.$suffix++;
            }
            $publicId = (string) Str::ulid();
            $id = DB::table('workspace_roles')->insertGetId([
                'public_id' => $publicId,
                'tenant_id' => $tenantId,
                'slug' => $uniqueSlug,
                'name' => trim($data['name']),
                'description' => isset($data['description']) && trim($data['description']) !== '' ? trim($data['description']) : null,
                'permissions' => json_encode($permissions, JSON_THROW_ON_ERROR),
                'is_system' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return DB::table('workspace_roles')->where('tenant_id', $tenantId)->where('id', $id)->firstOrFail();
        }, 3);
    }

    /** @param array{name: string, description?: ?string, permissions: list<string>} $data */
    public function updateRole(string $publicId, array $data): object
    {
        $tenantId = $this->context->id();
        $permissions = $this->normalizePermissions($data['permissions']);

        return DB::transaction(function () use ($tenantId, $publicId, $data, $permissions): object {
            $this->lockTenant();
            $actorMembership = $this->requireTeamManager($tenantId);
            $role = FriendlyUrl::where(DB::table('workspace_roles')->where('tenant_id', $tenantId), $publicId)
                ->lockForUpdate()
                ->first();
            abort_unless($role !== null, 404);
            if ($actorMembership->role !== 'owner' && (int) ($actorMembership->custom_role_id ?? 0) === (int) $role->id) {
                abort(403, 'You cannot modify your own custom role.');
            }
            $this->assertActorCanManageCustomRole($actorMembership, $role);
            $this->assertActorCanGrantPermissions($actorMembership, $permissions);

            DB::table('workspace_roles')
                ->where('tenant_id', $tenantId)
                ->where('id', $role->id)
                ->update([
                    'name' => trim($data['name']),
                    'description' => isset($data['description']) && trim($data['description']) !== '' ? trim($data['description']) : null,
                    'permissions' => json_encode($permissions, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);

            return DB::table('workspace_roles')->where('tenant_id', $tenantId)->where('id', $role->id)->firstOrFail();
        }, 3);
    }

    public function deleteRole(string $publicId): void
    {
        $tenantId = $this->context->id();
        DB::transaction(function () use ($tenantId, $publicId): void {
            $this->lockTenant();
            $actorMembership = $this->requireTeamManager($tenantId);
            $role = FriendlyUrl::where(DB::table('workspace_roles')->where('tenant_id', $tenantId), $publicId)
                ->lockForUpdate()
                ->first();
            abort_unless($role !== null, 404);
            if ($actorMembership->role !== 'owner' && (int) ($actorMembership->custom_role_id ?? 0) === (int) $role->id) {
                abort(403, 'You cannot delete your own custom role.');
            }
            $this->assertActorCanManageCustomRole($actorMembership, $role);

            $inUse = DB::table('memberships')
                ->where('tenant_id', $tenantId)
                ->where('custom_role_id', $role->id)
                ->exists();
            if ($inUse) {
                throw new PlanConflict('Reassign co-workers using this role before deleting it.');
            }

            DB::table('workspace_roles')->where('tenant_id', $tenantId)->where('id', $role->id)->delete();
        }, 3);
    }

    /** @param array{name: string, email: string, role_choice: string, initial_password?: ?string} $data
     * @return array{membership_public_id: string, created_user: bool, password_set_directly: bool, pending_invitation: bool, invitation_email_sent: ?bool, pin_email_sent: ?bool, setup_url: ?string}
     */
    public function addMember(array $data): array
    {
        $tenantId = $this->context->id();
        $email = Str::lower(trim($data['email']));
        [$baseRole, $customRoleId] = $this->resolveRoleChoice($data['role_choice']);

        $expiresAt = now()->addDays(7);
        $result = DB::transaction(function () use ($tenantId, $data, $email, $baseRole, $customRoleId, $expiresAt): array {
            $this->lockTenant();
            $actorMembership = $this->requireTeamManager($tenantId);
            $this->expireInvitations();
            $actorIsOwner = $actorMembership->role === 'owner';

            if ($baseRole === 'owner' && ! $actorIsOwner) {
                abort(403, 'Only a workspace owner can grant owner access.');
            }
            $this->assertActorCanAssignRole($actorMembership, $tenantId, $baseRole, $customRoleId);

            $user = User::query()->where('normalized_email', $email)->first();
            $createdUser = false;
            $initialPassword = isset($data['initial_password']) && trim($data['initial_password']) !== ''
                ? $data['initial_password']
                : null;
            $passwordSetDirectly = false;
            if ($user === null) {
                $user = User::query()->create([
                    'name' => trim($data['name']),
                    'email' => $email,
                    'password' => Hash::make($initialPassword ?? bin2hex(random_bytes(24))),
                    'status' => 'active',
                ]);
                if ($initialPassword !== null) {
                    $user->forceFill(['email_verified_at' => now()])->save();
                    $passwordSetDirectly = true;
                }
                $createdUser = true;
            }

            $existing = DB::table('memberships')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            $hasSubscription = DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->exists();

            if ($existing !== null) {
                if ($existing->role === 'owner' && ! $actorIsOwner) {
                    abort(403, 'Only a workspace owner can modify another owner.');
                }
                if (! $actorIsOwner && (int) $existing->user_id === (int) $actorMembership->user_id) {
                    abort(403, 'You cannot modify your own role or access status.');
                }
                $this->assertActorCanManageTargetMembership($actorMembership, $tenantId, $existing);
                if ($existing->role === 'owner' && $existing->status === 'active' && $baseRole !== 'owner') {
                    $this->assertAnotherActiveOwnerExists($tenantId, (int) $existing->id);
                }

                $invited = $this->awaitsAcceptance($tenantId, $existing, $user);
                $nextStatus = $invited ? 'invited' : 'active';
                $setupPending = ! $invited && ! $user->hasVerifiedEmail() && $existing->invitation_expires_at !== null;
                $quotaRef = $existing->quota_reference ?? ('membership:'.$existing->public_id);
                if (in_array($existing->status, ['suspended', 'revoked'], true) && $hasSubscription) {
                    $quotaRef = 'membership:'.$existing->public_id.':'.Str::lower(Str::random(8));
                    $this->quota->reserve(QuotaResource::Seats, $quotaRef, 1);
                }

                DB::table('memberships')
                    ->where('tenant_id', $tenantId)
                    ->where('id', $existing->id)
                    ->update([
                        'role' => $baseRole,
                        'custom_role_id' => $customRoleId,
                        'status' => $nextStatus,
                        'invitation_expires_at' => ($invited || $setupPending) ? $expiresAt : null,
                        'quota_reference' => $quotaRef,
                        'updated_at' => now(),
                    ]);

                return [
                    'membership_public_id' => (string) $existing->public_id,
                    'created_user' => false,
                    'pending_invitation' => $invited,
                    'setup_pending' => $setupPending,
                    'needs_pin' => ! $invited && ($setupPending || in_array($existing->status, ['suspended', 'revoked'], true)),
                    'user' => $user,
                ];
            }

            $publicId = (string) Str::ulid();
            $quotaRef = 'membership:'.$publicId;
            if ($hasSubscription) {
                $this->quota->reserve(QuotaResource::Seats, $quotaRef, 1);
            }
            $initialStatus = $createdUser ? 'active' : 'invited';

            DB::table('memberships')->insert([
                'public_id' => $publicId,
                'tenant_id' => $tenantId,
                'user_id' => $user->id,
                'role' => $baseRole,
                'custom_role_id' => $customRoleId,
                'status' => $initialStatus,
                'invitation_expires_at' => $passwordSetDirectly ? null : $expiresAt,
                'onboarding_password_encrypted' => $initialPassword !== null ? Crypt::encryptString($initialPassword) : null,
                'quota_reference' => $quotaRef,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return [
                'membership_public_id' => $publicId,
                'created_user' => $createdUser,
                'password_set_directly' => $passwordSetDirectly,
                'pending_invitation' => ! $createdUser,
                'setup_pending' => $createdUser && ! $passwordSetDirectly,
                'needs_pin' => $createdUser,
                'user' => $user,
            ];
        }, 3);

        $emailSent = null;
        if ($result['setup_pending']) {
            try {
                $token = Password::broker(Panel::Workspace->broker())->createToken($result['user']);
                $result['user']->sendPasswordResetNotification($token);
                $result['user']->sendEmailVerificationNotification();
                $emailSent = true;
            } catch (\Throwable) {
                $emailSent = false;
            }
        } elseif ($result['pending_invitation']) {
            $emailSent = $this->sendExistingUserInvitationEmail($result['user'], (string) $result['membership_public_id'], $tenantId, $expiresAt);
        }
        // Someone invited from another workspace gets the PIN inside the invitation email instead.
        $pinSent = $result['needs_pin'] ? app(EmailWorkspacePin::class)->sendNow($tenantId, (string) $result['user']->email) : null;

        return [
            'membership_public_id' => $result['membership_public_id'],
            'created_user' => $result['created_user'],
            'password_set_directly' => ! empty($result['password_set_directly']),
            'pending_invitation' => $result['pending_invitation'],
            'invitation_email_sent' => $emailSent,
            'pin_email_sent' => $pinSent,
            'setup_url' => null,
        ];
    }

    public static function expiredInvitationCandidates(): Builder
    {
        $now = now();

        return DB::table('memberships')
            ->where(function (Builder $query) use ($now): void {
                $query->where(fn (Builder $invited) => $invited->where('status', 'invited')
                    ->where(fn (Builder $due) => $due->where('invitation_expires_at', '<=', $now)
                        ->orWhere(fn (Builder $legacy) => $legacy->whereNull('invitation_expires_at')->where('updated_at', '<=', $now->copy()->subDays(7)))))
                    ->orWhere(fn (Builder $setup) => $setup->where('status', 'active')->where('role', '<>', 'owner')
                        ->where('invitation_expires_at', '<=', $now)
                        ->whereIn('user_id', DB::table('users')->whereNull('email_verified_at')->select('id')));
            });
    }

    public function expireInvitations(): int
    {
        return DB::transaction(function (): int {
            $tenantId = $this->context->id();
            DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->firstOrFail();
            $expired = self::expiredInvitationCandidates()->where('tenant_id', $tenantId)
                ->orderBy('id')->limit(50)->lockForUpdate()->get();
            $count = 0;

            foreach ($expired as $member) {
                if ($member->status === 'active' && User::query()->lockForUpdate()->find($member->user_id)?->hasVerifiedEmail()) {
                    continue;
                }
                $this->quota->release(QuotaResource::Seats, $member->quota_reference ?? 'membership:'.$member->public_id);
                DB::table('memberships')->where('tenant_id', $tenantId)->where('id', $member->id)->update([
                    'status' => 'revoked',
                    'invitation_expires_at' => $member->invitation_expires_at ?? now(),
                    'updated_at' => now(),
                ]);
                $count++;
            }

            return $count;
        }, 3);
    }

    public function acceptMemberInvitation(User $actor, string $membershipPublicId): int
    {
        return DB::transaction(function () use ($actor, $membershipPublicId): int {
            $row = DB::table('memberships as m')
                ->join('tenants as t', 't.id', '=', 'm.tenant_id')
                ->where('m.public_id', $membershipPublicId)
                ->where('m.user_id', $actor->id)
                ->where('t.status', 'active')
                ->where(fn (Builder $query) => $query->where('m.status', 'active')->orWhereNull('m.invitation_expires_at')
                    ->orWhere('m.invitation_expires_at', '>', now()))
                ->select(['m.id', 'm.tenant_id', 'm.status'])
                ->lockForUpdate()
                ->first();
            abort_unless($row !== null && in_array($row->status, ['invited', 'active'], true), 404);

            if ($row->status === 'invited') {
                DB::table('memberships')
                    ->where('tenant_id', $row->tenant_id)
                    ->where('id', $row->id)
                    ->update(['status' => 'active', 'invitation_expires_at' => null, 'updated_at' => now()]);
            }

            if (! $actor->hasVerifiedEmail()) {
                $actor->markEmailAsVerified();
            }

            return (int) $row->tenant_id;
        }, 3);
    }

    private function sendExistingUserInvitationEmail(User $user, string $membershipPublicId, int $tenantId, \DateTimeInterface $expiresAt): bool
    {
        $brand = MailPage::team($tenantId);
        $subject = 'Workspace invitation · '.$brand['name'];
        $pin = app(WorkspaceDeviceToken::class)->ensureTenantToken($tenantId)['token'];
        $acceptUrl = URL::temporarySignedRoute('workspace.team.invitations.accept', $expiresAt, [
            'membership' => $membershipPublicId,
        ]);

        try {
            return Mail::send(MailPage::parts($subject,
                "You have been invited to join {$brand['name']}.\n\nSign in with {$user->email} and open this link within 7 days to accept workspace access:\n{$acceptUrl}\n\nWhen you are asked for the workspace PIN, enter {$pin}.\n\nIf you do not know this studio, ignore this email: nothing changes unless you open the link above.",
                $brand), [], static function ($message) use ($user, $subject): void {
                    $message->to($user->email)->subject($subject);
                }) !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @param array{role_choice: string, status: string} $data */
    public function updateMember(string $memberPublicId, array $data): void
    {
        $tenantId = $this->context->id();
        [$baseRole, $customRoleId] = $this->resolveRoleChoice($data['role_choice']);
        $status = $data['status'];

        DB::transaction(function () use ($tenantId, $memberPublicId, $baseRole, $customRoleId, $status): void {
            $this->lockTenant();
            $actorMembership = $this->requireTeamManager($tenantId);
            $actorIsOwner = $actorMembership->role === 'owner';

            $member = FriendlyUrl::where(DB::table('memberships')->where('tenant_id', $tenantId), $memberPublicId)
                ->lockForUpdate()
                ->first();
            abort_unless($member !== null, 404);

            if (($baseRole === 'owner' || $member->role === 'owner') && ! $actorIsOwner) {
                abort(403, 'Only a workspace owner can grant or modify owner access.');
            }
            if (! $actorIsOwner && (int) $member->user_id === (int) $actorMembership->user_id) {
                abort(403, 'You cannot modify your own role or access status.');
            }
            $this->assertActorCanManageTargetMembership($actorMembership, $tenantId, $member);
            $this->assertActorCanAssignRole($actorMembership, $tenantId, $baseRole, $customRoleId);

            $losingOwner = $member->role === 'owner' && $member->status === 'active'
                && ($baseRole !== 'owner' || $status !== 'active');
            if ($losingOwner) {
                $this->assertAnotherActiveOwnerExists($tenantId, (int) $member->id);
            }

            $memberUser = User::query()->find($member->user_id);
            $awaitsAcceptance = $memberUser === null || $this->awaitsAcceptance($tenantId, $member, $memberUser);
            if ($awaitsAcceptance && $status === 'active' && $member->status !== 'invited') {
                throw ValidationException::withMessages([
                    'status' => 'This person has not accepted the workspace invitation yet. Add them again from "Add co-worker" to send a fresh invitation.',
                ]);
            }
            $effectiveStatus = ($awaitsAcceptance && $status === 'active') ? 'invited' : $status;
            // A member who held access and finished account setup no longer has a pending invitation.
            $clearInvitation = $member->status === 'active' && $effectiveStatus !== 'active'
                && $memberUser !== null && $memberUser->hasVerifiedEmail();
            $quotaRef = $member->quota_reference ?? ('membership:'.$member->public_id);
            if ($member->status !== $effectiveStatus && DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->exists()) {
                if ($effectiveStatus === 'active' && in_array($member->status, ['suspended', 'revoked'], true)) {
                    $quotaRef = 'membership:'.$member->public_id.':'.Str::lower(Str::random(8));
                    $this->quota->reserve(QuotaResource::Seats, $quotaRef, 1);
                } elseif (in_array($member->status, ['active', 'invited'], true) && in_array($effectiveStatus, ['suspended', 'revoked'], true)) {
                    $this->quota->release(QuotaResource::Seats, $quotaRef);
                }
            }

            DB::table('memberships')
                ->where('tenant_id', $tenantId)
                ->where('id', $member->id)
                ->update([
                    'role' => $baseRole,
                    'custom_role_id' => $customRoleId,
                    'status' => $effectiveStatus,
                    'invitation_expires_at' => $clearInvitation ? null : $member->invitation_expires_at,
                    'quota_reference' => $quotaRef,
                    'updated_at' => now(),
                ]);

            // P-11: Revoke active sessions immediately when suspending or revoking a co-worker
            if ($member->status === 'active' && in_array($effectiveStatus, ['suspended', 'revoked'], true)) {
                $targetUser = User::query()->lockForUpdate()->find($member->user_id);
                if ($targetUser !== null) {
                    app(RevokeSessions::class)->handle($targetUser);
                }
            }
            if (in_array($effectiveStatus, ['suspended', 'revoked'], true) && $member->status !== $effectiveStatus) {
                app(LeadDirectory::class)->returnWorkOfMember((int) $member->id);
            } elseif ($effectiveStatus === 'active' && ! app(LeadWork::class)->siteVisitors()->where('member.id', $member->id)->exists()) {
                // Moved to a role that does not go on site: their open visits wait for a new visitor.
                app(LeadDirectory::class)->releaseVisitsOf((int) $member->id);
            }
        }, 3);
    }

    /**
     * Resolve the member a team manager may send login credentials to.
     *
     * A password may only be set here for an account that belongs to this workspace alone;
     * anyone who also uses another workspace must reset their own password.
     */
    public function credentialTarget(string $memberPublicId, bool $settingPassword): object
    {
        $tenantId = $this->context->id();
        $actorMembership = $this->requireTeamManager($tenantId);

        $member = FriendlyUrl::where(DB::table('memberships')->where('tenant_id', $tenantId), $memberPublicId)->first();
        abort_unless($member !== null, 404);

        if ((int) $member->user_id === (int) $actorMembership->user_id) {
            abort(403, 'Change your own password from your account security page.');
        }
        if ($member->role === 'owner') {
            abort(403, 'Owner login credentials cannot be issued by another member.');
        }
        $this->assertActorCanManageTargetMembership($actorMembership, $tenantId, $member);

        if ($member->status !== 'active') {
            throw ValidationException::withMessages([
                'team' => 'Credentials can only be sent to an active team member.',
            ]);
        }
        if ($settingPassword && $this->belongsToAnotherWorkspace($tenantId, (int) $member->user_id)) {
            throw ValidationException::withMessages([
                'team' => 'This person also uses another workspace, so their password cannot be set here. Ask them to use "Forgot password" on the login page.',
            ]);
        }

        return $member;
    }

    /**
     * True while an existing account has been added to this workspace but has not accepted yet.
     * Accounts created by this workspace that still need first-time setup are not included.
     */
    private function awaitsAcceptance(int $tenantId, object $membership, User $user): bool
    {
        if ($membership->status === 'invited') {
            return true;
        }
        if ($membership->status === 'active' || $membership->invitation_expires_at === null) {
            return false;
        }

        return $user->hasVerifiedEmail() || $this->belongsToAnotherWorkspace($tenantId, (int) $user->id);
    }

    private function belongsToAnotherWorkspace(int $tenantId, int $userId): bool
    {
        return DB::table('memberships')
            ->where('user_id', $userId)
            ->where('tenant_id', '<>', $tenantId)
            ->exists();
    }

    private function requireTeamManager(int $tenantId): object
    {
        $actorId = request()->user()?->getAuthIdentifier();
        abort_unless(is_numeric($actorId), 403, 'Authenticated workspace membership is required.');

        $membership = DB::table('memberships as m')
            ->leftJoin('workspace_roles as wr', function ($join): void {
                $join->on('wr.id', '=', 'm.custom_role_id')->on('wr.tenant_id', '=', 'm.tenant_id');
            })
            ->where('m.tenant_id', $tenantId)
            ->where('m.user_id', (int) $actorId)
            ->where('m.status', 'active')
            ->first(['m.id', 'm.user_id', 'm.role', 'm.custom_role_id', 'wr.permissions as custom_role_permissions']);

        abort_unless(
            $membership !== null && Permission::ManageTeam->allowedForMembership($membership),
            403,
            'Team management permission is required.'
        );

        return $membership;
    }

    /**
     * @param  list<string>  $requestedPermissions
     */
    private function assertActorCanGrantPermissions(object $actorMembership, array $requestedPermissions): void
    {
        if ($actorMembership->role === 'owner') {
            return;
        }
        if (in_array(Permission::ManageTeam->value, $requestedPermissions, true)) {
            abort(403, 'Only a workspace owner can grant team management permissions.');
        }
        $actorPermissions = $this->effectivePermissionsForMembership($actorMembership);
        $exceeded = array_diff($requestedPermissions, $actorPermissions);
        if ($exceeded !== []) {
            abort(403, 'You can only grant permissions that your own role possesses.');
        }
    }

    private function assertActorCanAssignRole(object $actorMembership, int $tenantId, string $baseRole, ?int $customRoleId): void
    {
        if ($actorMembership->role === 'owner') {
            return;
        }
        $customPermissions = null;
        if ($customRoleId !== null) {
            $customPermissions = DB::table('workspace_roles')
                ->where('tenant_id', $tenantId)
                ->where('id', $customRoleId)
                ->value('permissions');
        }
        $targetPermissions = $this->effectivePermissionsForMembership((object) [
            'role' => $baseRole,
            'custom_role_id' => $customRoleId,
            'custom_role_permissions' => $customPermissions,
        ]);
        $this->assertActorCanGrantPermissions($actorMembership, $targetPermissions);
    }

    private function assertActorCanManageTargetMembership(object $actorMembership, int $tenantId, object $targetMembership): void
    {
        if ($actorMembership->role === 'owner') {
            return;
        }
        $customPermissions = null;
        if ($targetMembership->custom_role_id !== null) {
            $customPermissions = DB::table('workspace_roles')
                ->where('tenant_id', $tenantId)
                ->where('id', $targetMembership->custom_role_id)
                ->value('permissions');
        }
        $currentPermissions = $this->effectivePermissionsForMembership((object) [
            'role' => $targetMembership->role,
            'custom_role_id' => $targetMembership->custom_role_id,
            'custom_role_permissions' => $customPermissions,
        ]);
        if (in_array(Permission::ManageTeam->value, $currentPermissions, true)) {
            abort(403, 'Only a workspace owner can modify another team manager.');
        }
        $actorPermissions = $this->effectivePermissionsForMembership($actorMembership);
        if (array_diff($currentPermissions, $actorPermissions) !== []) {
            abort(403, 'You cannot modify a team member who holds permissions beyond your own role.');
        }
    }

    private function assertActorCanManageCustomRole(object $actorMembership, object $role): void
    {
        if ($actorMembership->role === 'owner') {
            return;
        }
        $existingPermissions = json_decode((string) ($role->permissions ?? '[]'), true);
        if (! is_array($existingPermissions)) {
            $existingPermissions = [];
        }
        if (in_array(Permission::ManageTeam->value, $existingPermissions, true)) {
            abort(403, 'Only a workspace owner can modify or delete a role with team management permissions.');
        }
        $actorPermissions = $this->effectivePermissionsForMembership($actorMembership);
        if (array_diff($existingPermissions, $actorPermissions) !== []) {
            abort(403, 'You cannot modify or delete a role that holds permissions beyond your own role.');
        }
    }

    /**
     * @return list<string>
     */
    private function effectivePermissionsForMembership(object $membership): array
    {
        $granted = [];
        foreach (array_keys(Permission::workspaceCatalog()) as $permValue) {
            $enum = Permission::tryFrom($permValue);
            if ($enum !== null && $enum->allowedForMembership($membership)) {
                $granted[] = $permValue;
            }
        }

        return $granted;
    }

    private function assertAnotherActiveOwnerExists(int $tenantId, int $excludingMembershipId): void
    {
        $otherOwners = DB::table('memberships')
            ->where('tenant_id', $tenantId)
            ->where('role', 'owner')
            ->where('status', 'active')
            ->where('id', '<>', $excludingMembershipId)
            ->count();
        if ($otherOwners < 1) {
            throw new PlanConflict('At least one active workspace owner is required.');
        }
    }

    /** @return array{0: string, 1: ?int} */
    private function resolveRoleChoice(string $choice): array
    {
        if (array_key_exists($choice, self::BUILTIN_ROLES)) {
            return [$choice, null];
        }

        if (str_starts_with($choice, 'custom:')) {
            $publicId = substr($choice, 7);
            $custom = DB::table('workspace_roles')
                ->where('tenant_id', $this->context->id())
                ->where('public_id', $publicId)
                ->first();
            if ($custom !== null) {
                return ['viewer', (int) $custom->id];
            }
        }

        throw ValidationException::withMessages(['role_choice' => 'Select a valid built-in or custom role.']);
    }

    /** @param list<string> $raw
     * @return list<string>
     */
    private function normalizePermissions(array $raw): array
    {
        $allowed = array_keys(Permission::workspaceCatalog());
        $clean = array_values(array_unique(array_intersect($raw, $allowed)));
        if (! in_array(Permission::ReadWorkspace->value, $clean, true)) {
            array_unshift($clean, Permission::ReadWorkspace->value);
        }

        return $clean;
    }

    private function lockTenant(): void
    {
        DB::table('tenants')->where('id', $this->context->id())->where('status', 'active')->lockForUpdate()->firstOrFail();
    }
}
