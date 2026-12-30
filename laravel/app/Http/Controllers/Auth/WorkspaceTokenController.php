<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Identity\Actions\KnownDevice;
use App\Domain\Identity\Actions\SecurityEvent;
use App\Domain\Identity\Panel;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveTenant;
use App\Http\PanelResolver;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class WorkspaceTokenController extends Controller
{
    public function show(Request $request, WorkspaceDeviceToken $tokens): View|RedirectResponse
    {
        $challenge = $this->validChallenge($request);
        if ($challenge === null) {
            return redirect(PanelResolver::path($request, '/login'))
                ->withErrors(['email' => 'Your workspace PIN session expired. Please sign in again.']);
        }
        $user = User::query()->find((int) $challenge['user_id']);
        if ($user !== null && ($refused = $this->refusedBeforePin($request, $tokens, $user)) !== null) {
            return $refused;
        }

        $attemptsLeft = max(0, WorkspaceDeviceToken::MAX_ATTEMPTS - (int) ($challenge['attempts'] ?? 0));

        return view('auth.workspace-token', [
            'panel' => Panel::Workspace,
            'email' => (string) ($challenge['email'] ?? ''),
            'attemptsLeft' => $attemptsLeft,
            'verifyAction' => route('workspace.login.token.verify'),
            'backUrl' => route('workspace.login'),
        ]);
    }

    public function verify(Request $request, WorkspaceDeviceToken $tokens): RedirectResponse
    {
        $challenge = $this->validChallenge($request);
        if ($challenge === null) {
            return redirect(PanelResolver::path($request, '/login'))
                ->withErrors(['email' => 'Your workspace PIN session expired. Please sign in again.']);
        }

        $data = $request->validate([
            'workspace_token' => ['required', 'string', 'digits:'.WorkspaceDeviceToken::PIN_LENGTH],
        ], ['workspace_token.*' => 'Enter the '.WorkspaceDeviceToken::PIN_LENGTH.'-digit workspace PIN.']);

        $user = User::query()->find((int) $challenge['user_id']);
        if ($user === null || $user->status !== 'active') {
            $request->session()->forget('ws_token_challenge');

            return redirect(PanelResolver::path($request, '/login'))
                ->withErrors(['email' => 'Account is no longer active.']);
        }

        if (($refused = $this->refusedBeforePin($request, $tokens, $user)) !== null) {
            return $refused;
        }

        // Wrong guesses are counted per member for a day, so signing in again does not reset them.
        if ($tokens->locked($user)) {
            $request->session()->forget('ws_token_challenge');
            SecurityEvent::record($user, 'login.workspace_token.locked');

            return redirect(PanelResolver::path($request, '/login'))
                ->withErrors(['email' => 'Too many wrong workspace PIN attempts. Try again after 24 hours, or ask your workspace owner for the PIN.']);
        }

        $matched = $tokens->verifyForUser($user, $data['workspace_token']);
        if ($matched === null) {
            $attempts = (int) ($challenge['attempts'] ?? 0) + 1;
            $tokens->recordMiss($user);
            SecurityEvent::record($user, 'login.workspace_token.failed');

            if ($attempts >= WorkspaceDeviceToken::MAX_ATTEMPTS) {
                $request->session()->forget('ws_token_challenge');

                return redirect(PanelResolver::path($request, '/login'))
                    ->withErrors(['email' => 'Too many wrong workspace PIN attempts. Please sign in again.']);
            }

            $challenge['attempts'] = $attempts;
            $request->session()->put('ws_token_challenge', $challenge);

            $left = WorkspaceDeviceToken::MAX_ATTEMPTS - $attempts;
            throw ValidationException::withMessages([
                'workspace_token' => "Wrong workspace PIN. {$left} attempt(s) remaining.",
            ]);
        }

        $tokens->clearMisses($user);
        $checkoutPlan = $challenge['checkout_plan'] ?? null;
        $user = $tokens->bindDeviceAndKickOthers($user);
        $tokens->grant($user, (int) $matched->tenant_id);

        $request->session()->forget('ws_token_challenge');
        $request->session()->invalidate();
        Auth::guard(Panel::Workspace->guard())->login($user);
        app(KnownDevice::class)->remember(Panel::Workspace, $user);
        $request->session()->regenerate();
        $now = now()->timestamp;
        $request->session()->put([
            'panel' => Panel::Workspace->value,
            'security_version' => $user->security_version,
            'authenticated_at' => $now,
            'last_seen_at' => $now,
            'password_confirmed_at' => $now,
            'tenant_id' => (int) $matched->tenant_id,
        ]);
        if (is_string($checkoutPlan) && $checkoutPlan !== '') {
            $request->session()->put('website_checkout_plan', $checkoutPlan);
        }

        SecurityEvent::record($user, 'login.workspace_token.verified');

        if (! $user->hasVerifiedEmail()) {
            return redirect(PanelResolver::path($request, '/verify-email'));
        }

        return redirect(PanelResolver::path($request, '/'))
            ->with('status', 'Device verified with the workspace PIN. Any previous device session has been signed out.');
    }

    /**
     * A person whose company or own access is suspended has no PIN that would work. They are told why and sent
     * back to sign-in, and no wrong attempt is counted, instead of "Wrong workspace PIN" for the right PIN.
     */
    private function refusedBeforePin(Request $request, WorkspaceDeviceToken $tokens, User $user): ?RedirectResponse
    {
        $reason = $tokens->refusedBeforePin($user);
        if ($reason === null) {
            return null;
        }
        $request->session()->forget('ws_token_challenge');
        SecurityEvent::record($user, 'login.workspace_token.'.$reason);

        return redirect(PanelResolver::path($request, '/login'))->withErrors(['email' => $reason === 'company_suspended'
            ? ResolveTenant::COMPANY_SUSPENDED
            : 'Your access to this workspace is suspended. Ask the person who manages your access to restore it.']);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function validChallenge(Request $request): ?array
    {
        $challenge = $request->session()->get('ws_token_challenge');
        if (! is_array($challenge)) {
            return null;
        }
        if ((int) ($challenge['expires_at'] ?? 0) < now()->timestamp) {
            $request->session()->forget('ws_token_challenge');

            return null;
        }

        return $challenge;
    }
}
