<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Entitlements\Models\Plan;
use App\Domain\Identity\Actions\EmailOtp;
use App\Domain\Identity\Actions\VerifyLoginCaptcha;
use App\Domain\Identity\Panel;
use App\Domain\Tenancy\Actions\RegisterWorkspace;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Http\Controllers\Auth\EmailOtpController;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RegistrationController extends Controller
{
    public function create(Request $request, VerifyLoginCaptcha $captcha): View|RedirectResponse
    {
        $query = $request->validate([
            'plan' => ['nullable', 'ulid'],
            'cycle' => ['nullable', 'in:monthly,quarterly,half_yearly,annual'],
        ]);

        if (Auth::guard(Panel::Workspace->guard())->check()) {
            if (! empty($query['plan'])) {
                return redirect()->route('workspace.billing.index', ['from' => 'website', 'plan' => $query['plan']]);
            }

            return redirect()->route('workspace.profile.show');
        }

        $captchaSettings = $captcha->forPanel(Panel::Workspace);
        $provider = $captchaSettings['captcha_provider'] ?? null;
        $request->attributes->set('login_captcha_provider', $provider);

        $plans = Plan::query()
            ->onSale()
            ->with('publishedVersion')
            ->get()
            ->filter(fn (Plan $plan) => $plan->publishedVersion !== null)
            ->sortBy([
                fn (Plan $plan) => $plan->publishedVersion->monthly_amount_minor,
                fn (Plan $plan) => $plan->id,
            ])
            ->values();

        return view('workspace.register', [
            'panel' => Panel::Workspace,
            'plans' => $plans,
            'selectedPlan' => $query['plan'] ?? null,
            'selectedCycle' => $query['cycle'] ?? 'monthly',
            'captchaProvider' => $provider,
            'captchaSiteKey' => $captchaSettings['site_key'] ?? null,
        ]);
    }

    public function store(Request $request, RegisterWorkspace $register, VerifyLoginCaptcha $captcha, EmailOtp $otp): RedirectResponse
    {
        if (Auth::guard(Panel::Workspace->guard())->check()) {
            return redirect()->route('workspace.profile.show');
        }

        $captcha->verify($request, Panel::Workspace, 'register');

        if ($request->filled('website_url')) {
            throw ValidationException::withMessages([
                'email' => 'Unable to complete registration with these details. Please check your details or sign in.',
            ]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'company_name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:254'],
            'phone' => ['nullable', 'string', 'regex:/\A\+?[0-9 ()-]{7,24}\z/'],
            'city' => ['nullable', 'string', 'max:80'],
            'password' => ['required', 'confirmed', Password::defaults()],
            'plan_version' => ['nullable', 'ulid'],
            'cycle' => ['nullable', 'in:monthly,quarterly,half_yearly,annual'],
        ]);

        if (User::query()->where('normalized_email', Str::lower(trim($data['email'])))->exists()) {
            throw ValidationException::withMessages([
                'email' => 'Unable to complete registration with these details. If you already have an account, please sign in or reset your password.',
            ]);
        }

        if ($otp->registrationEnabled()) {
            $challengeId = bin2hex(random_bytes(24));
            $pendingPayload = [
                'name' => $data['name'],
                'company_name' => $data['company_name'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'city' => $data['city'] ?? null,
                'password_hash' => Hash::make($data['password']),
                'password_is_hashed' => true,
                'plan_version' => $data['plan_version'] ?? null,
                'cycle' => $data['cycle'] ?? 'monthly',
            ];
            $cacheKey = EmailOtpController::PENDING_REGISTER_CACHE_PREFIX.config('app.env').':'.$challengeId;
            Cache::store('database')->put($cacheKey, $pendingPayload, EmailOtp::TTL_SECONDS + 300);

            try {
                $issued = $otp->issue(
                    'register:workspace',
                    $challengeId,
                    (string) $data['email'],
                    (string) $data['name'],
                    'Verify your email address',
                );
            } catch (\Throwable $e) {
                Cache::store('database')->forget($cacheKey);
                throw $e;
            }

            $request->session()->put('otp_register_challenge', [
                'challenge_id' => $challengeId,
                'email' => (string) $data['email'],
                'expires_at' => $issued['expires_at'],
            ]);

            return redirect()->route('workspace.register.otp')
                ->with('status', 'We sent a 6-digit verification OTP to '.$issued['masked_email'].'.');
        }

        $result = $register->handle($data);

        $user = app(WorkspaceDeviceToken::class)->bindDeviceAndKickOthers($result['user']->fresh());
        app(WorkspaceDeviceToken::class)->grant($user, (int) $result['tenant']->id);
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Auth::guard(Panel::Workspace->guard())->login($user);
        $request->session()->regenerate();
        $now = now()->timestamp;
        $sessionData = [
            'panel' => Panel::Workspace->value,
            'security_version' => $user->security_version,
            'authenticated_at' => $now,
            'last_seen_at' => $now,
            'password_confirmed_at' => $now,
            'tenant_id' => $result['tenant']->id,
            'onboarding_tenant_id' => (int) $result['tenant']->id,
            'onboarding_active' => true,
        ];
        $params = ['welcome' => 1];
        if ($result['selected_paid_version'] !== null) {
            $params['plan'] = $result['selected_paid_version']->public_id;
        }
        $request->session()->put($sessionData);

        return redirect()->route('workspace.profile.show', $params);
    }
}
