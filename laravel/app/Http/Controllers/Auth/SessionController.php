<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Identity\Actions\AuthenticateAccount;
use App\Domain\Identity\Actions\EmailOtp;
use App\Domain\Identity\Actions\KnownDevice;
use App\Domain\Identity\Actions\PlatformSessions;
use App\Domain\Identity\Actions\SecurityEvent;
use App\Domain\Identity\Actions\VerifyLoginCaptcha;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Http\Controllers\Controller;
use App\Http\PanelResolver;
use App\Http\Requests\LoginRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class SessionController extends Controller
{
    public function create(Request $request, VerifyLoginCaptcha $captcha): View
    {
        $panel = PanelResolver::forRequest($request);
        $settings = $captcha->forPanel($panel);
        $provider = $settings['captcha_provider'] ?? null;
        $request->attributes->set('login_captcha_provider', $provider);

        return view('auth.login', ['panel' => $panel, 'captchaProvider' => $provider, 'captchaSiteKey' => $settings['site_key'] ?? null]);
    }

    public function store(LoginRequest $request, AuthenticateAccount $authenticate, VerifyLoginCaptcha $captcha, EmailOtp $otp, WorkspaceDeviceToken $tokens): RedirectResponse
    {
        $panel = PanelResolver::forRequest($request);
        $captcha->verify($request, $panel);
        $account = $authenticate->handle($panel, $request->validated('email'), $request->validated('password'));
        $checkoutPlan = $panel === Panel::Workspace ? $request->session()->get('website_checkout_plan') : null;

        if ($otp->loginEnabled($panel)) {
            $challengeId = bin2hex(random_bytes(24));
            $issued = $otp->issue(
                'login:'.$panel->value,
                $challengeId,
                (string) $account->email,
                (string) $account->name,
                $panel === Panel::Platform ? 'Admin sign-in verification' : 'Sign-in verification',
            );
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            $request->session()->put('otp_login_challenge', [
                'panel' => $panel->value,
                'challenge_id' => $challengeId,
                'account_id' => (int) $account->id,
                'email' => (string) $account->email,
                'checkout_plan' => is_string($checkoutPlan) ? $checkoutPlan : null,
                'issued_at' => now()->timestamp,
                'expires_at' => $issued['expires_at'],
            ]);
            SecurityEvent::record($account, 'login.otp.sent');

            return redirect(PanelResolver::path($request, '/login/otp'))
                ->with('status', 'A 6-digit OTP has been sent to '.$issued['masked_email'].'.');
        }

        if ($panel === Panel::Workspace && $account instanceof User && $tokens->requiresTokenChallenge($request, $account)) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            $request->session()->put('ws_token_challenge', [
                'user_id' => (int) $account->id,
                'email' => (string) $account->email,
                'checkout_plan' => is_string($checkoutPlan) ? $checkoutPlan : null,
                'attempts' => 0,
                'expires_at' => now()->timestamp + WorkspaceDeviceToken::CHALLENGE_TTL_SECONDS,
            ]);
            SecurityEvent::record($account, 'login.workspace_token.required');

            return redirect()->route('workspace.login.token');
        }

        if ($panel === Panel::Platform && $request->user() instanceof PlatformUser && $request->session()->has('platform_device')) {
            app(PlatformSessions::class)->remove($request->user(), $request->session()->get('platform_device'));
        }
        $request->session()->invalidate();
        Auth::guard($panel->guard())->login($account);
        app(KnownDevice::class)->remember($panel, $account);
        $request->session()->regenerate();
        $request->session()->put(['panel' => $panel->value, 'security_version' => $account->security_version, 'authenticated_at' => now()->timestamp, 'last_seen_at' => now()->timestamp, 'password_confirmed_at' => now()->timestamp]);
        if (is_string($checkoutPlan)) {
            $request->session()->put('website_checkout_plan', $checkoutPlan);
        }

        if (! $account->hasVerifiedEmail()) {
            return redirect(PanelResolver::path($request, '/verify-email'));
        }
        if ($account instanceof PlatformUser && ! app(PlatformSessions::class)->admit($request, $account)) {
            return redirect()->route('platform.devices.choose');
        }

        return redirect(PanelResolver::path($request, '/'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $panel = PanelResolver::forRequest($request);
        SecurityEvent::record($request->user(), 'logout');
        if ($panel === Panel::Platform && $request->user() instanceof PlatformUser && $request->session()->has('platform_device')) {
            app(PlatformSessions::class)->remove($request->user(), $request->session()->get('platform_device'));
        }
        Auth::guard($panel->guard())->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect(PanelResolver::path($request, '/login'));
    }
}
