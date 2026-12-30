<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Identity\Actions\ResetAccountPassword;
use App\Domain\Identity\Actions\RevokeSessions;
use App\Domain\Identity\Actions\SecurityEvent;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireRecentConfirmation;
use App\Http\PanelResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PasswordController extends Controller
{
    public function create(Request $request): View
    {
        return view('auth.forgot-password', ['panel' => PanelResolver::forRequest($request)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:254']]);
        Password::broker(PanelResolver::forRequest($request)->broker())->sendResetLink(['email' => Str::lower(trim($data['email']))]);

        return back()->with('status', 'If this account exists, a password reset link will be sent.');
    }

    public function edit(Request $request, string $token): View
    {
        return view('auth.reset-password', ['panel' => PanelResolver::forRequest($request), 'token' => $token, 'email' => is_string($request->query('email')) ? $request->query('email') : '']);
    }

    public function update(Request $request, ResetAccountPassword $reset): RedirectResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:255'], 'email' => ['required', 'string', 'email', 'max:254'], 'password' => ['required', 'confirmed', PasswordRule::min(12)->max(128)->uncompromised()]]);
        $data['email'] = Str::lower(trim($data['email']));
        $status = $reset->handle(PanelResolver::forRequest($request), $data);
        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => 'This reset link is invalid or expired.']);
        }
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect(PanelResolver::path($request, '/login'))->with('status', 'Your password has been reset. Sign in again.');
    }

    public function confirmation(Request $request): View
    {
        return view('auth.confirm-access', [
            'panel' => PanelResolver::forRequest($request),
            'account' => $request->user(),
        ]);
    }

    public function confirm(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string', 'max:255'],
        ]);
        $panel = PanelResolver::forRequest($request);
        $user = $request->user();
        $lockKey = RequireRecentConfirmation::lockKey($panel, (string) $user->getAuthIdentifier());
        if (! Hash::check($data['password'], $user->password)) {
            // Same rule as the password box inside forms: ten misses end the session.
            $misses = RateLimiter::hit($lockKey, 3600);
            SecurityEvent::record($user, 'password.confirm.failed');
            if ($misses >= RequireRecentConfirmation::MAX_ATTEMPTS_BEFORE_LOCKOUT) {
                SecurityEvent::record($user, 'password.confirm.lockout');
                RateLimiter::clear($lockKey);
                Auth::guard($panel->guard())->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect(PanelResolver::path($request, '/login'))->withErrors(['email' => 'Too many incorrect password attempts. You have been signed out.']);
            }
            throw ValidationException::withMessages(['password' => 'The password is incorrect.']);
        }
        RateLimiter::clear($lockKey);
        $request->session()->regenerate();
        $request->session()->put(['password_confirmed_at' => now()->timestamp]);

        return redirect(PanelResolver::path($request, '/security'))->with('status', 'Access confirmed for five minutes.');
    }

    public function revoke(Request $request, RevokeSessions $revoke): RedirectResponse
    {
        DB::transaction(fn () => $revoke->handle($request->user()));
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect(PanelResolver::path($request, '/login'))->with('status', 'All your sessions have been revoked.');
    }
}
