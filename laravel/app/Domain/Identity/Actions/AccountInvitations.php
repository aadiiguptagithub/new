<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Identity\Models\Account;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Notifications\AccountInvitation;
use App\Domain\Identity\Panel;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AccountInvitations
{
    public function __construct(private RecordPlatformAudit $audit, private TenantContext $context, private ManageQuota $quota) {}

    public function issue(PlatformUser $actor, Panel $panel, string $role, ?int $tenant, string $name, string $email): void
    {
        abort_unless($panel === Panel::Workspace ? $tenant !== null && $role === 'owner' : $tenant === null && in_array($role, ['finance', 'operations', 'support'], true), 403);
        $email = Str::lower(trim($email));
        if ($panel === Panel::Workspace && $tenant !== null) {
            $this->revokePendingWorkspaceOwners($tenant);
        } else {
            DB::table('account_invitations')->where('panel', $panel->value)->whereNull('tenant_id')->where('email', $email)
                ->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
        }
        $id = (string) Str::ulid();
        $token = bin2hex(random_bytes(32));
        DB::table('account_invitations')->insert([
            'public_id' => $id, 'tenant_id' => $tenant, 'issued_by' => $actor->id,
            'panel' => $panel->value, 'role' => $role, 'email' => $email, 'name' => $name,
            'token_hash' => hash('sha256', $token), 'expires_at' => now()->addDay(),
        ]);
        $company = $tenant === null ? null : DB::table('tenants')->where('id', $tenant)->value('name');
        Notification::route('mail', $email)->notify(new AccountInvitation($panel, $id, $token, $company));
        $this->audit->handle($actor->id, 'invitation.issued', $id, $tenant, ['panel' => $panel->value, 'role' => $role]);
    }

    public function revokePendingWorkspaceOwners(int $tenant): void
    {
        DB::table('account_invitations')->where('panel', Panel::Workspace->value)->where('tenant_id', $tenant)->where('role', 'owner')
            ->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    public function accept(Panel $panel, string $id, string $token, ?string $password, ?Account $signedIn): void
    {
        DB::transaction(function () use ($panel, $id, $token, $password, $signedIn) {
            $row = DB::table('account_invitations')->where('public_id', $id)->where('panel', $panel->value)->firstOrFail();
            $tenant = null;
            if ($row->tenant_id !== null) {
                $tenant = DB::table('tenants')->where('id', $row->tenant_id)->lockForUpdate()->firstOrFail();
                abort_unless($tenant->status === 'active', 404);
            } else {
                abort_unless(PlatformUser::whereKey($row->issued_by)->where('status', 'active')->where('role', 'owner')->lockForUpdate()->exists(), 404);
            }

            $row = DB::table('account_invitations')->where('id', $row->id)->lockForUpdate()->firstOrFail();
            abort_unless($row->accepted_at === null && $row->revoked_at === null && now()->lessThan($row->expires_at) && hash_equals($row->token_hash, hash('sha256', $token)), 404);
            abort_if($panel === Panel::Workspace && $tenant?->contact_email !== $row->email, 404);

            $model = $panel === Panel::Workspace ? User::class : PlatformUser::class;
            $account = $model::query()->where('normalized_email', $row->email)->lockForUpdate()->first();
            if ($account !== null) {
                abort_unless($panel === Panel::Workspace && $signedIn?->id === $account->id && $signedIn->panel() === $panel && $account->status === 'active' && $account->hasVerifiedEmail(), 403, 'Sign in with the invited email, then reopen the invitation.');
            } else {
                if ($password === null) {
                    throw ValidationException::withMessages(['password' => 'Enter and confirm a new password.']);
                }
                $account = new $model(['name' => $row->name, 'email' => $row->email, 'password' => $password]);
                if ($panel === Panel::Platform) {
                    $account->forceFill(['role' => $row->role]);
                }
                $account->save();
                $account->markEmailAsVerified();
            }

            if ($panel === Panel::Workspace) {
                $this->attachOwner($row, $account);
            }
            DB::table('account_invitations')->where('id', $row->id)->update(['accepted_at' => now()]);
            $this->audit->handle(null, 'invitation.accepted', $id, $row->tenant_id, ['panel' => $panel->value, 'role' => $row->role]);
        }, 3);
    }

    private function attachOwner(object $invitation, Account $account): void
    {
        $tenant = $invitation->tenant_id;
        abort_unless($tenant !== null && $invitation->role === 'owner', 404);
        abort_if(DB::table('memberships')->where('tenant_id', $tenant)->where('user_id', $account->id)->exists(), 409, 'The invited account already has a membership.');
        abort_if(DB::table('memberships')->where('tenant_id', $tenant)->where('role', 'owner')->where('status', 'active')->exists(), 409, 'This company already has an active owner.');
        $id = (string) Str::ulid();
        if (DB::table('tenant_subscriptions')->where('tenant_id', $tenant)->exists()) {
            $this->context->set($tenant);
            try {
                $this->quota->reserve(QuotaResource::Seats, 'membership:'.$id);
            } finally {
                $this->context->clear();
            }
        }
        DB::table('memberships')->insert(['public_id' => $id, 'tenant_id' => $tenant, 'user_id' => $account->id,
            'role' => 'owner', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }
}
