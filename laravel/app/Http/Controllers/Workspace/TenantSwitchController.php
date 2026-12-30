<?php

namespace App\Http\Controllers\Workspace;

use App\Http\Controllers\Controller;
use App\Http\PanelResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TenantSwitchController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $data = $request->validate(['tenant' => ['required', 'string', 'ulid'], 'role' => ['prohibited'], 'tenant_id' => ['prohibited']]);
        $membership = DB::table('memberships')->join('tenants', 'tenants.id', '=', 'memberships.tenant_id')->where('user_id', $request->user()->id)->where('tenants.public_id', $data['tenant'])->where('memberships.status', 'active')->where('tenants.status', 'active')->select('memberships.tenant_id')->first();
        abort_unless($membership !== null, 404);
        $request->session()->forget([
            'client_id', 'selected_client', 'project_id', 'selected_project', 'selected_lead_id',
            'onboarding_active', 'onboarding_tenant_id',
            'notifications_seen_sig_workspace', 'notifications_read_at_workspace',
        ]);
        $request->session()->put('tenant_id', $membership->tenant_id);
        $request->session()->regenerate();

        return redirect(PanelResolver::path($request, '/'));
    }
}
