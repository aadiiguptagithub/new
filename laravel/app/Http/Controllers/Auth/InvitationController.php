<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Identity\Actions\AccountInvitations;
use App\Domain\Identity\Models\Account;
use App\Domain\Identity\Panel;
use App\Http\PanelResolver;
use App\Support\FriendlyUrl;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class InvitationController
{
    public function show(Request $request, string $invitation): View
    {
        $panel = PanelResolver::forRequest($request);
        $record = FriendlyUrl::where(DB::table('account_invitations')->where('panel', $panel->value), $invitation)
            ->when($panel === Panel::Workspace, fn (Builder $query) => $query->whereExists(
                fn (Builder $tenant) => $tenant->from('tenants')
                    ->whereColumn('tenants.id', 'account_invitations.tenant_id')
                    ->whereColumn('tenants.contact_email', 'account_invitations.email')
                    ->where('tenants.status', 'active')
            ))
            ->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->firstOrFail(['public_id']);

        return view('auth.invitation', ['panel' => $panel, 'invitation' => $record->public_id]);
    }

    public function accept(Request $request, string $invitation, AccountInvitations $invitations): RedirectResponse
    {
        $panel = PanelResolver::forRequest($request);
        $record = FriendlyUrl::where(DB::table('account_invitations')->where('panel', $panel->value), $invitation)->firstOrFail(['public_id']);
        $data = $request->validate(['invitation_token' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'password' => ['nullable', 'confirmed', Password::defaults()], 'tenant' => ['prohibited'], 'role' => ['prohibited'], 'email' => ['prohibited']]);
        $account = $request->user($panel->guard());
        $session = $request->session();
        $authenticated = $account instanceof Account
            && $account->status === 'active'
            && $session->get('panel') === $panel->value
            && $session->get('security_version') === $account->security_version
            && now()->timestamp - (int) $session->get('authenticated_at') <= ($panel === Panel::Platform ? 28800 : 86400)
            && now()->timestamp - (int) $session->get('last_seen_at') <= ($panel->idleTimeoutMinutes() * 60);
        $invitations->accept($panel, $record->public_id, $data['invitation_token'], $data['password'] ?? null, $authenticated ? $account : null);

        return redirect()->route($panel->value.'.login')->with('status', 'Invitation accepted. Sign in with your account to continue.');
    }
}
