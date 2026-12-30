<?php

namespace App\Http\Middleware;

use App\Domain\Integrations\IntegrationPlan;
use App\Domain\Tenancy\Actions\AvailableMemberships;
use App\Domain\Tenancy\TenantContext;
use App\Models\MobileAccessToken;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates mobile API requests using Sanctum bearer tokens strictly bound to user + tenant + device.
 *
 * Re-checks on every request:
 * - token exists, not expired, has mobile:call-log ability
 * - user exists, active, and security_version matches snapshot
 * - membership exists and active in token tenant
 * - tenant exists and active
 * - subscription allows access and plan includes mobile_app
 */
final class MobileTokenAuth
{
    public function __construct(private TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $plainText = $request->bearerToken();
        if (! is_string($plainText) || $plainText === '') {
            return response()->json(['message' => 'Authentication required.', 'code' => 'UNAUTHENTICATED'], 401);
        }

        $token = MobileAccessToken::findToken($plainText);
        if (! $token instanceof MobileAccessToken) {
            return response()->json(['message' => 'Invalid or revoked token.', 'code' => 'TOKEN_REVOKED'], 401);
        }

        if ($token->expires_at !== null && $token->expires_at->isPast()) {
            return response()->json(['message' => 'Token has expired.', 'code' => 'TOKEN_EXPIRED'], 401);
        }

        if (! $token->can(MobileAccessToken::ABILITY)) {
            return response()->json(['message' => 'Token is not authorized for mobile endpoints.', 'code' => 'FORBIDDEN'], 403);
        }

        $user = User::query()->find($token->tokenable_id);
        if ($token->tokenable_type !== User::class || ! $user instanceof User || $user->status !== 'active') {
            return response()->json(['message' => 'Account is inactive.', 'code' => 'ACCOUNT_INACTIVE'], 401);
        }

        if ((int) $user->security_version !== (int) $token->security_version) {
            return response()->json(['message' => 'Token invalidated by account security change.', 'code' => 'TOKEN_REVOKED'], 401);
        }

        $tenantId = (int) $token->tenant_id;
        $tenant = DB::table('tenants')->where('id', $tenantId)->first(['id', 'public_id', 'status']);
        if ($tenant === null || $tenant->status !== 'active') {
            return response()->json(['message' => 'Workspace is inactive or suspended.', 'code' => 'TENANT_INACTIVE'], 403);
        }

        $membership = app(AvailableMemberships::class)->query($user)
            ->where('memberships.id', (int) $token->membership_id)
            ->where('memberships.tenant_id', $tenantId)
            ->first();

        if ($membership === null) {
            return response()->json(['message' => 'Active workspace membership is required.', 'code' => 'MEMBERSHIP_INACTIVE'], 403);
        }

        if (IntegrationPlan::activePlanVersion($tenantId) === null) {
            return response()->json(['message' => 'Active subscription required.', 'code' => 'SUBSCRIPTION_INACTIVE'], 403);
        }

        if (! IntegrationPlan::allows($tenantId, 'mobile_app')) {
            return response()->json(['message' => 'Mobile app access is not included in the current plan.', 'code' => 'MOBILE_APP_NOT_IN_PLAN'], 403);
        }

        $token->forceFill(['last_used_at' => now()])->save();

        Auth::setUser($user);
        $request->setUserResolver(static fn () => $user);
        $request->attributes->set('membership', $membership);
        $request->attributes->set('mobile_token', $token);
        $this->context->set($tenantId);

        try {
            return $next($request);
        } finally {
            $this->context->clear();
        }
    }
}
