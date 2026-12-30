<?php

namespace App\Http\Middleware;

use App\Domain\Entitlements\EntitlementDenied;
use App\Domain\Identity\Permission;
use App\Domain\Integrations\IntegrationPlan;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Workspace\LeadActivityController;
use App\Http\Controllers\Workspace\LeadController;
use App\Http\Controllers\Workspace\LeadFormController;
use App\Http\Controllers\Workspace\SiteVisitClientNotesController;
use App\Http\Controllers\Workspace\SiteVisitLocationController;
use App\Http\Controllers\Workspace\SiteVisitWorkflowController;
use App\Http\Controllers\Workspace\TeamCallController;
use App\Http\Controllers\Workspace\WidgetStudioController;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class AuthorizeCrmWrite
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()
            // These wait for another program (virus scanner, AI service). They check the same things themselves and lock only while they save.
            || in_array($request->route()?->getActionMethod(), ['storeVisitAttachment', 'aiCommand'], true)
            || ! in_array($request->route()?->getControllerClass(), [LeadController::class, LeadActivityController::class, LeadFormController::class, WidgetStudioController::class, SiteVisitClientNotesController::class, SiteVisitLocationController::class, SiteVisitWorkflowController::class, TeamCallController::class], true)) {
            return $next($request);
        }

        // Authenticated CRM controllers do no provider work. Keep their policy
        // checks and writes in the same serialized transaction as membership edits.
        return DB::transaction(function () use ($request, $next): Response {
            $tenant = app(TenantContext::class)->id();
            DB::table('tenants')->where('id', $tenant)->where('status', 'active')->lockForUpdate()->firstOrFail();
            $actor = User::whereKey($request->user()?->id)->where('status', 'active')->lockForUpdate()->firstOrFail();
            DB::table('memberships')->where('tenant_id', $tenant)->where('user_id', $actor->id)->where('status', 'active')->lockForUpdate()->firstOrFail();
            // Workflow actions check assignment, configured reviewer roles or company management in the controller; team calls whose client it is.
            if (! in_array($request->route()->getControllerClass(), [SiteVisitWorkflowController::class, TeamCallController::class], true)) {
                if ($request->routeIs('workspace.site-visits.*')) {
                    abort_unless(Gate::forUser($actor)->any([Permission::EditLeads->value, Permission::EditSiteVisits->value]), 403);
                } else {
                    Gate::forUser($actor)->authorize(Permission::EditLeads->value);
                }
            }
            if (IntegrationPlan::lapsed($tenant)) {
                $canRenew = Gate::forUser($actor)->allows('purchaseSubscription', Membership::class);
                $message = $canRenew ? 'Your subscription has ended. Renew it in Plan & Billing to keep working on leads.'
                    : 'The plan of this studio has ended, so this was not saved. Please ask the studio owner to renew it.';
                if ($request->expectsJson() || $request->is('api/*')) {
                    throw new EntitlementDenied($message);
                }

                // Only the owner can open Plan & Billing. Everyone else stays on the page and reads why.
                return $canRenew
                    ? redirect()->route('workspace.account.billing')->withErrors(['subscription' => $message])
                    : back()->withInput()->withErrors(['subscription' => $message]);
            }

            return $next($request);
        }, 3);
    }
}
