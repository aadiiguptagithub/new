<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Integrations\IntegrationPlan;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\MobileAccessToken;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class MobileDeviceTokenController extends Controller
{
    /**
     * Issue a Sanctum bearer token bound to user + tenant + device (90-day expiry).
     * Callable ONLY from an authenticated workspace session with CSRF protection.
     */
    public function issue(Request $request, TenantContext $context): JsonResponse
    {
        $tenantId = $context->id();
        $user = $request->user();
        $membership = $request->attributes->get('membership');

        if (! $user instanceof User || $membership === null || $user->status !== 'active') {
            return response()->json(['message' => 'Authentication required.', 'code' => 'UNAUTHENTICATED'], 401);
        }

        if (IntegrationPlan::activePlanVersion($tenantId) === null) {
            return response()->json(['message' => 'Active subscription required.', 'code' => 'SUBSCRIPTION_INACTIVE'], 403);
        }

        if (! IntegrationPlan::allows($tenantId, 'mobile_app')) {
            return response()->json(['message' => 'Mobile app access is not included in the current plan.', 'code' => 'MOBILE_APP_NOT_IN_PLAN'], 403);
        }

        $input = $request->validate([
            'device_id' => ['required', 'string', 'min:4', 'max:100'],
            'device_name' => ['nullable', 'string', 'max:120'],
            'tenant_id' => ['prohibited'],
        ]);

        $deviceId = trim($input['device_id']);
        $deviceName = isset($input['device_name']) && trim($input['device_name']) !== ''
            ? trim($input['device_name'])
            : 'Android device';
        $membershipId = (int) ($membership->membership_id ?? $membership->id);
        $expiresAt = now()->addDays(MobileAccessToken::TTL_DAYS);

        $newToken = DB::transaction(function () use ($user, $tenantId, $membershipId, $deviceId, $deviceName, $expiresAt): array {
            // Replace any existing token for this exact user + tenant + device.
            MobileAccessToken::query()
                ->where('tokenable_type', User::class)
                ->where('tokenable_id', (int) $user->id)
                ->where('tenant_id', $tenantId)
                ->where('device_id', $deviceId)
                ->delete();

            $created = MobileAccessToken::issueFor($user, $tenantId, $membershipId, $deviceId, $deviceName, $expiresAt);
            /** @var MobileAccessToken $model */
            $model = $created->accessToken;

            return [
                'token' => $created->plainTextToken,
                'token_id' => (int) $model->id,
                'device_id' => $deviceId,
                'device_name' => $deviceName,
                'expires_at' => $expiresAt->toIso8601String(),
            ];
        }, 3);

        $tenantPublicId = (string) DB::table('tenants')->where('id', $tenantId)->value('public_id');

        return response()->json($newToken + [
            'token_type' => 'Bearer',
            'abilities' => [MobileAccessToken::ABILITY],
            'tenant' => $tenantPublicId,
        ], 201);
    }

    /**
     * Revoke the current mobile device token (called when the user logs out inside the Android app).
     */
    public function revokeCurrent(Request $request): JsonResponse
    {
        $token = $request->attributes->get('mobile_token');
        if ($token instanceof MobileAccessToken) {
            $token->delete();
        }

        return response()->json(['revoked' => true]);
    }

    /**
     * Web UI list of active mobile device tokens.
     * Owners/managers see all workspace devices; other members see only their own.
     */
    public function index(Request $request, TenantContext $context): View
    {
        $tenantId = $context->id();
        $canManageAll = Gate::allows(Permission::ManageTeam->value) || Gate::allows(Permission::ManageCompany->value);

        $membership = $request->attributes->get('membership');
        $isOwner = ($membership->role ?? '') === 'owner';

        $tokens = DB::table('personal_access_tokens as t')
            ->join('users as u', 'u.id', '=', 't.tokenable_id')
            ->join('memberships as m', function ($join): void {
                $join->on('m.id', '=', 't.membership_id')
                    ->on('m.tenant_id', '=', 't.tenant_id');
            })
            ->where('t.tokenable_type', User::class)
            ->where('t.tenant_id', $tenantId)
            ->when(! $canManageAll, fn ($q) => $q->where('t.tokenable_id', (int) $request->user()->id))
            ->orderByDesc('t.id')
            ->get([
                't.id',
                't.tokenable_id as user_id',
                't.device_id',
                't.device_name',
                't.last_used_at',
                't.expires_at',
                't.created_at',
                'u.name as user_name',
                'u.email as user_email',
                'm.role as owner_role',
            ])
            ->map(function (object $row) use ($isOwner, $request): object {
                $row->can_revoke = (int) $row->user_id === (int) $request->user()->id
                    || $isOwner
                    || $row->owner_role !== 'owner';

                return $row;
            });

        return view('workspace.mobile-devices', [
            'panel' => Panel::Workspace,
            'account' => $request->user(),
            'tokens' => $tokens,
            'canManageAll' => $canManageAll,
        ]);
    }

    /**
     * Revoke a specific mobile device token from the web UI.
     */
    public function destroy(Request $request, TenantContext $context, int $token): RedirectResponse|JsonResponse
    {
        $tenantId = $context->id();
        $canManageAll = Gate::allows(Permission::ManageTeam->value) || Gate::allows(Permission::ManageCompany->value);

        $membership = $request->attributes->get('membership');
        $isOwner = ($membership->role ?? '') === 'owner';

        $target = DB::table('personal_access_tokens as t')
            ->join('memberships as m', function ($join): void {
                $join->on('m.id', '=', 't.membership_id')
                    ->on('m.tenant_id', '=', 't.tenant_id');
            })
            ->where('t.id', $token)
            ->where('t.tokenable_type', User::class)
            ->where('t.tenant_id', $tenantId)
            ->when(! $canManageAll, fn ($q) => $q->where('t.tokenable_id', (int) $request->user()->id))
            ->first(['t.id', 't.tokenable_id', 'm.role as target_role']);

        abort_if($target === null, 404);

        // A non-owner (e.g. manager) must NEVER revoke an owner's device token.
        if ((int) $target->tokenable_id !== (int) $request->user()->id && $target->target_role === 'owner' && ! $isOwner) {
            abort(403, 'Only an owner can revoke an owner device.');
        }

        MobileAccessToken::query()->whereKey((int) $target->id)->delete();

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(['revoked' => true]);
        }

        return redirect()->route('workspace.mobile-devices.index')->with('status', 'Mobile device revoked.');
    }
}
