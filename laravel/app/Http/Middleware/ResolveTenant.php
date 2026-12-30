<?php

namespace App\Http\Middleware;

use App\Domain\Crm\ProjectContext;
use App\Domain\Tenancy\Actions\AvailableMemberships;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenant
{
    public const COMPANY_SUSPENDED = 'This company\'s workspace is suspended. Please contact Atelier BOQ support to restore it.';

    public function __construct(private TenantContext $context, private AvailableMemberships $memberships, private WorkspaceDeviceToken $tokens) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->context->clear();
        $user = $request->user();
        $chosenTenantId = $request->session()->get('tenant_id');
        $membership = $this->memberships->selected($user, $chosenTenantId);
        abort_unless($membership !== null, 403, $this->refusal($user));
        if ($user instanceof User && ! $this->mayEnter($user, $membership)) {
            // With no workspace chosen yet, open one this device has already been admitted to.
            $admitted = $chosenTenantId === null
                ? $this->memberships->listForRequest($user)->first(fn (object $choice): bool => $this->mayEnter($user, $choice))
                : null;
            if ($admitted === null) {
                $request->session()->put('tenant_id', $membership->tenant_id);
                if ($request->expectsJson()) {
                    abort(403, 'Enter this workspace\'s PIN on this device to continue.');
                }

                return redirect()->route('workspace.tenant-token.show');
            }
            $membership = $admitted;
        }
        $this->context->set($membership->tenant_id);
        if ($request->session()->get('tenant_id') !== $membership->tenant_id) {
            $request->session()->put('tenant_id', $membership->tenant_id);
        }
        $request->attributes->set('membership', $membership);
        try {
            if ($request->session()->hasAny(['client_id', 'project_id', 'selected_client', 'selected_project']) || $request->routeIs('workspace.project-context.*')) {
                app(ProjectContext::class)->resolve($request);
            }

            return $next($request);
        } finally {
            $this->context->clear();
        }
    }

    /**
     * Why nobody is let in. A company the SaaS Admin suspended is said in those words: its people, the owner
     * included, cannot restore it themselves. Looked up only when the request is refused.
     */
    private function refusal(mixed $user): string
    {
        $companySuspended = $user instanceof User && DB::table('memberships')->join('tenants', 'tenants.id', '=', 'memberships.tenant_id')
            ->where('memberships.user_id', $user->id)->where('memberships.status', 'active')->where('tenants.status', 'suspended')->exists();

        return $companySuspended ? self::COMPANY_SUSPENDED : 'An active company membership is required.';
    }

    /** Owners hold their workspace's token; everyone else must have entered it on this device. */
    private function mayEnter(User $user, object $membership): bool
    {
        return $membership->role === 'owner' || $this->tokens->hasGrant($user, (int) $membership->tenant_id);
    }
}
