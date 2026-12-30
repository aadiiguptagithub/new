<?php

namespace App\Domain\Tenancy\Actions;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AvailableMemberships
{
    public function listForRequest(User $user): Collection
    {
        if (! app()->bound('request')) {
            return $this->query($user)->limit(100)->get();
        }
        $cacheKey = 'available_memberships_list_'.$user->id;
        $attributes = request()->attributes;
        if (! $attributes->has($cacheKey)) {
            $attributes->set($cacheKey, $this->query($user)->limit(100)->get());
        }

        return $attributes->get($cacheKey);
    }

    public function selected(User $user, ?int $tenantId): ?object
    {
        $choices = $this->listForRequest($user);
        if ($tenantId !== null) {
            return $choices->firstWhere('tenant_id', $tenantId);
        }

        return $choices->first();
    }

    public function query(User $user): Builder
    {
        return DB::table('memberships')->join('tenants', 'tenants.id', '=', 'memberships.tenant_id')
            ->leftJoin('workspace_roles', function ($join) {
                $join->on('workspace_roles.id', '=', 'memberships.custom_role_id')
                    ->on('workspace_roles.tenant_id', '=', 'memberships.tenant_id');
            })
            ->where('memberships.user_id', $user->id)
            ->where('memberships.status', 'active')->where('tenants.status', 'active')
            ->select(
                'memberships.id as membership_id',
                'memberships.public_id as membership_public_id',
                'memberships.user_id',
                'memberships.tenant_id',
                'memberships.role',
                'memberships.custom_role_id',
                'workspace_roles.name as custom_role_name',
                'workspace_roles.permissions as custom_role_permissions',
                'memberships.status',
                'tenants.public_id',
                'tenants.name',
                'tenants.ui_theme',
                'tenants.ui_theme_color'
            )
            ->orderBy('memberships.id');
    }
}
