<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Identity\Actions\EmailOtp;
use App\Domain\Identity\Actions\KnownDevice;
use App\Domain\Identity\Actions\PlatformSessions;
use App\Domain\Identity\Actions\SecurityEvent;
use App\Domain\Identity\Models\Account;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Tenancy\Actions\RegisterWorkspace;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Http\Controllers\Controller;
use App\Http\PanelResolver;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class EmailOtpController extends Controller
{
    public const PENDING_REGISTER_CACHE_PREFIX = 'atelier:pending_registration:';

    public function show(Request $request, EmailOtp $otp): View|RedirectResponse
    {
        $panel = PanelResolver::forRequest($request);
        $challenge = $this->validLoginChallenge($request, $panel);
        if ($challenge === null) {
            return redirect(PanelResolver::path($request, '/login'))->withErrors(['email' => 'Your verification session expired. Please sign in again.']);
        }

        $state = $otp->state('login:'.$panel->value, (string) $challenge['challenge_id']);

        return view('auth.otp', [
            'panel' => $panel,
            'mode' => 'login',
            'maskedEmail' => $state['masked_email'] ?? $otp->maskEmail((string) $challenge['email']),
            'attemptsLeft' => $state['attempts_left'] ?? EmailOtp::MAX_ATTEMPTS,
            'resendIn' => max(0, (int) ($state['resend_available_at'] ?? 0) - now()->timestamp),
            'expiresIn' => max(0, (int) ($challenge['expires_at'] ?? 0) - now()->timestamp),
            'verifyAction' => PanelResolver::path($request, '/login/otp'),
            'resendAction' => PanelResolver::path($request, '/login/otp/resend'),
            'backUrl' => PanelResolver::path($request, '/login'),
            'backLabel' => 'Back to sign in',
        ]);
    }

    public function verify(Request $request, EmailOtp $otp): RedirectResponse
    {
        $panel = PanelResolver::forRequest($request);
        $challenge = $this->validLoginChallenge($request, $panel);
        if ($challenge === null) {
            return redirect(PanelResolver::path($request, '/login'))->withErrors(['email' => 'Your verification session expired. Please sign in again.']);
        }

        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
        ], [
            'code.regex' => 'Enter the 6-digit numeric OTP sent to your email.',
        ]);

        $purpose = 'login:'.$panel->value;
        $challengeId = (string) $challenge['challenge_id'];

        if (! $otp->verify($purpose, $challengeId, $data['code'])) {
            $account = $this->findAccount($panel, (int) $challenge['account_id']);
            if ($account !== null) {
                SecurityEvent::record($account, 'login.otp.failed');
            }
            $state = $otp->state($purpose, $challengeId);
            if ($state === null) {
                $request->session()->forget('otp_login_challenge');

                return redirect(PanelResolver::path($request, '/login'))->withErrors(['email' => 'OTP expired or too many wrong attempts. Please sign in again.']);
            }
            throw ValidationException::withMessages([
                'code' => 'Invalid OTP code. '.$state['attempts_left'].' attempt(s) remaining.',
            ]);
        }

        $account = $this->findAccount($panel, (int) $challenge['account_id']);
        if ($account === null || $account->status !== 'active') {
            $request->session()->forget('otp_login_challenge');

            return redirect(PanelResolver::path($request, '/login'))->withErrors(['email' => 'Account is no longer active.']);
        }

        $checkoutPlan = $challenge['checkout_plan'] ?? null;
        $request->session()->forget('otp_login_challenge');

        if ($panel === Panel::Workspace && $account instanceof User) {
            $tokens = app(WorkspaceDeviceToken::class);
            if ($tokens->requiresTokenChallenge($request, $account)) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
                $request->session()->put('ws_token_challenge', [
                    'user_id' => (int) $account->id,
                    'email' => (string) $account->email,
                    'checkout_plan' => is_string($checkoutPlan) ? $checkoutPlan : null,
                    'attempts' => 0,
                    'expires_at' => now()->timestamp + WorkspaceDeviceToken::CHALLENGE_TTL_SECONDS,
                ]);
                SecurityEvent::record($account, 'login.otp.verified');
                SecurityEvent::record($account, 'login.workspace_token.required');

                return redirect()->route('workspace.login.token');
            }
        }

        $request->session()->invalidate();
        Auth::guard($panel->guard())->login($account);
        app(KnownDevice::class)->remember($panel, $account);
        $request->session()->regenerate();
        $now = now()->timestamp;
        $request->session()->put([
            'panel' => $panel->value,
            'security_version' => $account->security_version,
            'authenticated_at' => $now,
            'last_seen_at' => $now,
            'password_confirmed_at' => $now,
        ]);
        if (is_string($checkoutPlan) && $checkoutPlan !== '') {
            $request->session()->put('website_checkout_plan', $checkoutPlan);
        }

        SecurityEvent::record($account, 'login.otp.verified');

        if (! $account->hasVerifiedEmail()) {
            return redirect(PanelResolver::path($request, '/verify-email'));
        }
        if ($account instanceof PlatformUser && ! app(PlatformSessions::class)->admit($request, $account)) {
            return redirect()->route('platform.devices.choose');
        }

        return redirect(PanelResolver::path($request, '/'));
    }

    public function resend(Request $request, EmailOtp $otp): RedirectResponse
    {
        $panel = PanelResolver::forRequest($request);
        $challenge = $this->validLoginChallenge($request, $panel);
        if ($challenge === null) {
            return redirect(PanelResolver::path($request, '/login'))->withErrors(['email' => 'Your verification session expired. Please sign in again.']);
        }

        $account = $this->findAccount($panel, (int) $challenge['account_id']);
        if ($account === null || $account->status !== 'active') {
            $request->session()->forget('otp_login_challenge');

            return redirect(PanelResolver::path($request, '/login'));
        }

        $issued = $otp->issue(
            'login:'.$panel->value,
            (string) $challenge['challenge_id'],
            (string) $account->email,
            (string) $account->name,
            $panel === Panel::Platform ? 'Admin sign-in verification' : 'Sign-in verification',
            respectCooldown: true,
        );

        $challenge['expires_at'] = $issued['expires_at'];
        $request->session()->put('otp_login_challenge', $challenge);
        SecurityEvent::record($account, 'login.otp.resent');

        return back()->with('status', 'A new 6-digit OTP has been sent to '.$issued['masked_email'].'.');
    }

    public function showRegister(Request $request, EmailOtp $otp): View|RedirectResponse
    {
        $challenge = $this->validRegisterChallenge($request);
        if ($challenge === null) {
            return redirect()->route('workspace.register')->withErrors(['email' => 'Your registration verification session expired. Please try again.']);
        }

        $state = $otp->state('register:workspace', (string) $challenge['challenge_id']);

        return view('auth.otp', [
            'panel' => Panel::Workspace,
            'mode' => 'register',
            'maskedEmail' => $state['masked_email'] ?? $otp->maskEmail((string) $challenge['email']),
            'attemptsLeft' => $state['attempts_left'] ?? EmailOtp::MAX_ATTEMPTS,
            'resendIn' => max(0, (int) ($state['resend_available_at'] ?? 0) - now()->timestamp),
            'expiresIn' => max(0, (int) ($challenge['expires_at'] ?? 0) - now()->timestamp),
            'verifyAction' => route('workspace.register.otp.verify'),
            'resendAction' => route('workspace.register.otp.resend'),
            'backUrl' => route('workspace.register'),
            'backLabel' => 'Back to registration',
        ]);
    }

    public function verifyRegister(Request $request, EmailOtp $otp, RegisterWorkspace $register): RedirectResponse
    {
        $challenge = $this->validRegisterChallenge($request);
        if ($challenge === null) {
            return redirect()->route('workspace.register')->withErrors(['email' => 'Your registration verification session expired. Please register again.']);
        }

        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
        ], [
            'code.regex' => 'Enter the 6-digit numeric OTP sent to your email.',
        ]);

        $challengeId = (string) $challenge['challenge_id'];
        $cacheKey = self::PENDING_REGISTER_CACHE_PREFIX.config('app.env').':'.$challengeId;

        if (! $otp->verify('register:workspace', $challengeId, $data['code'])) {
            $state = $otp->state('register:workspace', $challengeId);
            if ($state === null) {
                Cache::store('database')->forget($cacheKey);
                $request->session()->forget('otp_register_challenge');

                return redirect()->route('workspace.register')->withErrors(['email' => 'OTP expired or too many wrong attempts. Please register again.']);
            }
            throw ValidationException::withMessages([
                'code' => 'Invalid OTP code. '.$state['attempts_left'].' attempt(s) remaining.',
            ]);
        }

        $payload = Cache::store('database')->pull($cacheKey);
        $request->session()->forget('otp_register_challenge');

        if (! is_array($payload)) {
            return redirect()->route('workspace.register')->withErrors(['email' => 'Your registration details expired. Please register again.']);
        }

        if (User::query()->where('normalized_email', Str::lower(trim((string) $payload['email'])))->exists()) {
            return redirect()->route('workspace.login')->withErrors(['email' => 'An account with this email already exists. Please sign in.']);
        }

        $result = $register->handle($payload);
        $user = app(WorkspaceDeviceToken::class)->bindDeviceAndKickOthers($result['user']->fresh());
        app(WorkspaceDeviceToken::class)->grant($user, (int) $result['tenant']->id);

        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Auth::guard(Panel::Workspace->guard())->login($user);
        $request->session()->regenerate();
        $now = now()->timestamp;
        $request->session()->put([
            'panel' => Panel::Workspace->value,
            'security_version' => $user->security_version,
            'authenticated_at' => $now,
            'last_seen_at' => $now,
            'password_confirmed_at' => $now,
            'tenant_id' => $result['tenant']->id,
            'onboarding_tenant_id' => (int) $result['tenant']->id,
            'onboarding_active' => true,
        ]);

        $params = ['welcome' => 1];
        if ($result['selected_paid_version'] !== null) {
            $params['plan'] = $result['selected_paid_version']->public_id;
        }

        return redirect()->route('workspace.profile.show', $params)->with('status', 'Email verified and workspace created.');
    }

    public function resendRegister(Request $request, EmailOtp $otp): RedirectResponse
    {
        $challenge = $this->validRegisterChallenge($request);
        if ($challenge === null) {
            return redirect()->route('workspace.register')->withErrors(['email' => 'Your registration verification session expired. Please try again.']);
        }

        $challengeId = (string) $challenge['challenge_id'];
        $cacheKey = self::PENDING_REGISTER_CACHE_PREFIX.config('app.env').':'.$challengeId;
        $payload = Cache::store('database')->get($cacheKey);
        if (! is_array($payload)) {
            $request->session()->forget('otp_register_challenge');

            return redirect()->route('workspace.register')->withErrors(['email' => 'Your registration details expired. Please register again.']);
        }

        $issued = $otp->issue(
            'register:workspace',
            $challengeId,
            (string) $payload['email'],
            (string) ($payload['name'] ?? ''),
            'Verify your email address',
            respectCooldown: true,
        );

        Cache::store('database')->put($cacheKey, $payload, EmailOtp::TTL_SECONDS + 300);
        $challenge['expires_at'] = $issued['expires_at'];
        $request->session()->put('otp_register_challenge', $challenge);

        return back()->with('status', 'A new 6-digit OTP has been sent to '.$issued['masked_email'].'.');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function validLoginChallenge(Request $request, Panel $panel): ?array
    {
        $challenge = $request->session()->get('otp_login_challenge');
        if (! is_array($challenge)) {
            return null;
        }
        if (($challenge['panel'] ?? null) !== $panel->value) {
            return null;
        }
        if ((int) ($challenge['expires_at'] ?? 0) < now()->timestamp) {
            $request->session()->forget('otp_login_challenge');

            return null;
        }

        return $challenge;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function validRegisterChallenge(Request $request): ?array
    {
        $challenge = $request->session()->get('otp_register_challenge');
        if (! is_array($challenge)) {
            return null;
        }
        if ((int) ($challenge['expires_at'] ?? 0) < now()->timestamp) {
            $request->session()->forget('otp_register_challenge');

            return null;
        }

        return $challenge;
    }

    private function findAccount(Panel $panel, int $id): ?Account
    {
        return $panel === Panel::Platform
            ? PlatformUser::query()->find($id)
            : User::query()->find($id);
    }
}
