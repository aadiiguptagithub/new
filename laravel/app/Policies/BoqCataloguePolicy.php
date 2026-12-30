<?php

namespace App\Policies;

use App\Domain\Boq\BoqAccess;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\Models\TenantModel;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class BoqCataloguePolicy
{
    public function viewAny(User $user): bool
    {
        $member = $this->member($user);

        return $member !== null && Permission::ViewBoq->allowedForMembership($member);
    }

    public function view(User $user, TenantModel $model): bool
    {
        return (int) $model->tenant_id === app(TenantContext::class)->id()
            && $this->hasPermission($user, Permission::ViewBoq);
    }

    /** BOQ and quotation work. BoqLeadScope keeps a BOQ Maker to the leads given to them. */
    public function create(User $user): bool
    {
        $member = $this->member($user, true);

        return $member !== null && Permission::EditBoq->allowedForMembership($member)
            && app(BoqAccess::class)->allows();
    }

    public function update(User $user, TenantModel $model): bool
    {
        return (int) $model->tenant_id === app(TenantContext::class)->id()
            && $this->create($user);
    }

    private function hasPermission(User $user, Permission $permission, bool $fresh = false): bool
    {
        $member = $this->member($user, $fresh);

        return $member !== null && $permission->allowedForMembership($member);
    }

    private function member(User $user, bool $fresh = false): ?object
    {
        $tenantId = app(TenantContext::class)->id();
        $req = app()->bound('request') ? request() : null;
        $active = $fresh ? null : $req?->attributes->get('membership');
        if ($active !== null && $req->isMethodSafe() && (int) ($active->tenant_id ?? 0) === $tenantId && (int) ($active->user_id ?? 0) === $user->id) {
            return $active;
        }
        $canMemoize = $req !== null && $req->attributes->get('_active_http_dispatch') === true && DB::transactionLevel() === 0;
        $memoKey = 'boq_policy_member:'.$tenantId.':'.$user->id;
        if ($canMemoize && $req->attributes->has($memoKey)) {
            return $req->attributes->get($memoKey);
        }
        $member = DB::table('memberships')
            ->leftJoin('workspace_roles', function ($join) {
                $join->on('workspace_roles.id', '=', 'memberships.custom_role_id')
                    ->on('workspace_roles.tenant_id', '=', 'memberships.tenant_id');
            })
            ->where('memberships.tenant_id', $tenantId)
            ->where('memberships.user_id', $user->id)
            ->where('memberships.status', 'active')
            ->first(['memberships.role', 'workspace_roles.permissions as custom_role_permissions']);
        if ($canMemoize) {
            $req->attributes->set($memoKey, $member);
        }

        return $member;
    }
}
