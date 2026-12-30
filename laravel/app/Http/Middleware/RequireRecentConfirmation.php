<?php

namespace App\Http\Middleware;

use App\Domain\Identity\Actions\SecurityEvent;
use App\Domain\Identity\Models\Account;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Http\PanelResolver;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class RequireRecentConfirmation
{
    private const MAX_ATTEMPTS_PER_MINUTE = 5;

    public const MAX_ATTEMPTS_BEFORE_LOCKOUT = 10;

    /** One counter per account for every place that asks for the current password. */
    public static function lockKey(Panel $panel, string $actorKey): string
    {
        return 'atelier:'.config('app.env').':'.$panel->value.':recent-pw:lock:'.hash('sha256', $actorKey);
    }

    /**
     * SaaS admin actions that cannot be taken back, or that hand out access. They ask for the
     * password even when "Require password for SaaS Admin updates" is switched off.
     */
    public const ALWAYS_CONFIRMED_ROUTES = [
        'platform.companies.destroy', 'platform.api.companies.destroy',
        'platform.companies.reveal-access', 'platform.api.companies.reveal-access',
        'platform.plans.destroy', 'platform.api.plans.destroy',
        'platform.staff.invite', 'platform.staff.update',
        'platform.saas-invoices.cancel', 'platform.saas-invoices.friendly.cancel',
        'platform.settings.backup.download', 'platform.settings.backup.restore',
    ];

    public static function alwaysConfirmed(Request $request): bool
    {
        return $request->routeIs(...self::ALWAYS_CONFIRMED_ROUTES);
    }

    public function handle(Request $request, Closure $next, string $mode = 'password'): Response
    {
        $user = $request->user();
        $panel = PanelResolver::forRequest($request);
        if ($mode === 'password' && $panel === Panel::Platform && $user instanceof PlatformUser
            && ! app(PlatformSettings::class)->requiresPlatformPassword() && ! self::alwaysConfirmed($request)) {
            return $next($request);
        }

        $passLabel = $user instanceof PlatformUser ? 'Super Admin password' : 'current password';
        $submittedPassword = $request->input('admin_password');
        if ((! is_string($submittedPassword) || $submittedPassword === '') && $request->is('security/*', '*/security/*')) {
            $submittedPassword = $request->input('password');
        }

        if (is_string($submittedPassword) && $submittedPassword !== '') {
            $actorKey = (string) ($user?->getAuthIdentifier() ?? 'guest');
            $prefix = 'atelier:'.config('app.env').':'.$panel->value.':recent-pw:';
            $minuteKey = $prefix.'min:'.hash('sha256', $actorKey.'|'.(string) $request->ip());
            $lockKey = self::lockKey($panel, $actorKey);

            if (RateLimiter::tooManyAttempts($minuteKey, self::MAX_ATTEMPTS_PER_MINUTE)) {
                return $request->expectsJson()
                    ? response()->json(['message' => 'Too many failed password confirmation attempts. Please wait a minute.'], 429)
                    : abort(429, 'Too many failed password confirmation attempts. Please wait a minute.');
            }

            if (! $user || ! Hash::check($submittedPassword, (string) $user->password)) {
                RateLimiter::hit($minuteKey, 60);
                $misses = RateLimiter::hit($lockKey, 3600);
                if ($user instanceof Account) {
                    SecurityEvent::record($user, 'password.confirm.failed');
                }

                if ($misses >= self::MAX_ATTEMPTS_BEFORE_LOCKOUT) {
                    if ($user instanceof Account) {
                        SecurityEvent::record($user, 'password.confirm.lockout');
                    }
                    RateLimiter::clear($minuteKey);
                    RateLimiter::clear($lockKey);
                    Auth::guard($panel->guard())->logout();
                    $request->session()->invalidate();
                    $request->session()->regenerateToken();

                    return $request->expectsJson()
                        ? response()->json(['message' => 'Too many incorrect password attempts. Your session has been signed out.'], 429)
                        : abort(429, 'Too many incorrect password attempts. Your session has been signed out.');
                }

                throw ValidationException::withMessages([
                    'admin_password' => 'Incorrect '.$passLabel.'. Enter your current password to save changes.',
                ]);
            }

            RateLimiter::clear($minuteKey);
            RateLimiter::clear($lockKey);
            $request->session()->put('password_confirmed_at', now()->timestamp);
        }

        $latest = (int) $request->session()->get('password_confirmed_at');

        if ($latest >= now()->subMinutes(5)->timestamp) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Recent password confirmation required.'], 403);
        }

        throw ValidationException::withMessages([
            'admin_password' => 'Enter your '.$passLabel.' above the Save button to apply changes.',
        ]);
    }
}
