<?php

namespace App\Policies;

use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class LeadConversionPolicy
{
    /**
     * Who turns a final quotation into a client and project: Owner and Manager, and whoever runs the BOQ desk
     * (the BOQ Lead), who checks the final quotation and closes the lead's BOQ work with it.
     */
    public static function mayConvert(object $membership): bool
    {
        return Permission::FinalizeQuotation->allowedForMembership($membership) || Permission::LeadBoq->allowedForMembership($membership);
    }

    public function create(User $user): bool
    {
        $tenantId = app(TenantContext::class)->id();
        $active = request()->attributes->get('membership');
        if ($active !== null
            && request()->isMethodSafe()
            && DB::transactionLevel() === 0
            && (int) ($active->tenant_id ?? 0) === $tenantId
            && (int) ($active->user_id ?? 0) === $user->id) {
            return $user->status === 'active' && self::mayConvert($active);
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

        return $user->status === 'active' && $member !== null && self::mayConvert($member);
    }
}
