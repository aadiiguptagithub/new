<?php

namespace App\Domain\Tenancy\Jobs;

use App\Domain\Tenancy\TenantContext;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class TenantJobContext
{
    public function handle(object $job, Closure $next): mixed
    {
        $context = app(TenantContext::class);
        $context->clear();
        try {
            $authorized = DB::table('memberships')->join('tenants', 'tenants.id', '=', 'memberships.tenant_id')->join('users', 'users.id', '=', 'memberships.user_id')->where('users.status', 'active')
                ->where('memberships.tenant_id', $job->tenantId)->where('memberships.user_id', $job->actorId)
                ->where('memberships.status', 'active')->where('tenants.status', 'active')->exists();
            if (! $authorized) {
                throw new AuthorizationException('Tenant job membership is unavailable.');
            }
            $context->set($job->tenantId);

            return $next($job);
        } finally {
            $context->clear();
        }
    }
}
