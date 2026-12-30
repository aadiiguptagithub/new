<?php

namespace App\Http\Middleware;

use App\Domain\Identity\Actions\PlatformSessions;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Http\PanelResolver;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class PanelAuthenticate
{
    public function handle(Request $request, Closure $next): Response
    {
        $panel = PanelResolver::forRequest($request);
        $account = Auth::guard($panel->guard())->user();
        $session = $request->session();
        $isPrefetch = $request->headers->get('X-Panel-Prefetch') === '1' || $request->headers->get('Purpose') === 'prefetch';
        if ($request->isMethodSafe() && ! $request->attributes->has('session_initial_snapshot')) {
            $initial = $session->all();
            if ($isPrefetch) {
                unset($initial['_previous']);
            }
            $request->attributes->set('session_initial_snapshot', serialize($initial));
        }
        // A success or error message waits for the next page the person sees. Requests the page makes on its
        // own (prefetch, chat and bell refresh, pictures) must not use it up before that.
        if ($request->isMethodSafe() && ($isPrefetch || $request->expectsJson() || $request->headers->get('Sec-Fetch-Dest') === 'image')) {
            $session->reflash();
        }
        $now = now()->timestamp;
        $lastSeen = (int) $session->get('last_seen_at');
        $expired = $account && ($session->get('panel') !== $panel->value
            || $session->get('security_version') !== $account->security_version
            || $account->status !== 'active'
            || $now - (int) $session->get('authenticated_at') > ($panel === Panel::Platform ? 28800 : 86400)
            || $now - $lastSeen > $panel->idleTimeoutMinutes() * 60);
        if ($account && ! $expired && ! $isPrefetch && ! $request->routeIs('workspace.billing.reminder', 'workspace.billing.over-limit', '*.notifications.feed') && (! $request->isMethodSafe() || $lastSeen === 0 || ($now - $lastSeen) >= 45)) {
            $session->put('last_seen_at', $now);
        }

        if ($account instanceof PlatformUser && ! $expired && $session->has('platform_device')) {
            $expired = ! app(PlatformSessions::class)->valid($request, $account);
        }
        if (! $account || $expired) {
            if ($account) {
                Auth::guard($panel->guard())->logout();
            }
            $session->invalidate();
            $session->regenerateToken();
            $plan = $request->query('plan');
            if ($request->routeIs('workspace.billing.index') && $request->query('from') === 'website' && is_string($plan) && Str::isUlid($plan)) {
                $session->put('website_checkout_plan', $plan);
            }

            return $request->expectsJson() ? response()->json(['message' => 'Authentication required.'], 401) : redirect(PanelResolver::path($request, '/login'));
        }
        if ($account instanceof PlatformUser && ! $session->has('platform_device')
            && $account->hasVerifiedEmail()
            && ! $request->routeIs('platform.logout')) {
            if (! $session->get('platform_waiting')) {
                app(PlatformSessions::class)->admit($request, $account);
            }
            if ($session->get('platform_waiting') && ! $request->routeIs('platform.devices.*')) {
                return $request->expectsJson()
                    ? response()->json(['message' => 'Choose a session to sign out.'], 409)
                    : redirect()->route('platform.devices.choose');
            }
        }

        return $next($request);
    }
}
