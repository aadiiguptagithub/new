<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Identity\Actions\SecurityEvent;
use App\Domain\Identity\Panel;
use App\Domain\Tenancy\Actions\AvailableMemberships;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Http\Controllers\Controller;
use App\Http\PanelResolver;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Asks a signed-in member for the 4-digit PIN of a workspace this device has not entered yet.
 */
class TenantTokenController extends Controller
{
    private const ATTEMPTS_KEY = 'tenant_token_attempts';

    public function __construct(private AvailableMemberships $memberships, private WorkspaceDeviceToken $tokens) {}

    public function show(Request $request): View|RedirectResponse
    {
        [$user, $membership] = $this->target($request);
        if ($this->admitted($user, $membership)) {
            return redirect(PanelResolver::path($request, '/'));
        }

        return view('workspace.tenant-token', [
            'panel' => Panel::Workspace,
            'workspaceName' => (string) $membership->name,
            'attemptsLeft' => max(0, WorkspaceDeviceToken::MAX_ATTEMPTS - (int) $request->session()->get(self::ATTEMPTS_KEY, 0)),
            'otherWorkspaces' => $this->memberships->listForRequest($user)
                ->filter(fn (object $choice): bool => (int) $choice->tenant_id !== (int) $membership->tenant_id && $this->admitted($user, $choice))
                ->values(),
        ]);
    }

    public function verify(Request $request): RedirectResponse
    {
        [$user, $membership] = $this->target($request);
        if ($this->admitted($user, $membership)) {
            return redirect(PanelResolver::path($request, '/'));
        }
        $data = $request->validate([
            'workspace_token' => ['required', 'string', 'digits:'.WorkspaceDeviceToken::PIN_LENGTH],
            'tenant_id' => ['prohibited'],
        ], ['workspace_token.*' => 'Enter the '.WorkspaceDeviceToken::PIN_LENGTH.'-digit workspace PIN.']);

        // Wrong guesses are counted per member for a day, so signing in again does not reset them.
        $locked = $this->tokens->locked($user);
        if ($locked || ! $this->tokens->verifyForTenant((int) $membership->tenant_id, $data['workspace_token'])) {
            $attempts = (int) $request->session()->get(self::ATTEMPTS_KEY, 0) + 1;
            if (! $locked) {
                $this->tokens->recordMiss($user);
            }
            SecurityEvent::record($user, $locked ? 'workspace_token.entry.locked' : 'workspace_token.entry.failed');
            if ($locked || $attempts >= WorkspaceDeviceToken::MAX_ATTEMPTS) {
                Auth::guard(Panel::Workspace->guard())->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect(PanelResolver::path($request, '/login'))
                    ->withErrors(['email' => $locked
                        ? 'Too many wrong workspace PIN attempts. Try again after 24 hours, or ask your workspace owner for the PIN.'
                        : 'Too many wrong workspace PIN attempts. Please sign in again.']);
            }
            $request->session()->put(self::ATTEMPTS_KEY, $attempts);
            $left = WorkspaceDeviceToken::MAX_ATTEMPTS - $attempts;

            throw ValidationException::withMessages([
                'workspace_token' => "Wrong workspace PIN. {$left} attempt(s) remaining.",
            ]);
        }

        $this->tokens->grant($user, (int) $membership->tenant_id);
        $this->tokens->clearMisses($user);
        $request->session()->forget(self::ATTEMPTS_KEY);
        SecurityEvent::record($user, 'workspace_token.entry.verified');

        return redirect(PanelResolver::path($request, '/'))
            ->with('status', 'Workspace PIN accepted for '.$membership->name.'.');
    }

    /** @return array{0: User, 1: object} */
    private function target(Request $request): array
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $membership = $this->memberships->selected($user, $request->session()->get('tenant_id'));
        abort_unless($membership !== null, 403, 'An active company membership is required.');

        return [$user, $membership];
    }

    private function admitted(User $user, object $membership): bool
    {
        return $membership->role === 'owner' || $this->tokens->hasGrant($user, (int) $membership->tenant_id);
    }
}
