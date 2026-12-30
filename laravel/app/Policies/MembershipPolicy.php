<?php

namespace App\Policies;

use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;

class MembershipPolicy
{
    public function view(User $user, Membership $membership): bool
    {
        return (int) $membership->tenant_id === app(TenantContext::class)->id()
            && (int) $membership->user_id === $user->id && $membership->status === 'active';
    }

    public function purchaseSubscription(User $user): bool
    {
        try {
            $tenantId = app(TenantContext::class)->id();
        } catch (\LogicException) {
            return false;
        }

        return Membership::query()
            ->where('tenant_id', $tenantId)
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->where('role', 'owner')
            ->exists();
    }
}
